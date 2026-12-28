<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Services\AgingService;
use App\Support\ListExport;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Who owes us and who we owe, by how late it is. */
class AgingController extends Controller
{
    public function index(Request $request)
    {
        $tab = in_array($request->query('tab'), AgingService::TABS, true) ? $request->query('tab') : 'patients';
        $u   = auth()->user();

        $report = AgingService::report($u->company_id, $tab);

        if (ListExport::wanted($request)) {
            $t  = ListExport::t($request);
            $ar = ListExport::locale($request) === 'ar';
            $rows = array_map(fn ($r) => array_merge([$ar && $r['party']['name_ar'] ? $r['party']['name_ar'] : $r['party']['name']], array_map(fn ($b) => ListExport::n($r['buckets'][$b] ?? 0), $report['buckets']), [ListExport::n($r['total'])]), $report['rows']->all());
            $rows[] = array_merge([[$t('ag_total'), 'b']], array_map(fn ($b) => [(float) ($report['totals'][$b] ?? 0), 'bn'], $report['buckets']), [[(float) $report['total'], 'bn']]);

            return ListExport::send($request, 'aging-'.$tab, $t('ag_tab_'.$tab), array_merge([$t('ag_party')], array_map(fn ($b) => $t('ag_band_'.$b), $report['buckets']), [$t('ag_total')]), $rows, [$t('ag_as_of', ['date' => $report['as_of']])], [34, 16, 16, 16, 16, 16, 16]);
        }

        return Inertia::render('Aging/Index', [
            'report'   => $report,
            'tab'      => $tab,
            'currency' => $u->company->currency,
            'insurance' => $u->company->hasFeature('insurance'),
        ]);
    }
}
