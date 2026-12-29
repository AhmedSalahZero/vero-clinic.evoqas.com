<?php

namespace App\Services;

use App\Models\AccountingPeriod;
use App\Models\AdjustmentEntry;
use App\Models\CashierShift;
use App\Models\Claim;
use App\Models\Invoice;
use App\Models\SupplierBill;
use App\Models\User;
use App\Models\YearClosing;
use App\Support\ClosingMath;
use App\Support\JournalMath;
use App\Support\OneAtATime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Month-end and year-end. Closing a month is the external auditor's task (decision D-11): until the clinic has an auditor user the
 * owner may do it, so the clinic is never stuck; once an auditor user exists, only the auditor can close or reopen.
 */
class PeriodClosing
{
    // ── who may close ───────────────────────────────────────────────────

    public static function hasAuditor(int $companyId): bool
    {
        return User::withoutGlobalScopes()->where('company_id', $companyId)->where('role', 'auditor')->where('is_active', true)->exists();
    }

    /** The person who closes: the auditor; the owner only while there is no auditor user. */
    public static function canDecide(User $user): bool
    {
        if ($user->role === 'auditor') {
            return true;
        }

        return $user->role === 'owner' && ! self::hasAuditor((int) $user->company_id);
    }

    private static function authorize(User $user, string $field = 'month'): void
    {
        if (! self::canDecide($user)) {
            throw ValidationException::withMessages([$field => __('ui.me_not_allowed')]);
        }
    }

    // ── months ──────────────────────────────────────────────────────────

    /** @return list<string> "YYYY-MM" of every closed month */
    public static function closedKeys(int $companyId): array
    {
        return AccountingPeriod::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'closed')->get(['year', 'month'])
            ->map(fn ($p) => sprintf('%04d-%02d', $p->year, $p->month))->sort()->values()->all();
    }

    public static function months(int $companyId, int $year): array
    {
        $states  = ClosingMath::monthStates($year, self::closedKeys($companyId), today()->toDateString());
        $periods = AccountingPeriod::withoutGlobalScopes()->where('company_id', $companyId)->where('year', $year)->get()->keyBy('month');
        $names   = User::withoutGlobalScopes()->whereIn('id', $periods->pluck('closed_by')->merge($periods->pluck('reopened_by'))->filter()->unique())->pluck('name', 'id');
        $out     = [];

        foreach ($states as $key => $state) {
            $p = $periods->get((int) substr($key, 5, 2));
            $out[] = [
                'key' => $key, 'month' => (int) substr($key, 5, 2), 'state' => $state, 'ended' => ClosingMath::hasEnded($key, today()->toDateString()),
                'closed_at' => $state === 'closed' ? $p?->closed_at?->format('Y-m-d H:i') : null, 'closed_by' => $state === 'closed' ? ($names[$p?->closed_by] ?? null) : null,
                'reopened_at' => $p?->reopened_at?->format('Y-m-d H:i'), 'reopened_by' => $names[$p?->reopened_by] ?? null, 'reopen_reason' => $p?->reopen_reason,
            ];
        }

        return $out;
    }

    /** What is still open in a month: the auditor should look at these before closing. */
    public static function checklist(int $companyId, int $year, int $month): array
    {
        $from = Carbon::create($year, $month, 1)->startOfDay();
        $to   = $from->copy()->endOfMonth();

        $items = [
            'draft_invoices'      => [Invoice::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'draft')->whereBetween('invoice_date', [$from->toDateString(), $to->toDateString()])->count(), '/invoices'],
            'open_shifts'         => [CashierShift::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'open')->where('opened_at', '<=', $to)->count(), '/cashier'],
            'draft_claims'        => [Claim::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'draft')->whereBetween('created_at', [$from, $to])->count(), '/claims'],
            'unposted_bills'      => [SupplierBill::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'posted')->whereNull('journal_entry_id')->whereBetween('bill_date', [$from->toDateString(), $to->toDateString()])->count(), '/bills'],
            'pending_adjustments' => [AdjustmentEntry::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'pending')->whereBetween('entry_date', [$from->toDateString(), $to->toDateString()])->count(), '/auditor/closing'],
        ];

        return collect($items)->map(fn ($v, $k) => ['key' => $k, 'count' => $v[0], 'url' => $v[1]])->values()->all();
    }

    private static function openCount(array $checklist): int
    {
        return (int) array_sum(array_column($checklist, 'count'));
    }

    private static function key(int $year, int $month): string
    {
        return sprintf('%04d-%02d', $year, $month);
    }

    public static function close(User $user, int $year, int $month, bool $acknowledged = false): AccountingPeriod
    {
        self::authorize($user);
        $cid = (int) $user->company_id;
        $key = self::key($year, $month);

        return OneAtATime::run($cid, function () use ($user, $year, $month, $acknowledged, $cid, $key) {
            if (! ClosingMath::hasEnded($key, today()->toDateString())) {
                throw ValidationException::withMessages(['month' => __('ui.me_not_ended')]);
            }
            if (in_array($key, self::closedKeys($cid), true)) {
                throw ValidationException::withMessages(['month' => __('ui.me_already_closed')]);
            }
            $open = self::openCount(self::checklist($cid, $year, $month));
            if ($open > 0 && ! $acknowledged) {
                throw ValidationException::withMessages(['acknowledge' => __('ui.me_items_open', ['n' => $open])]);
            }

            $p = AccountingPeriod::withoutGlobalScopes()->updateOrCreate(
                ['company_id' => $cid, 'year' => $year, 'month' => $month],
                ['status' => 'closed', 'closed_at' => now(), 'closed_by' => $user->id],
            );

            Audit::record('period.closed', "Month {$key} closed".($open ? " with {$open} open items" : ''), null, ['month' => $key, 'open_items' => $open]);

            return $p;
        });
    }

    public static function reopen(User $user, int $year, int $month, string $reason): AccountingPeriod
    {
        self::authorize($user);
        $cid = (int) $user->company_id;
        $key = self::key($year, $month);

        return OneAtATime::run($cid, function () use ($user, $year, $month, $reason, $cid, $key) {
            $closed = self::closedKeys($cid);

            if (! in_array($key, $closed, true)) {
                throw ValidationException::withMessages(['month' => __('ui.me_not_closed')]);
            }
            if ($later = ClosingMath::reopenBlockedBy($key, $closed)) {
                throw ValidationException::withMessages(['month' => __('ui.me_later_closed', ['month' => $later])]);
            }
            if (YearClosing::withoutGlobalScopes()->where('company_id', $cid)->where('year', $year)->where('status', 'closed')->exists()) {
                throw ValidationException::withMessages(['month' => __('ui.me_year_closed_first')]);
            }

            $p = AccountingPeriod::withoutGlobalScopes()->where('company_id', $cid)->where('year', $year)->where('month', $month)->firstOrFail();
            $p->update(['status' => 'open', 'reopened_at' => now(), 'reopened_by' => $user->id, 'reopen_reason' => $reason]);

            Audit::record('period.reopened', "Month {$key} reopened: {$reason}", null, ['month' => $key, 'reason' => $reason]);

            return $p;
        });
    }

    // ── the year ────────────────────────────────────────────────────────

    public static function yearClosing(int $companyId, int $year): ?YearClosing
    {
        return YearClosing::withoutGlobalScopes()->where('company_id', $companyId)->where('year', $year)->first();
    }

    /** The entry that would be posted, and whether the year is ready for it. */
    public static function yearPreview(int $companyId, int $year): array
    {
        $rows = DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('l.company_id', $companyId)->whereBetween('e.date', ["{$year}-01-01", "{$year}-12-31"])->whereIn('a.type', ['income', 'expense'])
            ->where(fn ($w) => $w->whereNull('e.source_type')->orWhere('e.source_type', '!=', YearClosing::class))
            ->groupBy('a.code')->selectRaw('a.code as code, coalesce(sum(l.debit) - sum(l.credit), 0) as net')->get()
            ->map(fn ($r) => ['code' => $r->code, 'net' => round((float) $r->net, 2)])->all();

        $entry  = ClosingMath::yearEntry($rows);
        $closed = self::closedKeys($companyId);
        $names  = \App\Models\Account::withoutGlobalScopes()->where('company_id', $companyId)->get(['code', 'name', 'name_ar'])->keyBy('code');
        $done   = self::yearClosing($companyId, $year);

        $months = array_filter(array_map(fn ($m) => self::key($year, $m), range(1, 11)), fn ($k) => ! in_array($k, $closed, true));
        $blockers = [];
        if (today()->lte(Carbon::create($year, 12, 31))) {
            $blockers[] = 'year_not_ended';
        }
        if ($months) {
            $blockers[] = 'months_open';
        }
        if (in_array(self::key($year, 12), $closed, true)) {
            $blockers[] = 'december_closed';
        }
        if ($done?->isClosed()) {
            $blockers[] = 'already_closed';
        }
        if (! $entry['lines']) {
            $blockers[] = 'nothing_to_close';
        }

        return [
            'year' => $year, 'profit' => $entry['profit'], 'total' => $entry['total'], 'open_months' => array_values($months), 'blockers' => $blockers, 'ready' => $blockers === [],
            'lines' => array_map(fn ($l) => $l + ['name' => $names[$l['account']]->name ?? null, 'name_ar' => $names[$l['account']]->name_ar ?? null], $entry['lines']),
            'closed' => $done?->isClosed() ?? false, 'closing' => $done ? [
                'status' => $done->status, 'profit' => (float) $done->profit, 'closed_at' => $done->closed_at?->format('Y-m-d H:i'), 'reopened_at' => $done->reopened_at?->format('Y-m-d H:i'),
                'reopen_reason' => $done->reopen_reason, 'entry_id' => $done->journal_entry_id,
            ] : null,
        ];
    }

    public static function closeYear(User $user, int $year): YearClosing
    {
        self::authorize($user, 'year');
        $cid = (int) $user->company_id;

        return OneAtATime::run($cid, function () use ($user, $year, $cid) {
            $p = self::yearPreview($cid, $year);

            if (! $p['ready']) {
                throw ValidationException::withMessages(['year' => __('ui.me_year_blocked_'.$p['blockers'][0])]);
            }

            $row = YearClosing::withoutGlobalScopes()->updateOrCreate(['company_id' => $cid, 'year' => $year], [
                'status' => 'closed', 'profit' => $p['profit'], 'closed_by' => $user->id, 'closed_at' => now(), 'reopened_by' => null, 'reopened_at' => null, 'reopen_reason' => null,
                'journal_entry_id' => null, 'reversal_entry_id' => null,
            ]);
            $entry = JournalService::post($cid, "{$year}-12-31", "Year-end closing {$year}", array_map(fn ($l) => ['account' => $l['account'], 'debit' => $l['debit'], 'credit' => $l['credit']], $p['lines']), $row, null, $user->id, 'year');
            $row->update(['journal_entry_id' => $entry->id]);

            Audit::record('year.closed', "Year {$year} closed: profit {$p['profit']} moved to retained earnings", $row, ['year' => $year, 'profit' => $p['profit']]);

            return $row;
        });
    }

    /** Undoes the year-end entry (dated 31 December like the original, so no other year is touched) and reopens December. */
    public static function reopenYear(User $user, int $year, string $reason): YearClosing
    {
        self::authorize($user, 'year');
        $cid = (int) $user->company_id;

        return OneAtATime::run($cid, function () use ($user, $year, $reason, $cid) {
            $row = self::yearClosing($cid, $year);

            if (! $row || ! $row->isClosed()) {
                throw ValidationException::withMessages(['year' => __('ui.me_year_not_closed')]);
            }
            $closed = self::closedKeys($cid);
            if ($later = ClosingMath::reopenBlockedBy(self::key($year, 12), $closed)) {
                throw ValidationException::withMessages(['year' => __('ui.me_later_closed', ['month' => $later])]);
            }

            if (in_array(self::key($year, 12), $closed, true)) {
                AccountingPeriod::withoutGlobalScopes()->where('company_id', $cid)->where('year', $year)->where('month', 12)
                    ->update(['status' => 'open', 'reopened_at' => now(), 'reopened_by' => $user->id, 'reopen_reason' => $reason]);
            }
            $reversal = null;
            if ($row->journal_entry_id) {
                $orig  = \App\Models\JournalEntry::withoutGlobalScopes()->findOrFail($row->journal_entry_id);
                $lines = JournalMath::reversed($orig->lines()->withoutGlobalScopes()->with(['account' => fn ($q) => $q->withoutGlobalScopes()])->get()->map(fn ($l) => [
                    'account' => $l->account->code, 'debit' => (float) $l->debit, 'credit' => (float) $l->credit,
                ])->all());
                $reversal = JournalService::post($cid, "{$year}-12-31", "Reversal of {$orig->number} — {$reason}", $lines, $row, null, $user->id, 'year', $orig->id, $reason);
            }
            $row->update(['status' => 'reopened', 'reopened_by' => $user->id, 'reopened_at' => now(), 'reopen_reason' => $reason, 'reversal_entry_id' => $reversal?->id]);

            Audit::record('year.reopened', "Year {$year} reopened: {$reason}", $row, ['year' => $year, 'reason' => $reason]);

            return $row->refresh();
        });
    }
}
