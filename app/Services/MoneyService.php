<?php

namespace App\Services;

use App\Models\CashierShift;
use App\Models\JournalEntry;
use App\Models\MoneyMovement;
use App\Models\User;
use App\Support\Branches;
use App\Support\NegativeGuard;
use App\Support\Numbering;
use App\Support\OneAtATime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Money between the cash and the bank, the owner's money, and paying over what payroll held back.
 *   to_bank     Debit bank, Credit cash
 *   to_cash     Debit cash, Credit bank
 *   owner_out   Debit owner distributions, Credit cash / bank
 *   owner_in    Debit cash / bank, Credit owner contributions
 *   insurance, salary_tax, deductions   Debit what is owed (2210, 2220, 2230), Credit cash / bank
 * Cash taken from a drawer that was already counted short credits Cash over/short (5910) instead of cash, as for expenses (ExpenseDrawer).
 */
class MoneyService
{
    public const KINDS = ['to_bank', 'to_cash', 'owner_out', 'owner_in', 'insurance', 'salary_tax', 'deductions'];

    /** What payroll held back, and the account it is owed on. */
    public const OWED = ['insurance' => '2210', 'salary_tax' => '2220', 'deductions' => '2230'];

    /** The kinds that leave no choice of place. */
    private const PLACE = ['to_bank' => 'cash', 'to_cash' => 'bank'];

    private const ACCOUNT = ['cash' => '1000', 'bank' => '1010'];

    private const MEMO = [
        'to_bank' => 'Cash to the bank', 'to_cash' => 'Bank to cash', 'owner_out' => 'Taken by the owner', 'owner_in' => 'Put in by the owner',
        'insurance' => 'Paid to the insurance authority', 'salary_tax' => 'Salary tax paid to the tax office', 'deductions' => 'Other payroll deductions paid over',
    ];

    // ── who ─────────────────────────────────────────────────────────────

    /** @return array<int, string> the kinds this person records, cancels and sees */
    public static function kindsFor(User $by): array
    {
        return in_array($by->role, ['owner', 'accountant'], true) ? self::KINDS : ['to_bank', 'to_cash'];
    }

    /** The movements this person sees, for the list and its Excel file. */
    public static function visible(User $by): Builder
    {
        return MoneyMovement::query()->inMyBranch()->whereIn('kind', self::kindsFor($by));
    }

    private static function assertMay(User $by, string $kind, ?int $branchId): void
    {
        abort_unless(in_array($kind, self::kindsFor($by), true), 403, __('errors.forbidden'));
        Branches::assertAllows($branchId);
    }

    // ── recording ───────────────────────────────────────────────────────

    /** @param array{kind: string, amount: float|string, moved_on: string, place?: ?string, drawer?: ?string, branch_id?: ?int, reference?: ?string, note?: ?string} $d the place is cash or bank, needed unless the kind says it. The drawer: "safe" or the id of a shift */
    public static function record(User $by, array $d): MoneyMovement
    {
        $kind   = $d['kind'];
        $amount = round((float) $d['amount'], 2);
        $date   = Carbon::parse($d['moved_on'])->startOfDay();
        $place  = self::PLACE[$kind] ?? $d['place'];
        $branch = PayablesService::branchFor($by, $d['branch_id'] ?? null);
        self::assertMay($by, $kind, $branch);

        if ($date->isFuture()) {
            throw ValidationException::withMessages(['moved_on' => __('ui.px_future_date')]);
        }
        OpeningBalanceService::assertNotBefore($by->company_id, $date, 'moved_on', 'ui.mv_before_start');
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => __('ui.bl_amount_needed')]);
        }

        return OneAtATime::run($by->company_id, function () use ($by, $d, $kind, $amount, $date, $place, $branch) {
            AccountingPeriods::assertOpen($by->company_id, $date, 'moved_on');

            if (isset(self::OWED[$kind]) && $problem = self::shortOf($by->company_id, self::OWED[$kind], $amount, $date)) {
                throw ValidationException::withMessages(['amount' => __('ui.tx_more_than_owed', ['owed' => number_format($problem['available'], 2)])]);
            }

            $out   = $kind !== 'owner_in';
            $shift = $out && $place === 'cash' ? ExpenseDrawer::pick($by, $branch, $d['drawer'] ?? null, $amount, $date, 'moved_on') : null;
            $gone  = $shift && ! $shift->isOpen();                                 // the count of the drawer took it out of cash already
            if ($out && ! $gone) {
                PayablesService::assertCanPay($by->company_id, $place, $branch, $amount, $date, 'amount');
            }

            $ym  = Numbering::ym($date->year, $date->month);
            $seq = ((int) MoneyMovement::withoutGlobalScopes()->where('company_id', $by->company_id)->where('series_ym', $ym)->max('seq')) + 1;
            $m   = MoneyMovement::withoutGlobalScopes()->create([
                'company_id' => $by->company_id, 'branch_id' => $branch, 'number' => Numbering::format('MV', $date->year, $date->month, $seq), 'series_ym' => $ym, 'seq' => $seq,
                'kind' => $kind, 'moved_on' => $date->toDateString(), 'amount' => $amount, 'place' => $place, 'shift_id' => $shift?->id, 'reference' => $d['reference'] ?? null,
                'note' => $d['note'] ?? null, 'status' => 'posted', 'created_by' => $by->id,
            ]);

            $count = $gone ? ExpenseDrawer::countedApart($shift, $date) : null;         // another month than the count: the shortage is put right on that day, by an entry of its own
            $post  = fn (Carbon $on, string $debit, string $credit, string $memo) => JournalService::post($by->company_id, $on, $memo, [
                ['account' => $debit, 'debit' => $amount, 'credit' => 0], ['account' => $credit, 'debit' => 0, 'credit' => $amount],
            ], $m, $branch, $by->id, 'moved_on');

            $entry = $post($date, ...self::accounts($kind, $gone && ! $count ? '5910' : self::ACCOUNT[$place]), memo: self::MEMO[$kind]." {$m->number}");
            if ($count) {
                $entry = $post($count, self::ACCOUNT['cash'], '5910', "Cash over/short — shift {$shift->number}, explained by {$m->number}");
            }
            $m->update(['journal_entry_id' => $entry->id]);

            return $m->refresh();
        });
    }

    /** @return array{0: string, 1: string} the account debited and the account credited; $money is where the money came from, or went to for owner_in */
    private static function accounts(string $kind, string $money): array
    {
        return match ($kind) {
            'to_bank'   => ['1010', $money],
            'to_cash'   => ['1000', $money],
            'owner_out' => ['3200', $money],
            'owner_in'  => [$money, '3100'],
            default     => [self::OWED[$kind], $money],
        };
    }

    // ── cancelling ──────────────────────────────────────────────────────

    /** @param ?string $money what happened to the money (ExpenseDrawer), asked when the shift it was taken from is closed */
    public static function void(MoneyMovement $movement, User $by, string $reason, ?string $money = null): MoneyMovement
    {
        return OneAtATime::run($movement->company_id, function () use ($movement, $by, $reason, $money) {
            $movement = MoneyMovement::withoutGlobalScopes()->whereKey($movement->id)->lockForUpdate()->firstOrFail();
            self::assertMay($by, $movement->kind, $movement->branch_id);

            if ($movement->status !== 'posted') {
                throw ValidationException::withMessages(['reason' => __('ui.px_already_voided')]);
            }

            $shift = $movement->shift_id ? CashierShift::withoutGlobalScopes()->find($movement->shift_id) : null;
            if ($shift && ! ExpenseDrawer::isManager($by) && (! $shift->isOpen() || $shift->cashier_id !== $by->id)) {
                throw ValidationException::withMessages(['reason' => __('ui.px_void_manager')]);
            }
            if ($shift && ! $shift->isOpen() && $money === null) {
                throw ValidationException::withMessages(['money' => __('ui.px_void_money_needed')]);
            }

            // the money these three brought in goes out again, so it must still be there today
            $from = ['to_bank' => 'bank', 'to_cash' => 'cash', 'owner_in' => $movement->place][$movement->kind] ?? null;
            if ($from) {
                PayablesService::assertCanPay($movement->company_id, $from, $movement->branch_id, (float) $movement->amount, today(), 'reason');
            }

            $entries = JournalEntry::withoutGlobalScopes()->where('company_id', $movement->company_id)->where('source_type', MoneyMovement::class)->where('source_id', $movement->id)->whereNull('reverses_id')->with('lines.account:id,code')->orderBy('id')->get();
            [$back, $count] = ExpenseDrawer::takeBack($entries, $shift, $movement->journal_entry_id, $money);
            foreach ($back as [$entry, $day]) {
                JournalService::reverse($entry, "{$movement->number} voided: {$reason}", $by->id, $day, 'reason');
            }
            if ($shift && ! $shift->isOpen()) {
                ExpenseDrawer::settleVoid($shift, $movement->journal_entry_id, (float) $movement->amount, "movement {$movement->number}", $movement->branch_id, $by, $money, $count);
            }
            $movement->update(['status' => 'voided', 'voided_at' => now(), 'voided_by' => $by->id, 'void_reason' => mb_substr($reason, 0, 255)]);

            return $movement->refresh();
        });
    }

    // ── what is owed ────────────────────────────────────────────────────

    /**
     * What was added to the debt on an account each day. An entry that was reversed is left out together with its reversal: the pair may sit on
     * two different days, and nothing was owed or paid in between.
     *
     * @return array<string, float> date => credits minus debits, oldest first
     */
    private static function owedByDay(int $companyId, string $code): array
    {
        return DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('l.company_id', $companyId)->where('a.code', $code)->whereNull('e.reverses_id')
            ->whereNotExists(fn ($q) => $q->from('journal_entries as r')->whereColumn('r.reverses_id', 'e.id'))
            ->groupBy('e.date')->orderBy('e.date')->selectRaw('e.date as d, sum(l.credit) - sum(l.debit) as n')->get()
            ->mapWithKeys(fn ($r) => [Carbon::parse($r->d)->toDateString() => (float) $r->n])->all();
    }

    /** What the clinic still owes on this account (2210, 2220 or 2230) at the end of a day, today when none is given. */
    public static function owed(int $companyId, string $code, ?Carbon $on = null): float
    {
        $day = ($on ?? today())->toDateString();

        return max(0.0, round(array_sum(array_filter(self::owedByDay($companyId, $code), fn (string $d) => $d <= $day, ARRAY_FILTER_USE_KEY)), 2));
    }

    /** Null when this much is owed on that date and on every later day, otherwise the first day it is not and the most there is. */
    private static function shortOf(int $companyId, string $code, float $amount, Carbon $date): ?array
    {
        $day    = $date->toDateString();
        $onDate = 0.0;
        $later  = [];
        foreach (self::owedByDay($companyId, $code) as $d => $net) {
            $d <= $day ? $onDate += $net : $later[] = ['date' => $d, 'net' => $net];
        }

        return NegativeGuard::problem(round($onDate, 2), $amount, $day, $later);
    }

    /**
     * Before a payroll month is taken back: what it added must still be owed. Call it inside the company lock and before the entries are reversed.
     *
     * @param array<string, float> $amounts account code => what the entries of the month credited to it
     *
     * @throws ValidationException when some of it was already paid over
     */
    public static function assertStillOwed(int $companyId, array $amounts, Carbon $date, string $field): void
    {
        foreach ($amounts as $code => $amount) {
            if (round((float) $amount, 2) > 0 && self::shortOf($companyId, (string) $code, round((float) $amount, 2), $date)) {
                throw ValidationException::withMessages([$field => __('ui.mv_already_paid_over')]);
            }
        }
    }
}
