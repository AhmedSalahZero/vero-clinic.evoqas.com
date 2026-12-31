<?php

namespace App\Services;

use App\Models\CashierShift;
use App\Models\JournalEntry;
use App\Models\User;
use App\Support\ShiftMath;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Which drawer an expense or a movement of the "Cash and bank" screen was paid from, so that it is charged once:
 *   an open shift             the entry credits cash, and the drawer is expected to hold that much less
 *   a shift closed short      the count already took the money out of cash and into Cash over/short (5910): the entry credits 5910 instead
 *                             (counted in another month: the entry credits cash, and a second one puts 5910 right on the day of the count)
 *   the safe                  no shift
 * What is left of a shortage = 5910 on the entries of the shift, less what was booked against it.
 */
class ExpenseDrawer
{
    public const SAFE = 'safe';

    /** What happened to the money of an expense or a movement voided after its shift was closed. */
    public const MISTAKE  = 'mistake';     // typed wrong: the count of the drawer stands
    public const RETURNED = 'returned';    // it came back to the safe

    /** Who may use the drawer of somebody else, or explain a shortage. Not the cashier: he would clear his own. */
    private const MANAGERS = ['owner', 'branch_manager', 'accountant'];

    /** How long a shortage is asked about. A shift with something voided on it in that time is asked about too, so that a wrong one can be recorded again. */
    private const ASKED_FOR_DAYS = 30;

    /** What a drawer pays: each row has a shift_id, a status and the entry it posted. */
    private const PAID_BY = ['expenses', 'money_movements'];

    public static function isManager(User $by): bool
    {
        return in_array($by->role, self::MANAGERS, true);
    }

    /**
     * The drawers of these branches that may have paid: every open one, and the closed ones that still have a shortage,
     * for 30 days after the closing or after something paid from them was voided.
     *
     * @param  array<int, int>  $branches
     * @return Collection<int, array{shift: CashierShift, left: float}> by shift id, the open ones first, then the newest
     */
    private static function all(int $companyId, array $branches): Collection
    {
        $shifts = fn () => CashierShift::withoutGlobalScopes()->with('cashier:id,name')->where('company_id', $companyId)->whereIn('branch_id', $branches);
        $short  = self::shortages($companyId);
        $since  = today()->subDays(self::ASKED_FOR_DAYS);

        return $shifts()->where('status', 'open')->orderByDesc('id')->get()->map(fn (CashierShift $s) => ['shift' => $s, 'left' => PaymentService::totals($s)['expected']])
            ->concat($shifts()->where('status', 'closed')->whereKey(array_keys($short))
                ->where(function ($q) use ($companyId, $since) {
                    $q->where('closed_at', '>=', $since);
                    foreach (self::PAID_BY as $table) {
                        $q->orWhereIn('id', DB::table($table)->where('company_id', $companyId)->whereNotNull('shift_id')->where('voided_at', '>=', $since)->select('shift_id'));
                    }
                })->orderByDesc('id')->get()->map(fn (CashierShift $s) => ['shift' => $s, 'left' => $short[$s->id]]))
            ->keyBy(fn (array $d) => $d['shift']->id);
    }

    /** @return array<int, float> shift id => the part of its shortage nothing explains yet */
    private static function shortages(int $companyId): array
    {
        $posted = DB::table('journal_entries as e')->join('journal_lines as l', 'l.journal_entry_id', '=', 'e.id')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('e.company_id', $companyId)->where('e.source_type', CashierShift::class)->where('a.code', '5910')
            ->groupBy('e.source_id')->selectRaw('e.source_id as id, sum(l.debit) - sum(l.credit) as v')->pluck('v', 'id');
        $explained = self::explained($companyId);

        return $posted->map(fn ($v, $id) => round((float) $v - ($explained[$id] ?? 0), 2))->filter(fn (float $v) => $v > 0.004)->all();
    }

    /** @return array<int, float> shift id => what was booked against its shortage */
    public static function explained(int $companyId): array
    {
        $sum = [];
        foreach (self::PAID_BY as $table) {
            $rows = DB::table("{$table} as x")->join('journal_lines as l', 'l.journal_entry_id', '=', 'x.journal_entry_id')->join('accounts as a', 'a.id', '=', 'l.account_id')
                ->where('x.company_id', $companyId)->where('x.status', 'posted')->whereNotNull('x.shift_id')->where('a.code', '5910')->where('l.credit', '>', 0)
                ->groupBy('x.shift_id')->selectRaw('x.shift_id as id, sum(l.credit) as v')->pluck('v', 'id');
            foreach ($rows as $id => $v) {
                $sum[$id] = round(($sum[$id] ?? 0) + (float) $v, 2);
            }
        }

        return $sum;
    }

    /**
     * What the safe of each branch holds: its cash in the books, less what its open drawers should hold.
     *
     * @param  array<int, int>  $branches
     * @return array<int, float> by branch id
     */
    public static function safe(int $companyId, array $branches): array
    {
        $open = CashierShift::withoutGlobalScopes()->where('company_id', $companyId)->whereIn('branch_id', $branches)->where('status', 'open')->get()
            ->groupBy('branch_id')->map(fn (Collection $shifts) => $shifts->sum(fn (CashierShift $s) => PaymentService::totals($s)['expected']));

        return collect($branches)->mapWithKeys(fn (int $id) => [$id => round(max(0, CashBalance::ledger($companyId, $id) - ($open[$id] ?? 0)), 2)])->all();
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
     * The day a closed drawer was counted, when what it paid on $date is booked apart from its shortage: the count was in another month.
     * The shortage is then put right on the day of the count, or one month would lose the money and the other win it. Null when the count is in the
     * same month, and when its month or year is closed: that stays as it was reported.
     */
    public static function countedApart(CashierShift $shift, Carbon $date): ?Carbon
    {
        $count = $shift->isOpen() ? null : $shift->closed_at->copy()->startOfDay();

        return $count && ! $count->isSameMonth($date) && ! self::reported($shift->company_id, $count) ? $count : null;
    }

    /**
     * The entries to reverse when something a drawer paid is voided: [entry, the day], null is today. A shortage put right on the day of the count goes
     * back on that day. The money of a mistake never left on its own day either, so its entry goes back there too, or the cash would be short of it from
     * the count until today. When that day is reported (its year or its VAT), all of it goes back today: no month then carries the loss twice.
     *
     * @param  Collection<int, JournalEntry>  $entries  all of the document
     * @return array{0: array<int, array{0: JournalEntry, 1: ?Carbon}>, 1: ?Carbon} and the day of the count, when that is where the shortage goes back
     *
     * @throws ValidationException when the accounts of the count were closed since
     */
    public static function takeBack(Collection $entries, ?CashierShift $shift, int $lastId, ?string $answer): array
    {
        $codes = fn (JournalEntry $e, array $sides = ['debit', 'credit']) => $e->lines->filter(fn ($l) => collect($sides)->contains(fn ($side) => $l->{$side} > 0))->map(fn ($l) => $l->account->code)->values()->all();
        $last  = $entries->firstWhere('id', $lastId);
        $count = $shift && $last && $codes($last, ['debit']) === ['1000'] && $codes($last, ['credit']) === ['5910'] ? $last->date : null;

        if ($count && self::reported($shift->company_id, $count)) {
            throw ValidationException::withMessages(['reason' => __('ui.mv_count_closed', ['month' => $count->format('Y-m')])]);
        }

        $mistake = $answer === self::MISTAKE;
        if ($count && $mistake && $entries->contains(fn (JournalEntry $e) => self::reported($e->company_id, $e->date)
            || (array_intersect($codes($e), [TaxService::VAT_OUTPUT, TaxService::VAT_INPUT]) && TaxService::isFiled($e->company_id, $e->date->year, $e->date->month)))) {
            $count = null;
        }

        return [$entries->map(fn (JournalEntry $e) => [$e, $count && ($mistake || $e->id === $lastId) ? $e->date : null])->all(), $count];
    }

    /** The month of this day is closed, or its year (which may be closed while its December is still open). */
    private static function reported(int $companyId, Carbon $day): bool
    {
        return AccountingPeriods::isClosed($companyId, $day) || PeriodClosing::yearClosing($companyId, $day->year)?->status === 'closed';
    }

    /**
     * The shift that paid, or null for the safe. Call inside OneAtATime::run, so the shift cannot be closed in between.
     *
     * @throws ValidationException when the place is not said, or could not have paid this
     */
    public static function pick(User $by, ?int $branchId, ?string $drawer, float $amount, Carbon $date, string $dateField = 'expense_date'): ?CashierShift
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
            $fail($dateField, __('ui.px_drawer_date', ['date' => $shift->opened_at->toDateString()]));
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
     * After the reversal of an expense or a movement whose shift is closed. The reversal alone puts the money back where the entry took it from:
     * cash when the drawer was open, the shortage when it was closed. Nothing more is needed when that is what happened.
     *
     * @param  string  $what  the document in the memo: "expense EX-2026-11-00001"
     * @param  ?Carbon  $on  the day the shortage was explained on, when that is not today
     */
    public static function settleVoid(CashierShift $shift, int $entryId, float $amount, string $what, ?int $branchId, User $by, string $money, ?Carbon $on = null): void
    {
        $againstShortage = DB::table('journal_lines as l')->join('accounts as a', 'a.id', '=', 'l.account_id')->where('l.journal_entry_id', $entryId)
            ->where('a.code', '5910')->where('l.credit', '>', 0)->exists();

        if ($againstShortage === ($money === self::MISTAKE)) {
            return;
        }

        // minus: cash goes down again to what was counted. plus: the money that came back is not missing any more
        $lines = ShiftMath::entry($money === self::MISTAKE ? -$amount : $amount);
        JournalService::post($shift->company_id, $on ?? now(), "Cash over/short — shift {$shift->number}, {$what} voided", $lines, $shift, $branchId, $by->id, 'reason');
    }
}
