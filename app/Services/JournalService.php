<?php

namespace App\Services;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Support\JournalMath;
use App\Support\Numbering;
use App\Support\OneAtATime;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The posting engine. It is the only way an entry gets into the books:
 *  - an entry must balance (JournalMath) and its month must be open;
 *  - it is numbered JV-YYYY-MM-NNNNN, the sequence restarting every month;
 *  - once posted it is never edited or deleted (the models refuse); it is REVERSED by an opposite entry that is
 *    linked to it, dated by default on the day the correction is made (decision D-1): the original stays in its own month and
 *    the reversal shows in the month of the correction, so the books show both.
 */
class JournalService
{
    /**
     * @param array<int, array{account: string, debit: float|int|string, credit: float|int|string}> $lines account = the account CODE
     * @throws \InvalidArgumentException when the lines cannot be posted (a bug of the caller, not of the user)
     * @throws \Illuminate\Validation\ValidationException when the month is closed
     */
    public static function post(int $companyId, Carbon|string $date, string $memo, array $lines, ?Model $source = null, ?int $branchId = null, ?int $userId = null, string $field = 'date', ?int $reverses = null, ?string $reason = null, bool $opening = false): JournalEntry
    {
        $date  = Carbon::parse($date)->startOfDay();
        $lines = array_map(fn ($l) => ['account' => (string) $l['account'], 'debit' => round((float) $l['debit'], 2), 'credit' => round((float) $l['credit'], 2)], $lines);

        if ($problem = JournalMath::problem($lines)) {
            throw new \InvalidArgumentException("The journal entry cannot be posted: {$problem}");
        }

        // One posting at a time per organization, so numbers never repeat and a month cannot be closed in between.
        return OneAtATime::run($companyId, function () use ($companyId, $date, $memo, $lines, $source, $branchId, $userId, $reverses, $reason, $opening, $field) {
            AccountingPeriods::assertOpen($companyId, $date, $field);
            TaxService::assertVatOpen($companyId, $date, array_column($lines, 'account'), $field);

            $ids = Account::withoutGlobalScopes()->where('company_id', $companyId)->whereIn('code', array_unique(array_column($lines, 'account')))->pluck('id', 'code');
            foreach ($lines as $l) {
                if (! $ids->has($l['account'])) {
                    throw new \RuntimeException("Account {$l['account']} is missing from the chart of accounts.");
                }
            }

            $ym  = Numbering::ym($date->year, $date->month);
            $seq = ((int) JournalEntry::withoutGlobalScopes()->where('company_id', $companyId)->where('number_ym', $ym)->max('number_seq')) + 1;

            $entry = JournalEntry::withoutGlobalScopes()->create([
                'company_id' => $companyId, 'number' => Numbering::format('JV', $date->year, $date->month, $seq), 'number_ym' => $ym, 'number_seq' => $seq,
                'branch_id' => $branchId, 'date' => $date->toDateString(), 'memo' => mb_substr($memo, 0, 255), 'is_opening_balance' => $opening,
                'source_type' => $source ? $source::class : null, 'source_id' => $source?->getKey(), 'reverses_id' => $reverses, 'reversal_reason' => $reason, 'created_by' => $userId,
            ]);

            foreach ($lines as $l) {
                JournalLine::withoutGlobalScopes()->create([
                    'company_id' => $companyId, 'journal_entry_id' => $entry->id, 'account_id' => $ids[$l['account']], 'debit' => $l['debit'], 'credit' => $l['credit'],
                ]);
            }

            return $entry->load('lines');
        });
    }

    /**
     * Undo an entry with an opposite one. Refused when it was already reversed, or when it is itself a reversal.
     * The opposite of an opening entry is an opening entry too: clearing the starting position is not a movement of the year.
     * The opposite entry is dated TODAY unless a date is given (decision D-1). The original's month must still be open.
     *
     * @throws \LogicException
     * @throws \Illuminate\Validation\ValidationException when the original's month or the reversal's month is closed
     */
    public static function reverse(JournalEntry $entry, string $reason, ?int $userId = null, Carbon|string|null $on = null, string $field = 'date'): JournalEntry
    {
        if ($entry->reverses_id) {
            throw new \LogicException('A reversal cannot be reversed again.');
        }

        return OneAtATime::run($entry->company_id, function () use ($entry, $reason, $userId, $on, $field) {
            $fresh = JournalEntry::withoutGlobalScopes()->whereKey($entry->id)->lockForUpdate()->firstOrFail();

            if (JournalEntry::withoutGlobalScopes()->where('reverses_id', $fresh->id)->exists()) {
                throw new \LogicException('This entry has already been reversed.');
            }

            $date = $on ? Carbon::parse($on) : Carbon::today();

            // both the month of the original and the month of the reversal must be open
            AccountingPeriods::assertOpen($fresh->company_id, $fresh->date, $field);

            $lines = JournalMath::reversed($fresh->lines()->withoutGlobalScopes()->with(['account' => fn ($q) => $q->withoutGlobalScopes()])->get()->map(fn ($l) => [
                'account' => $l->account->code, 'debit' => (float) $l->debit, 'credit' => (float) $l->credit,
            ])->all());

            $source = $fresh->source_type && $fresh->source_id ? (new ($fresh->source_type))->forceFill(['id' => $fresh->source_id]) : null;
            if ($source) {
                $source->exists = true;
            }

            return self::post($fresh->company_id, $date, "Reversal of {$fresh->number} — {$reason}", $lines, $source, $fresh->branch_id, $userId, $field, $fresh->id, $reason, (bool) $fresh->is_opening_balance);
        });
    }
}
