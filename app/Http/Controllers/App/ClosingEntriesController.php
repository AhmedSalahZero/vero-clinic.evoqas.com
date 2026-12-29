<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\AdjustmentAttachment;
use App\Models\AdjustmentEntry;
use App\Models\Branch;
use App\Models\User;
use App\Models\YearClosing;
use App\Rules\Day;
use App\Services\AdjustmentService;
use App\Support\Navigation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** "Closing entries" in the auditor area: the year-end entries, and the adjustment entries (written by one person, approved by another). */
class ClosingEntriesController extends Controller
{
    private function base(): array
    {
        $user = auth()->user();

        return [
            'currency' => $user->company->currency,
            'tabs'     => collect(['journal', 'ledger', 'coa', 'trial', 'bookscheck', 'closing'])->filter(fn ($id) => Navigation::allows($user, $id))->values()->all(),
        ];
    }

    public function index(): Response
    {
        $u = auth()->user();

        $years = YearClosing::query()->orderByDesc('year')->get()->map(fn (YearClosing $y) => [
            'year' => $y->year, 'status' => $y->status, 'profit' => (float) $y->profit, 'entry_id' => $y->journal_entry_id, 'reversal_id' => $y->reversal_entry_id,
            'closed_at' => $y->closed_at?->format('Y-m-d H:i'), 'reopened_at' => $y->reopened_at?->format('Y-m-d H:i'), 'reopen_reason' => $y->reopen_reason,
        ])->values();

        $list = AdjustmentEntry::query()->with(['creator:id,name', 'decider:id,name'])->withSum('lines as total', 'debit')->orderByDesc('id')->limit(100)->get()->map(fn (AdjustmentEntry $a) => [
            'id' => $a->id, 'number' => $a->number, 'date' => $a->entry_date->toDateString(), 'memo' => $a->memo, 'status' => $a->status, 'total' => (float) $a->total,
            'by' => $a->creator?->name, 'decided_by' => $a->decider?->name, 'can_decide' => $a->status === 'pending' && in_array($u->role, AdjustmentService::APPROVERS, true) && (int) $a->created_by !== (int) $u->id,
        ])->values();

        return Inertia::render('Auditor/Closing', $this->base() + [
            'years' => $years, 'adjustments' => $list, 'can_create' => in_array($u->role, AdjustmentService::CREATORS, true),
        ]);
    }

    public function create(): Response
    {
        abort_unless(in_array(auth()->user()->role, AdjustmentService::CREATORS, true), 403, __('errors.forbidden'));

        return Inertia::render('Auditor/AdjustmentForm', $this->base() + [
            'accounts' => Account::query()->whereNotIn('code', AdjustmentService::NOT_ALLOWED)->orderBy('code')->get(['code', 'name', 'name_ar'])->values(),
            'branch_list' => Branch::query()->where('is_active', true)->orderBy('id')->get(['id', 'name', 'name_ar'])->values(),
            'today' => today()->toDateString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'entry_date' => ['required', 'date', new Day(Day::MONEY), 'before_or_equal:today'], 'memo' => ['required', 'string', 'min:3', 'max:255'], 'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->where('company_id', $request->user()->company_id)],
            'lines' => ['required', 'array', 'min:2', 'max:30'], 'lines.*.account_code' => ['nullable', 'string', 'max:10'],
            'lines.*.debit' => ['nullable', 'numeric', 'min:0', 'max:999999999'], 'lines.*.credit' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'files' => ['required', 'array', 'min:1', 'max:'.AdjustmentService::MAX_FILES], 'files.*' => ['file', 'mimes:pdf,jpg,jpeg,png', \App\Support\UploadRules::pdfImages(), 'max:10240'],
        ]);

        $adj = AdjustmentService::create($request->user(), $d['entry_date'], $d['memo'], $d['lines'], $request->file('files', []), isset($d['branch_id']) ? (int) $d['branch_id'] : null);

        return redirect("/auditor/closing/adjustments/{$adj->id}")->with('success', __('ui.ce_created_ok'));
    }

    public function show(AdjustmentEntry $adjustment): Response
    {
        $u = auth()->user();
        $adjustment->load(['lines', 'attachments', 'creator:id,name', 'decider:id,name']);
        $names = Account::query()->whereIn('code', $adjustment->lines->pluck('account_code'))->get(['code', 'name', 'name_ar'])->keyBy('code');

        return Inertia::render('Auditor/Adjustment', $this->base() + [
            'adjustment' => [
                'id' => $adjustment->id, 'number' => $adjustment->number, 'date' => $adjustment->entry_date->toDateString(), 'memo' => $adjustment->memo, 'status' => $adjustment->status,
                'by' => $adjustment->creator?->name, 'decided_by' => $adjustment->decider?->name, 'decided_at' => $adjustment->decided_at?->format('Y-m-d H:i'), 'note' => $adjustment->decision_note,
                'entry_id' => $adjustment->journal_entry_id,
                'lines' => $adjustment->lines->map(fn ($l) => ['code' => $l->account_code, 'name' => $names[$l->account_code]->name ?? null, 'name_ar' => $names[$l->account_code]->name_ar ?? null, 'debit' => (float) $l->debit, 'credit' => (float) $l->credit])->values(),
                'files' => $adjustment->attachments->map(fn ($f) => ['id' => $f->id, 'name' => $f->name, 'size' => $f->size])->values(),
            ],
            'can_decide' => $adjustment->status === 'pending' && in_array($u->role, AdjustmentService::APPROVERS, true) && (int) $adjustment->created_by !== (int) $u->id,
            'waiting_for_other' => $adjustment->status === 'pending' && (int) $adjustment->created_by === (int) $u->id,
        ]);
    }

    public function approve(Request $request, AdjustmentEntry $adjustment): RedirectResponse
    {
        AdjustmentService::approve($request->user(), $adjustment);

        return back()->with('success', __('ui.ce_approved_ok'));
    }

    public function reject(Request $request, AdjustmentEntry $adjustment): RedirectResponse
    {
        $d = $request->validate(['note' => ['required', 'string', 'min:3', 'max:255']]);
        AdjustmentService::reject($request->user(), $adjustment, $d['note']);

        return back()->with('success', __('ui.ce_rejected_ok'));
    }

    public function file(AdjustmentAttachment $file)
    {
        abort_unless(Storage::disk('local')->exists($file->path), 404);

        return Storage::disk('local')->download($file->path, $file->name);
    }
}
