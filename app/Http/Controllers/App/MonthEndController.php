<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\JournalEntry;
use App\Services\PeriodClosing;
use App\Services\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Month-end: which months are open or closed, what is still open in a month, and the year-end. Everyone concerned sees the checklist;
 * closing and reopening belongs to the external auditor (the owner only while the clinic has no auditor user).
 */
class MonthEndController extends Controller
{
    /** The year asked for, else the year of the month asked for, else the year of last month: in January that is the one to close. */
    private function year(Request $r): int
    {
        foreach ([$r->input('year'), substr((string) $r->input('month'), 0, 4)] as $y) {
            if ((int) $y >= 2000 && (int) $y <= 2100) {
                return (int) $y;
            }
        }

        return today()->startOfMonth()->subMonth()->year;
    }

    /** [year, month] from "2026-10". */
    private function month(Request $r): array
    {
        $m = (string) $r->input('month', '');
        abort_unless(preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $m, $x) === 1, 422);

        return [(int) $x[1], (int) $x[2]];
    }

    public function index(Request $request): Response
    {
        $u    = auth()->user();
        $id   = (int) $u->company_id;
        $year = $this->year($request);
        $months = PeriodClosing::months($id, $year);

        // The month shown: the one asked for, else the oldest month that has ended and is still open (first from where the
        // organization's entries begin), else the latest month so far.
        $asked = (string) $request->query('month', '');
        $began = substr((string) JournalEntry::query()->where('company_id', $id)->min('date'), 0, 7);
        $pick  = collect($months)->firstWhere('key', $asked)
            ?? collect($months)->first(fn ($m) => $m['state'] === 'open' && $m['ended'] && $began !== '' && $m['key'] >= $began)
            ?? collect($months)->first(fn ($m) => $m['state'] === 'open' && $m['ended'])
            ?? collect($months)->last(fn ($m) => $m['state'] !== 'future')
            ?? $months[0];

        return Inertia::render('MonthEnd/Index', [
            'year' => $year, 'months' => $months, 'selected' => $pick['key'],
            'checklist' => PeriodClosing::checklist($id, $year, $pick['month']),
            'can_decide' => PeriodClosing::canDecide($u), 'has_auditor' => PeriodClosing::hasAuditor($id),
            'is_owner' => $u->role === 'owner',
            'closing' => PeriodClosing::yearPreview($id, $year),
            'today' => today()->toDateString(),
        ]);
    }

    public function close(Request $request): RedirectResponse
    {
        $d = $request->validate(['month' => ['required', 'regex:/^\d{4}-\d{2}$/'], 'acknowledge' => ['sometimes', 'boolean']]);
        [$y, $m] = $this->month($request);
        PeriodClosing::close($request->user(), $y, $m, (bool) ($d['acknowledge'] ?? false));

        return back()->with('success', __('ui.me_closed_ok', ['month' => $d['month']]));
    }

    public function reopen(Request $request): RedirectResponse
    {
        $d = $request->validate(['month' => ['required', 'regex:/^\d{4}-\d{2}$/'], 'reason' => ['required', 'string', 'min:3', 'max:255']]);
        [$y, $m] = $this->month($request);
        PeriodClosing::reopen($request->user(), $y, $m, $d['reason']);

        return back()->with('success', __('ui.me_reopened_ok', ['month' => $d['month']]));
    }

    public function closeYear(Request $request): RedirectResponse
    {
        $d = $request->validate(['year' => ['required', 'integer', 'between:2000,2100']]);
        PeriodClosing::closeYear($request->user(), (int) $d['year']);

        return back()->with('success', __('ui.me_year_closed_ok', ['year' => $d['year']]));
    }

    public function reopenYear(Request $request): RedirectResponse
    {
        $d = $request->validate(['year' => ['required', 'integer', 'between:2000,2100'], 'reason' => ['required', 'string', 'min:3', 'max:255']]);
        PeriodClosing::reopenYear($request->user(), (int) $d['year'], $d['reason']);

        return back()->with('success', __('ui.me_year_reopened_ok', ['year' => $d['year']]));
    }
}
