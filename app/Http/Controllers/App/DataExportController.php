<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Services\Audit;
use App\Services\DataExportService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Export my data": the clinic's own records as CSV files in one zip, for the clinic owner only. The medical records are asked for on purpose (a tick).
 * Every export is written in the audit trail with what it held.
 */
class DataExportController extends Controller
{
    public function index(): Response
    {
        $this->mustBeOwner();

        return Inertia::render('DataExport/Index', [
            'groups'    => collect(DataExportService::overview(auth()->user()->company_id))->map(fn ($g, $key) => $g + ['key' => $key, 'sensitive' => in_array($key, DataExportService::SENSITIVE, true)])->values()->all(),
            'company'   => auth()->user()->company->name,
        ]);
    }

    public function download(Request $request)
    {
        $user = $this->mustBeOwner();

        $data = $request->validate([
            'groups'   => ['required', 'array', 'min:1'],
            'groups.*' => ['string', 'in:'.implode(',', array_keys(DataExportService::GROUPS))],
            'confirm'  => ['nullable', 'boolean'],
        ]);

        // the medical records are never taken by accident
        if (in_array('medical', $data['groups'], true) && ! $request->boolean('confirm')) {
            return back()->withErrors(['confirm' => __('ui.dx_confirm_needed')]);
        }

        $zip = DataExportService::build($user, $data['groups']);
        Audit::record('data.exported', 'Exported the clinic’s data ('.implode(', ', $data['groups']).')', null, ['groups' => $data['groups'], 'files' => count($zip['files']), 'rows' => array_sum($zip['files'])]);

        return response()->download($zip['path'], 'vero-data-'.preg_replace('/[^A-Za-z0-9]+/', '-', $user->company->name).'-'.today()->toDateString().'.zip', ['Content-Type' => 'application/zip'])->deleteFileAfterSend(true);
    }

    private function mustBeOwner()
    {
        $user = auth()->user();
        abort_unless($user->isOwner(), 403, __('errors.forbidden'));

        return $user;
    }
}
