<?php

namespace App\Services;

use App\Models\CashierShift;
use App\Models\Expense;
use App\Models\User;
use App\Support\ShiftMath;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Which drawer an expense in cash was paid from, so that it is charged once:
 *   an open shift             the entry credits cash, and the drawer is expected to hold that much less
 *   a shift closed short      the count already took the money out of cash and into Cash over/short (5910): the entry credits 5910 instead
 *   the safe                  no shift
 * What is left of a shortage = 5910 on the entries of the shift, less the expenses booked against it.
 */
class ExpenseDrawer
{
    public const SAFE = 'safe';

    /** What happened to the money of an expense voided after its shift was closed. */
    public const MISTAKE  = 'mistake';     // typed wrong: the count of the drawer stands
    public const RETURNED = 'returned';    // it came back to the safe

    /** Who may use the drawer of somebody else, or explain a shortage. Not the cashier: he would clear his own. */
    private const MANAGERS = ['owner', 'branch_manager', 'accountant'];

    /** How long a shortage is asked about. A shift with an expense voided in that time is asked about too, so that a wrong one can be recorded again. */
    private const ASKED_FOR_DAYS = 30;

    public static function isManager(User $by): bool
    {
        return in_array($by->role, self::MANAGERS, true);
    }

    /**
     * The drawers of these branches that may have paid: every open one, and the closed ones that still have a shortage,
     * for 30 days after the closing or after an expense on them was voided.
     *
     * @param  array<int, int>  $branches
     * @return Collection<int, array{shift: CashierShift, left: float}> by shift id, the open ones first, then the newest
     */
    private static function all(int $companyId, array $branches): Collection
    {
        $shifts = fn () => CashierShift::withoutGlobalScopes()->with('cashier:id,name')->where('company_id', $companyId)->whereIn('branch_id', $branches);
        $short  = self::shortages($companyId);

        return $shifts()->where('status', 'open')->orderByDesc('id')->get()->map(fn (CashierShift $s) => ['shift' => $s, 'left' => PaymentService::totals($s)['expected']])
            ->concat($shifts()->where('status', 'closed')->whereKey(array_keys($short))
                ->where(fn ($q) => $q->where('closed_at', '>=', today()->subDays(self::ASKED_FOR_DAYS))->orWhereIn('id', DB::table('expenses')->where('company_id', $companyId)->whereNotNull('shift_id')->where('voided_at', '>=', today()->subDays(self::ASKED_FOR_DAYS))->select('shift_id')))->orderByDesc('id')->get()->map(fn (CashierShift $s) => ['shift' => $s, 'left' => $short[$s->id]]))
            ->keyBy(fn (array $d) => $d['shift']->id);
    }

    /** @return array<int, float> shift id => the part of its shortage no expense explains yet */
    private static function shortages(int $companyId): array
    {
        $posted = DB::table('journal_entries as e')->join('journal_lines as l', 'l.journal_entry_id', '=', 'e.id')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('e.company_id', $companyId)->where('e.source_type', CashierShift::class)->where('a.code', '5910')
            ->groupBy('e.source_id')->selectRaw('e.source_id as id, sum(l.debit) - sum(l.credit) as v')->pluck('v', 'id');
        $explained = self::explained($companyId);

        return $posted->map(fn ($v, $id) => round((float) $v - ($explained[$id] ?? 0), 2))->filter(fn (float $v) => $v > 0.004)->all();
    }

    /** @return array<int, float> shift id => the expenses booked against its shortage */
    public static function explained(int $companyId): array
    {
        return DB::table('expenses as x')->join('journal_lines as l', 'l.journal_entry_id', '=', 'x.journal_entry_id')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('x.company_id', $companyId)->where('x.status', 'posted')->whereNotNull('x.shift_id')->where('a.code', '5910')->where('l.credit', '>', 0)
            ->groupBy('x.shift_id')->selectRaw('x.shift_id as id, sum(l.credit) as v')->pluck('v', 'id')->map(fn ($v) => (float) $v)->all();
    }

    /** Could this drawer have paid that much? A closed one only when at least half of it is missing there: the drawer may also have been a little over. */
    private static function mayHavePaid(array $drawer, float $amount): bool
    {
        return $drawer['shift']->isOpen() || $drawer['left'] * 2 >= $amount - 0.004;
    }

    private static function mayUse(User $by, array $drawer): bool
    {
        return self::isManager($by) || ($drawer['shift']->isOpen() && $drawer['shift']->cashier_id === $by->id);
    }

    /**
     * What the form offers besides the safe.
     *
     * @param  array<int, int>  $branches
     */
    public static function choices(User $by, array $branches): array
    {
        return self::all($by->company_id, $branches)->filter(fn (array $d) => self::mayUse($by, $d))->map(fn (array $d) => [
            'id' => $d['shift']->id, 'branch_id' => $d['shift']->branch_id, 'number' => $d['shift']->number, 'cashier' => $d['shift']->cashier?->name,
            'open' => $d['shift']->isOpen(), 'left' => $d['left'], 'opened' => $d['shift']->opened_at->toDateString(),
        ])->values()->all();
    }

    /**
     * The shift that paid, or null for the safe. Call inside OneAtATime::run, so the shift cannot be closed in between.
     *
     * @throws ValidationException when the place is not said, or could not have paid this
     */
    public static function pick(User $by, ?int $branchId, ?string $drawer, float $amount, Carbon $date): ?CashierShift
    {
        $all   = self::all($by->company_id, [(int) $branchId]);
        $maybe = $all->filter(fn (array $d) => self::mayHavePaid($d, $amount));
        $fail  = fn (string $field, string $text) => throw ValidationException::withMessages([$field => $text]);

        // somebody who may not explain a shortage does not book around it either
        if (! self::isManager($by) && ($drawer === null || $drawer === self::SAFE) && $maybe->contains(fn (array $d) => ! $d['shift']->isOpen())) {
            $fail('drawer', __('ui.px_drawer_manager'));
        }
        if ($drawer === null) {
            return $maybe->isEmpty() ? null : $fail('drawer', __('ui.px_drawer_needed'));
        }
        if ($drawer === self::SAFE) {
            return null;
        }

        $d = ctype_digit($drawer) ? $all->get((int) $drawer) : null;
        if (! $d || ! self::mayUse($by, $d)) {
            $fail('drawer', __('ui.px_drawer_gone'));
        }

        $shift = $d['shift'];
        if ($date->lessThan($shift->opened_at->copy()->startOfDay())) {
            $fail('expense_date', __('ui.px_drawer_date', ['date' => $shift->opened_at->toDateString()]));
        }
        if ($shift->isOpen() && $amount > $d['left'] + 0.004) {
            $fail('amount', __('ui.px_drawer_holds', ['available' => number_format(max(0, $d['left']), 2)]));
        }
        if (! self::mayHavePaid($d, $amount)) {
            $fail('amount', __('ui.px_drawer_short', ['short' => number_format($d['left'], 2)]));
        }

        return $shift;
    }

    /**
     * After the reversal of an expense whose shift is closed. The reversal alone puts the money back where the entry took it from:
     * cash when the drawer was open, the shortage when it was closed. Nothing more is needed when that is what happened.
     */
    public static function settleVoid(Expense $expense, CashierShift $shift, User $by, string $money): void
    {
        $againstShortage = DB::table('journal_lines as l')->join('accounts as a', 'a.id', '=', 'l.account_id')->where('l.journal_entry_id', $expense->journal_entry_id)
            ->where('a.code', '5910')->where('l.credit', '>', 0)->exists();

        if ($againstShortage === ($money === self::MISTAKE)) {
            return;
        }

        // minus: cash goes down again to what was counted. plus: the money that came back is not missing any more
        $lines = ShiftMath::entry($money === self::MISTAKE ? -(float) $expense->total : (float) $expense->total);
        JournalService::post($expense->company_id, now(), "Cash over/short — shift {$shift->number}, expense {$expense->number} voided", $lines, $shift, $expense->branch_id, $by->id, 'reason');
    }
}
