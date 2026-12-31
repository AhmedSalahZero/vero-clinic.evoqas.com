<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\StatementIssue;
use App\Rules\Day;
use App\Services\Audit;
use App\Services\StatementService;
use App\Support\FinancialRules;
use App\Support\Navigation;
use App\Support\Numbering;
use App\Support\StatementExport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Profit & loss, what we own and owe, cash flow — and "Issue statements": a numbered pack kept exactly as it was issued. */
class StatementController extends Controller
{
    private const MAX_DAYS = 1830;     // five years

    private function day(Request $r, string $key, string $default): string
    {
        try {
            $v = (string) $r->query($key, '');

            return $v !== '' ? Carbon::parse($v)->toDateString() : $default;
        } catch (\Throwable) {
            return $default;
        }
    }

    private function branches(): array
    {
        return Branch::query()->where('is_active', true)->orderBy('id')->get(['id', 'name', 'name_ar'])->all();
    }

    public function index(Request $request): Response
    {
        $user    = auth()->user();
        $from    = $this->day($request, 'from', today()->startOfMonth()->toDateString());
        $to      = $this->day($request, 'to', today()->toDateString());
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        $tooLong = Carbon::parse($from)->diffInDays($to) > self::MAX_DAYS;
        if ($tooLong) {
            $from = Carbon::parse($to)->subDays(self::MAX_DAYS)->toDateString();
        }
        $branch  = (int) $request->query('branch', 0) ?: null;
        $branch  = $branch && Branch::query()->whereKey($branch)->exists() ? $branch : null;
        $compare = $request->boolean('compare', true);
        $tab     = in_array($request->query('tab'), ['pl', 'bs', 'cf'], true) ? $request->query('tab') : 'pl';

        return Inertia::render('Statements/Index', [
            'pack'      => StatementService::pack($user->company, $from, $to, $branch, $compare),
            'filters'   => ['from' => $from, 'to' => $to, 'branch' => $branch ?: '', 'compare' => $compare, 'tab' => $tab],
            'too_long'  => $tooLong,
            'branch_list'  => $this->branches(),
            'can_trace' => Navigation::allows($user, 'ledger'),
            'today'     => today()->toDateString(),
        ]);
    }

    public function issueForm(): Response
    {
        $user = auth()->user();

        return Inertia::render('Statements/Issue', [
            'issued'   => StatementIssue::query()->orderByDesc('id')->limit(50)->get()->map(fn (StatementIssue $i) => [
                'id' => $i->id, 'number' => $i->number, 'from' => $i->period_from->toDateString(), 'to' => $i->period_to->toDateString(), 'is_draft' => $i->is_draft,
                'prepared_by' => $i->prepared_by, 'issued_on' => $i->created_at->toDateString(), 'branch' => $i->data['branch'] ?? null,
            ])->values(),
            'branch_list' => $this->branches(),
            'defaults' => ['from' => today()->startOfYear()->toDateString(), 'to' => today()->toDateString()],
            'today'    => today()->toDateString(),
        ]);
    }

    public function issue(Request $request): RedirectResponse
    {
        $user = auth()->user();
        $d = $request->validate([
            'from'      => ['required', 'date', new Day, 'after_or_equal:'.FinancialRules::MIN_DATE, 'before_or_equal:to'],
            'to'        => ['required', 'date', new Day, 'before_or_equal:today'],
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->where('company_id', $user->company_id)],
            'compare'   => ['nullable', 'boolean'],
        ]);

        if (Carbon::parse($d['from'])->diffInDays($d['to']) > self::MAX_DAYS) {
            return back()->withErrors(['from' => __('ui.st_too_long')]);
        }

        $company = $user->company;
        $pack    = StatementService::pack($company, $d['from'], $d['to'], $d['branch_id'] ?? null, (bool) ($d['compare'] ?? true));

        $issue = DB::transaction(function () use ($company, $user, $d, $pack) {
            DB::table('companies')->where('id', $company->id)->lockForUpdate()->first();
            $now = now();
            $ym  = Numbering::ym($now->year, $now->month);
            $seq = ((int) StatementIssue::withoutGlobalScopes()->where('company_id', $company->id)->where('series_ym', $ym)->max('seq')) + 1;

            return StatementIssue::withoutGlobalScopes()->create([
                'company_id' => $company->id, 'number' => Numbering::format('ST', $now->year, $now->month, $seq), 'series_ym' => $ym, 'seq' => $seq,
                'period_from' => $d['from'], 'period_to' => $d['to'], 'branch_id' => $d['branch_id'] ?? null, 'compare' => (bool) ($d['compare'] ?? true),
                'is_draft' => ! $pack['is_final'], 'locale' => app()->getLocale(), 'currency' => $company->currency, 'prepared_by' => $user->name,
                'data' => $pack, 'issued_by' => $user->id,
            ]);
        });

        Audit::record('statements.issued', "Issued financial statements {$issue->number} for {$d['from']} to {$d['to']}".($issue->is_draft ? ' (draft)' : ''), $issue, ['from' => $d['from'], 'to' => $d['to'], 'draft' => $issue->is_draft]);

        return redirect()->route('statements.show', $issue);
    }

    private function meta(StatementIssue $i, string $locale): array
    {
        return [
            'id' => $i->id, 'number' => $i->number, 'is_draft' => $i->is_draft, 'prepared_by' => $i->prepared_by, 'issued_on' => $i->created_at->toDateString(),
            'company' => ($i->company ?? auth()->user()->company)->nameIn($locale),
        ];
    }

    public function show(StatementIssue $issue): Response
    {
        return Inertia::render('Statements/Pack', ['issue' => $this->meta($issue, app()->getLocale()), 'pack' => $issue->data, 'currency' => $issue->currency]);
    }

    public function excel(Request $request, StatementIssue $issue)
    {
        $locale = in_array($request->query('lang'), ['en', 'ar'], true) ? $request->query('lang') : app()->getLocale();
        $bytes  = StatementExport::workbook($issue->data, $this->meta($issue, $locale), $locale);

        return response($bytes, 200, [
            'Content-Type'        => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$issue->number.'.xlsx"',
        ]);
    }
}
