<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Services\AnalysisService;
use App\Services\Audit;
use App\Support\AnalysisMath;
use App\Support\Branches;
use App\Support\ReportCatalog;
use App\Support\XlsxWriter;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Reports centre (every report in one place) and the analysis reports. Who may open what follows the side menu; the analysis reports are for the people
 * who look after the clinic (a doctor sees only his own figures). Every analysis report can be downloaded as Excel and printed.
 */
class ReportsController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Reports/Index', ['groups' => ReportCatalog::for(auth()->user())]);
    }

    public function analysis(Request $request, string $tab)
    {
        $user = auth()->user();
        abort_unless(in_array($tab, AnalysisService::tabsFor($user), true), 403, __('errors.forbidden'));

        [$from, $to] = $this->range($request);
        $branch = $this->branch($request);
        $report = AnalysisService::build($user, $tab, $from, $to, $branch);

        if ($request->query('export') === 'xlsx') {
            return $this->download($report, $user, $branch);
        }

        return Inertia::render('Reports/Analysis', [
            'report'   => $report,
            'tabs'     => AnalysisService::tabsFor($user),
            'filters'  => ['from' => $from, 'to' => $to, 'branch' => $branch ?: ''],
            'branch_list' => $user->role === 'doctor' || $user->branch_id ? [] : Branch::query()->orderBy('id')->get(['id', 'name', 'name_ar'])->all(),
            'today'    => today()->toDateString(),
            'currency' => $user->company->currency,
        ]);
    }

    /** The stretch asked for: this month so far unless said otherwise; never backwards, never more than five years. */
    private function range(Request $request): array
    {
        $ok   = fn ($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4));
        $from = $ok($request->query('from')) ? $request->query('from') : today()->startOfMonth()->toDateString();
        $to   = $ok($request->query('to')) ? $request->query('to') : today()->toDateString();

        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        if (AnalysisMath::days($from, $to) > 366 * 5) {
            $from = date('Y-m-d', strtotime($to.' -5 years +1 day'));
        }

        return [$from, $to];
    }

    private function branch(Request $request): int
    {
        $user = auth()->user();

        if ($user->branch_id) {
            return (int) $user->branch_id;                         // a person tied to one branch sees that branch
        }

        if ($request->query('branch') === 'all') {
            return 0;                                              // asked for every branch, whatever the top bar says
        }

        $asked = (int) $request->query('branch', 0);

        return $asked && Branch::query()->whereKey($asked)->exists() ? $asked : Branches::current();
    }

    private function download(array $report, $user, int $branch)
    {
        $t      = fn (string $key, array $rep = []) => __('ui.'.$key, $rep);
        $arabic = app()->getLocale() === 'ar';
        $sheets = AnalysisService::sheets($report, $t, $arabic);

        // a first sheet that says what this is
        array_unshift($sheets, ['name' => $t('an_cover'), 'rtl' => $arabic, 'widths' => [28, 40], 'rows' => [
            [[$user->company->nameIn(app()->getLocale()), 't']], [[$t('an_tab_'.$report['tab']), 'b']], [],
            [$t('an_from'), $report['from']], [$t('an_to'), $report['to']], [$t('an_vs_label'), $report['prev']['from'].' → '.$report['prev']['to']],
            [$t('an_branch'), $branch ? (Branch::query()->whereKey($branch)->value($arabic ? 'name_ar' : 'name') ?: Branch::query()->whereKey($branch)->value('name')) : $t('an_all_branches')],
            ...(isset($report['one_branch']) ? [[$t('an_people_note')]] : []),
        ]]);

        Audit::record('report.exported', "Downloaded the {$report['tab']} analysis", null, ['tab' => $report['tab'], 'from' => $report['from'], 'to' => $report['to']]);

        return response(XlsxWriter::build($sheets), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="analysis-'.$report['tab'].'-'.$report['from'].'-to-'.$report['to'].'.xlsx"',
        ]);
    }
}
