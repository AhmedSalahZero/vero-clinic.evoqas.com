<?php

namespace App\Services;

use App\Models\Account;
use App\Models\AdjustmentAttachment;
use App\Models\AdjustmentEntry;
use App\Models\AdjustmentLine;
use App\Models\User;
use App\Support\JournalMath;
use App\Support\Numbering;
use App\Support\OneAtATime;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * The adjustment entry: the one place where debits and credits are typed. The accountant or the auditor writes it with a document,
 * a second person approves it, and only then does it reach the books. Cash and bank cannot be adjusted here — money moves through
 * the money screens, where the "never negative" rule lives.
 */
class AdjustmentService
{
    public const CREATORS   = ['accountant', 'auditor'];
    public const APPROVERS  = ['owner', 'accountant', 'auditor'];
    public const NOT_ALLOWED = ['1000', '1010'];     // cash and bank
    public const MAX_FILES  = 5;

    /** @param list<array{account_code:string,debit:mixed,credit:mixed}> $lines @param list<UploadedFile> $files */
    public static function create(User $user, string $date, string $memo, array $lines, array $files, ?int $branchId = null): AdjustmentEntry
    {
        if (! in_array($user->role, self::CREATORS, true)) {
            throw ValidationException::withMessages(['memo' => __('ui.ce_not_allowed')]);
        }
        $cid = (int) $user->company_id;

        $clean = [];
        foreach ($lines as $l) {
            $debit = round((float) ($l['debit'] ?? 0), 2);
            $credit = round((float) ($l['credit'] ?? 0), 2);
            if (($l['account_code'] ?? '') === '' && $debit == 0.0 && $credit == 0.0) {
                continue;     // an empty row the form left behind
            }
            $clean[] = ['account' => (string) ($l['account_code'] ?? ''), 'debit' => $debit, 'credit' => $credit];
        }

        if ($problem = JournalMath::problem($clean)) {
            throw ValidationException::withMessages(['lines' => __('ui.ce_lines_problem')]);
        }
        $codes = array_unique(array_column($clean, 'account'));
        if (array_intersect($codes, self::NOT_ALLOWED)) {
            throw ValidationException::withMessages(['lines' => __('ui.ce_no_cash')]);
        }
        if (Account::withoutGlobalScopes()->where('company_id', $cid)->whereIn('code', $codes)->count() !== count($codes)) {
            throw ValidationException::withMessages(['lines' => __('ui.ce_unknown_account')]);
        }
        if (count($files) < 1) {
            throw ValidationException::withMessages(['files' => __('ui.ce_needs_document')]);
        }
        if (count($files) > self::MAX_FILES) {
            throw ValidationException::withMessages(['files' => __('ui.ce_too_many_files', ['n' => self::MAX_FILES])]);
        }

        return OneAtATime::run($cid, function () use ($cid, $date, $memo, $clean, $files, $branchId, $user) {
            AccountingPeriods::assertOpen($cid, $date, 'entry_date');

            $d   = Carbon::parse($date);
            $ym  = Numbering::ym($d->year, $d->month);
            $seq = ((int) AdjustmentEntry::withoutGlobalScopes()->where('company_id', $cid)->where('series_ym', $ym)->max('seq')) + 1;

            $adj = AdjustmentEntry::withoutGlobalScopes()->create([
                'company_id' => $cid, 'branch_id' => $branchId, 'number' => Numbering::format('AJ', $d->year, $d->month, $seq), 'series_ym' => $ym, 'seq' => $seq,
                'entry_date' => $d->toDateString(), 'memo' => mb_substr($memo, 0, 255), 'status' => 'pending', 'created_by' => $user->id,
            ]);
            foreach ($clean as $l) {
                AdjustmentLine::withoutGlobalScopes()->create(['company_id' => $cid, 'adjustment_entry_id' => $adj->id, 'account_code' => $l['account'], 'debit' => $l['debit'], 'credit' => $l['credit']]);
            }
            foreach ($files as $f) {
                AdjustmentAttachment::withoutGlobalScopes()->create([
                    'company_id' => $cid, 'adjustment_entry_id' => $adj->id, 'path' => $f->store("companies/{$cid}/adjustments", 'local'),
                    'name' => mb_substr($f->getClientOriginalName(), 0, 255), 'size' => (int) $f->getSize(),
                ]);
            }

            Audit::record('adjustment.created', "Adjustment entry {$adj->number} written: {$memo}", $adj, ['number' => $adj->number]);

            return $adj;
        });
    }

    private static function assertCanDecide(User $user, AdjustmentEntry $adj): void
    {
        if (! in_array($user->role, self::APPROVERS, true)) {
            throw ValidationException::withMessages(['decision' => __('ui.ce_not_allowed')]);
        }
        if ($adj->status !== 'pending') {
            throw ValidationException::withMessages(['decision' => __('ui.ce_already_decided')]);
        }
        if ((int) $adj->created_by === (int) $user->id) {
            throw ValidationException::withMessages(['decision' => __('ui.ce_second_person')]);
        }
    }

    /** The second person approves: the entry is posted on its date. A closed month refuses it. */
    public static function approve(User $user, AdjustmentEntry $adj): AdjustmentEntry
    {
        OneAtATime::run($adj->company_id, function () use ($user, $adj) {
            $fresh = AdjustmentEntry::withoutGlobalScopes()->whereKey($adj->id)->lockForUpdate()->firstOrFail();
            self::assertCanDecide($user, $fresh);

            $lines = $fresh->lines()->withoutGlobalScopes()->get()->map(fn ($l) => ['account' => $l->account_code, 'debit' => (float) $l->debit, 'credit' => (float) $l->credit])->all();
            $entry = JournalService::post($fresh->company_id, $fresh->entry_date, "Adjustment {$fresh->number} — {$fresh->memo}", $lines, $fresh, $fresh->branch_id, $user->id, 'decision');
            $fresh->update(['status' => 'approved', 'decided_by' => $user->id, 'decided_at' => now(), 'journal_entry_id' => $entry->id]);
        });

        Audit::record('adjustment.approved', "Adjustment entry {$adj->number} approved", $adj, ['number' => $adj->number]);

        return $adj->refresh();
    }

    public static function reject(User $user, AdjustmentEntry $adj, string $note): AdjustmentEntry
    {
        OneAtATime::run($adj->company_id, function () use ($user, $adj, $note) {
            $fresh = AdjustmentEntry::withoutGlobalScopes()->whereKey($adj->id)->lockForUpdate()->firstOrFail();
            self::assertCanDecide($user, $fresh);

            $fresh->update(['status' => 'rejected', 'decided_by' => $user->id, 'decided_at' => now(), 'decision_note' => mb_substr($note, 0, 255)]);
        });

        Audit::record('adjustment.rejected', "Adjustment entry {$adj->number} rejected: {$note}", $adj, ['number' => $adj->number, 'note' => $note]);

        return $adj->refresh();
    }
}
