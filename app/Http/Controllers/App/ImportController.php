<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\ImportBatch;
use App\Services\ImportService;
use App\Support\Navigation;
use App\Support\OneAtATime;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Importing lists from Excel or CSV: patients, services, and the lines of the opening balances. Three steps: a template to fill in, an upload that is only CHECKED
 * (nothing is saved, every row is marked new, duplicate or error), and a confirmation that adds the new rows. Who may import a list is whoever may open its screen.
 */
class ImportController extends Controller
{
    private const SHOW = 300;                                              // rows listed in the preview (the counts cover them all)

    public function show(Request $request, string $type): Response
    {
        $user = $this->authorizeFor($type);
        $file = ImportService::find($user, $request->query('token'));

        $preview = null;
        if ($file) {
            $a = ImportService::analyze($type, $user, $file['path'], $file['ext']);
            $preview = [
                'token' => $request->query('token'), 'filename' => $file['name'], 'fatal' => $a['fatal'], 'missing' => $a['missing'], 'ignored' => array_slice($a['ignored'], 0, 10), 'counts' => $a['counts'],
                'rows' => array_slice($a['rows'], 0, self::SHOW), 'hidden' => max(0, count($a['rows']) - self::SHOW),
            ];
        }

        return Inertia::render('Imports/Show', [
            'type'    => $type,
            'columns' => array_map(fn ($c) => $c + ['aliases' => []], ImportService::columns($type, $user->company)),
            'preview' => $preview,
            'batches' => $type === 'opening' ? [] : ImportBatch::query()->with('creator:id,name')->where('type', $type)->latest('id')->limit(8)->get()->map(fn (ImportBatch $b) => [
                'id' => $b->id, 'filename' => $b->filename, 'total' => $b->rows_total, 'added' => $b->rows_added, 'duplicate' => $b->rows_duplicate, 'error' => $b->rows_error,
                'by' => $b->creator?->name, 'at' => $b->created_at->format('Y-m-d H:i'),
            ])->values(),
            'result'  => session('import_result'),
            'max_rows' => \App\Support\SpreadsheetReader::MAX_ROWS,
        ]);
    }

    public function template(Request $request, string $type)
    {
        $user   = $this->authorizeFor($type);
        $arabic = app()->getLocale() === 'ar';

        return response(ImportService::template($type, $user->company, $arabic), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="vero-import-'.$type.'-template.xlsx"',
        ]);
    }

    public function preview(Request $request, string $type): RedirectResponse
    {
        $user = $this->authorizeFor($type);
        // by the file's own extension: a workbook saved by one program is read as a zip by another, so its content type is not a reliable guide
        $request->validate(['file' => ['required', 'file', 'max:5120', function ($attribute, $value, $fail) {
            $value instanceof \Illuminate\Http\UploadedFile && in_array(strtolower($value->getClientOriginalExtension()), ['xlsx', 'csv', 'txt'], true) || $fail(__('ui.im_bad_file'));
        }]], ['file.*' => __('ui.im_bad_file')]);

        return redirect("/imports/{$type}?token=".ImportService::keep($request->file('file'), $user));
    }

    public function commit(Request $request, string $type): RedirectResponse
    {
        $user = $this->authorizeFor($type);
        abort_if($type === 'opening', 404);                                // those lines are only brought onto the opening-balances screen

        // one at a time: a file sent twice is found the first time only
        return OneAtATime::run($user->company_id, function () use ($request, $user, $type) {
            $file = ImportService::find($user, is_string($request->input('token')) ? $request->input('token') : null);
            if (! $file) {
                return redirect("/imports/{$type}")->withErrors(['file' => __('ui.im_expired')]);
            }

            $a = ImportService::analyze($type, $user, $file['path'], $file['ext']);
            if ($a['fatal'] || $a['counts']['new'] === 0) {
                return redirect("/imports/{$type}?token=".$request->input('token'))->withErrors(['file' => $a['fatal'] ? __('ui.im_fatal_'.$a['fatal']) : __('ui.im_nothing_new')]);
            }

            $batch = ImportService::commit($type, $user, $a, $file['name']);
            ImportService::forget($file);

            return redirect("/imports/{$type}")->with('import_result', ['added' => $batch->rows_added, 'duplicate' => $batch->rows_duplicate, 'error' => $batch->rows_error, 'file' => $batch->filename])
                ->with('success', __('ui.im_done', ['n' => $batch->rows_added]));
        });
    }

    private function authorizeFor(string $type)
    {
        abort_unless(in_array($type, ImportService::TYPES, true), 404);

        $user = auth()->user();
        abort_unless(Navigation::can($user, ImportService::SCREEN[$type]), 403, __('errors.forbidden'));

        return $user;
    }
}
