<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Branch;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Audit;
use App\Services\BooksCheck;
use App\Services\JournalService;
use App\Support\Branches;
use App\Support\JournalSources;
use App\Support\LedgerMath;
use App\Support\ListExport;
use App\Support\Navigation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "For the auditor": the books as an accountant reads them — journal, general ledger and account statement, chart of accounts,
 * trial balance and the books check. Everything here is read-only, with one exception: the owner may reverse an entry that has no
 * document behind it (an entry that has one is undone from its document).
 */
class AuditorController extends Controller
{
    private const STATEMENT_LIMIT = 1000;

    private function base(): array
    {
        $user = auth()->user();

        return [
            'currency' => $user->company->currency,
            'tabs'     => collect(['journal', 'ledger', 'coa', 'trial', 'bookscheck', 'closing'])->filter(fn ($id) => Navigation::allows($user, $id))->values()->all(),
        ];
    }

    private function companyId(): int
    {
        return (int) auth()->user()->company_id;
    }

    private function date(Request $r, string $key, string $default): string
    {
        $v = (string) $r->query($key, '');

        try {
            return $v !== '' ? Carbon::parse($v)->toDateString() : $default;
        } catch (\Throwable) {
            return $default;
        }
    }

    // ── journal ─────────────────────────────────────────────────────────

    public function journal(Request $request)
    {
        $from = $this->date($request, 'from', today()->startOfMonth()->toDateString());
        $to   = $this->date($request, 'to', today()->toDateString());
        $q    = trim((string) $request->query('q', ''));
        $kind = (string) $request->query('kind', '');

        $entries = JournalEntry::query()->withSum('lines as total', 'debit')->whereBetween('date', [$from, $to])
            ->when($q !== '', fn ($b) => $b->where(fn ($w) => $w->where('number', 'like', "%{$q}%")->orWhere('memo', 'like', "%{$q}%")))
            ->when($kind === 'manual', fn ($b) => $b->whereNull('source_type'))
            ->when($kind !== '' && $kind !== 'manual' && JournalSources::classOf($kind), fn ($b) => $b->where('source_type', JournalSources::classOf($kind)))
            ->orderByDesc('date')->orderByDesc('id');

        if (ListExport::wanted($request)) {
            $t = ListExport::t($request);
            $rows = $entries->limit(ListExport::LIMIT)->get()->map(fn (JournalEntry $e) => [$e->number, $e->date->toDateString(), $e->memo, $t('au_kind_'.JournalSources::kind($e->source_type)), ListExport::n($e->total)]);

            return ListExport::send($request, 'journal', $t('au_tab_journal'), [$t('au_col_no'), $t('au_col_date'), $t('au_col_note'), $t('au_col_source'), $t('au_col_amount')], $rows->all(), ["{$from} → {$to}"], [22, 14, 50, 22, 16]);
        }
        $entries = $entries->paginate($request->boolean('print') ? ListExport::LIMIT : 30)->withQueryString();

        $reversed = JournalEntry::query()->whereIn('reverses_id', $entries->pluck('id'))->pluck('reverses_id')->flip();

        $entries->through(fn (JournalEntry $e) => [
            'id' => $e->id, 'number' => $e->number, 'date' => $e->date->toDateString(), 'memo' => $e->memo, 'total' => (float) $e->total,
            'kind' => JournalSources::kind($e->source_type), 'is_reversal' => $e->reverses_id !== null, 'reversed' => $reversed->has($e->id), 'opening' => (bool) $e->is_opening_balance,
        ]);

        return Inertia::render('Auditor/Journal', $this->base() + [
            'entries' => $entries, 'filters' => ['from' => $from, 'to' => $to, 'q' => $q, 'kind' => $kind], 'kinds' => array_merge(array_values(JournalSources::KINDS), ['manual']),
        ]);
    }

    public function entry(JournalEntry $entry): Response
    {
        $entry->load(['lines' => fn ($q) => $q->withoutGlobalScopes()->orderBy('id'), 'lines.account' => fn ($q) => $q->withoutGlobalScopes()]);
        $source = JournalSources::describe(collect([$entry]))[$entry->id];
        $user   = auth()->user();
        $by     = $entry->created_by ? User::withoutGlobalScopes()->find($entry->created_by) : null;
        $orig   = $entry->reverses_id ? JournalEntry::query()->find($entry->reverses_id, ['id', 'number']) : null;
        $undone = JournalEntry::query()->where('reverses_id', $entry->id)->first(['id', 'number', 'date']);

        return Inertia::render('Auditor/Entry', $this->base() + [
            'entry' => [
                'id' => $entry->id, 'number' => $entry->number, 'date' => $entry->date->toDateString(), 'memo' => $entry->memo, 'opening' => (bool) $entry->is_opening_balance,
                'created_at' => $entry->created_at?->format('Y-m-d H:i'), 'by' => $by?->name, 'branch' => $entry->branch_id ? Branch::query()->find($entry->branch_id)?->only(['name', 'name_ar']) : null,
                'reason' => $entry->reversal_reason,
                'lines' => $entry->lines->map(fn ($l) => ['code' => $l->account->code, 'name' => $l->account->name, 'name_ar' => $l->account->name_ar, 'debit' => (float) $l->debit, 'credit' => (float) $l->credit])->values(),
                'balanced' => $entry->isBalanced(), 'source' => $source, 'reverses' => $orig, 'reversed_by' => $undone ? ['id' => $undone->id, 'number' => $undone->number, 'date' => $undone->date->toDateString()] : null,
                'can_reverse' => $user->role === 'owner' && $entry->source_type === null && $entry->reverses_id === null && $undone === null,
            ],
        ]);
    }

    public function reverse(Request $request, JournalEntry $entry): RedirectResponse
    {
        abort_unless(auth()->user()->role === 'owner', 403, __('errors.forbidden'));
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);

        if ($entry->source_type !== null) {
            throw ValidationException::withMessages(['reason' => __('ui.au_reverse_has_source')]);
        }

        try {
            $new = JournalService::reverse($entry, $data['reason'], auth()->id(), null, 'reason');
        } catch (\LogicException) {
            throw ValidationException::withMessages(['reason' => __('ui.au_reverse_done')]);
        }

        Audit::record('journal.reversed', "Reversed {$entry->number}: {$data['reason']}", $entry, ['entry' => $entry->number, 'reversal' => $new->number, 'reason' => $data['reason']]);

        return redirect()->route('auditor.entry', $new)->with('success', __('ui.au_reversed'));
    }

    // ── general ledger and account statement ────────────────────────────

    public function ledger(Request $request)
    {
        $from = $this->date($request, 'from', today()->startOfYear()->toDateString());
        $to   = $this->date($request, 'to', today()->toDateString());
        $cid  = $this->companyId();

        $moves = DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->where('l.company_id', $cid)->where('e.date', '<=', $to)
            ->groupBy('l.account_id')->selectRaw('l.account_id as id, '
                .'coalesce(sum(case when e.date < ? then l.debit - l.credit else 0 end), 0) as opening, '
                .'coalesce(sum(case when e.date >= ? then l.debit else 0 end), 0) as debit, '
                .'coalesce(sum(case when e.date >= ? then l.credit else 0 end), 0) as credit', [$from, $from, $from])->get()->keyBy('id');

        $rows = Account::query()->orderBy('code')->get()->map(function (Account $a) use ($moves) {
            $m = $moves->get($a->id);

            return [
                'code' => $a->code, 'name' => $a->name, 'name_ar' => $a->name_ar, 'type' => $a->type, 'used' => $m !== null,
                'opening' => round((float) ($m->opening ?? 0), 2), 'debit' => round((float) ($m->debit ?? 0), 2), 'credit' => round((float) ($m->credit ?? 0), 2),
                'closing' => round((float) ($m->opening ?? 0) + (float) ($m->debit ?? 0) - (float) ($m->credit ?? 0), 2),
            ];
        })->filter(fn ($r) => $r['used'])->values();

        if (ListExport::wanted($request)) {
            $t = ListExport::t($request);

            return ListExport::send($request, 'ledger', $t('au_tab_ledger'), [$t('au_col_code'), $t('au_col_name'), $t('au_col_opening'), $t('au_col_debit'), $t('au_col_credit'), $t('au_col_closing')],
                $rows->map(fn ($r) => [$r['code'], ListExport::locale($request) === 'ar' && $r['name_ar'] ? $r['name_ar'] : $r['name'], ListExport::n($r['opening']), ListExport::n($r['debit']), ListExport::n($r['credit']), ListExport::n($r['closing'])])->all(),
                ["{$from} → {$to}"], [12, 40, 16, 16, 16, 16]);
        }

        return Inertia::render('Auditor/Ledger', $this->base() + ['rows' => $rows, 'filters' => ['from' => $from, 'to' => $to]]);
    }

    public function statement(Request $request, string $code)
    {
        $account = Account::query()->where('code', $code)->firstOrFail();
        $from    = $this->date($request, 'from', today()->startOfYear()->toDateString());
        $to      = $this->date($request, 'to', today()->toDateString());
        $cid     = $this->companyId();
        $branch  = $request->query('branch') ? Branch::query()->findOrFail((int) $request->query('branch'), ['id', 'name', 'name_ar']) : null;
        if ($branch) {
            Branches::assertAllows($branch->id);
        }

        $lines = fn () => DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->where('l.company_id', $cid)->where('l.account_id', $account->id)
            ->when($branch, fn ($q) => $q->where('e.branch_id', $branch->id));

        $opening = round((float) $lines()->where('e.date', '<', $from)->selectRaw('coalesce(sum(l.debit) - sum(l.credit), 0) as b')->value('b'), 2);
        $rows    = $lines()->whereBetween('e.date', [$from, $to])->orderBy('e.date')->orderBy('e.id')->orderBy('l.id')->limit(self::STATEMENT_LIMIT + 1)
            ->get(['e.id as entry_id', 'e.number', 'e.date', 'e.memo', 'e.source_type', 'e.source_id', 'l.debit', 'l.credit']);

        $truncated = $rows->count() > self::STATEMENT_LIMIT;
        $rows      = $rows->take(self::STATEMENT_LIMIT);

        $entries = $rows->map(fn ($r) => (new JournalEntry)->forceFill(['id' => $r->entry_id, 'source_type' => $r->source_type, 'source_id' => $r->source_id]))->unique('id');
        $sources = JournalSources::describe($entries);

        $run = LedgerMath::running($opening, $rows->map(fn ($r) => [
            'entry_id' => $r->entry_id, 'number' => $r->number, 'date' => $r->date, 'memo' => $r->memo, 'debit' => (float) $r->debit, 'credit' => (float) $r->credit, 'source' => $sources[$r->entry_id] ?? null,
        ])->all());

        if (ListExport::wanted($request)) {
            $t = ListExport::t($request);
            $ar = ListExport::locale($request) === 'ar';

            return ListExport::send($request, 'account-'.$code, $account->code.' · '.($ar && $account->name_ar ? $account->name_ar : $account->name), [$t('au_col_date'), $t('au_col_no'), $t('au_col_note'), $t('au_col_debit'), $t('au_col_credit'), $t('au_col_balance')],
                array_merge([['', '', $t('au_col_opening'), '', '', ListExport::n($opening)]], array_map(fn ($r) => [Carbon::parse($r['date'])->toDateString(), $r['number'], $r['memo'], ListExport::n($r['debit']), ListExport::n($r['credit']), ListExport::n($r['balance'])], $run['rows'])),
                array_merge(["{$from} → {$to}"], $branch ? [$t('st_branch').': '.($ar && $branch->name_ar ? $branch->name_ar : $branch->name)] : []), [14, 22, 50, 16, 16, 16]);
        }

        return Inertia::render('Auditor/Statement', $this->base() + [
            'account' => $account->only(['code', 'name', 'name_ar', 'type']), 'filters' => ['from' => $from, 'to' => $to, 'branch' => $branch?->id], 'branch' => $branch?->only(['name', 'name_ar']),
            'opening' => $opening, 'rows' => $run['rows'], 'closing' => $run['closing'], 'truncated' => $truncated, 'limit' => self::STATEMENT_LIMIT,
        ]);
    }

    // ── chart of accounts, trial balance, books check ───────────────────

    public function chart(Request $request)
    {
        $used = DB::table('journal_lines')->where('company_id', $this->companyId())->distinct()->pluck('account_id')->flip();

        $accounts = Account::query()->orderBy('code')->get()->map(fn (Account $a) => ['code' => $a->code, 'name' => $a->name, 'name_ar' => $a->name_ar, 'type' => $a->type, 'used' => $used->has($a->id)])->values();

        if (ListExport::wanted($request)) {
            $t = ListExport::t($request);
            $ar = ListExport::locale($request) === 'ar';

            return ListExport::send($request, 'chart-of-accounts', $t('au_tab_coa'), [$t('au_col_code'), $t('au_col_name'), $t('au_col_type')], $accounts->map(fn ($a) => [$a['code'], $ar && $a['name_ar'] ? $a['name_ar'] : $a['name'], $t('au_type_'.$a['type'])])->all(), [], [12, 44, 14]);
        }

        return Inertia::render('Auditor/Chart', $this->base() + ['accounts' => $accounts]);
    }

    public function trial(Request $request)
    {
        $as_of = $this->date($request, 'as_of', today()->toDateString());

        $balances = DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->where('l.company_id', $this->companyId())->where('e.date', '<=', $as_of)
            ->groupBy('l.account_id')->selectRaw('l.account_id as id, coalesce(sum(l.debit) - sum(l.credit), 0) as b')->pluck('b', 'id');

        $trial = LedgerMath::trial(Account::query()->orderBy('code')->get()->map(fn (Account $a) => [
            'code' => $a->code, 'name' => $a->name, 'name_ar' => $a->name_ar, 'type' => $a->type, 'balance' => (float) ($balances[$a->id] ?? 0),
        ])->all());

        if (ListExport::wanted($request)) {
            $t = ListExport::t($request);
            $ar = ListExport::locale($request) === 'ar';
            $rows = array_map(fn ($r) => [$r['code'].' · '.($ar && $r['name_ar'] ? $r['name_ar'] : $r['name']), ListExport::n($r['debit']), ListExport::n($r['credit'])], $trial['rows']);
            $rows[] = [[$t('ce_total'), 'b'], [(float) $trial['debit'], 'bn'], [(float) $trial['credit'], 'bn']];

            return ListExport::send($request, 'trial-balance', $t('au_tab_trial'), [$t('au_col_name'), $t('au_col_debit'), $t('au_col_credit')], $rows, [$as_of], [48, 18, 18]);
        }

        return Inertia::render('Auditor/Trial', $this->base() + ['as_of' => $as_of, 'trial' => $trial]);
    }

    public function checks(): Response
    {
        return Inertia::render('Auditor/Checks', $this->base() + ['report' => BooksCheck::run($this->companyId()), 'today' => today()->toDateString()]);
    }
}
