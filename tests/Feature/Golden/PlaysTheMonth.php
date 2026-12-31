<?php

namespace Tests\Feature\Golden;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\JournalService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use RuntimeException;

/**
 * Plays the golden month (tests/Fixtures/golden/month.json, worked out by make.py from the rules in docs/) through the real
 * addresses of the app, on the days of the story, and keeps what every screen showed. One method for each kind of event.
 */
trait PlaysTheMonth
{
    protected Company $company;

    /** @var array<string, User> */
    protected array $people = [];

    /** @var array<string, Branch> */
    protected array $places = [];

    /** @var array<string, array<string, Model>> what the story calls a thing → the row it became */
    protected array $made = [];

    protected array $event = [];

    /** @var array<string, true> file:line of every line of app/ that asked for an entry */
    protected array $callers = [];

    /** @var array<int, string> */
    protected array $differences = [];

    private int $lastEntry = 0;

    public static function story(): array
    {
        return json_decode(file_get_contents(base_path('tests/Fixtures/golden/month.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    protected function setTheStage(): void
    {
        Storage::fake('local');
        Carbon::setTestNow('2035-11-01 08:00:00');
        $this->company = $this->makeCompany(['currency' => 'EGP', 'subscription_ends_at' => '2036-12-31']);
        $maadi = Branch::withoutGlobalScopes()->where('company_id', $this->company->id)->firstOrFail();
        $maadi->update(['name' => 'Maadi']);
        $helio = Branch::factory()->create(['company_id' => $this->company->id, 'name' => 'Heliopolis', 'code' => 'HEL']);
        $this->places = ['maadi' => $maadi, 'heliopolis' => $helio];

        foreach ([
            'owner' => [UserRole::Owner, null], 'accountant' => [UserRole::Accountant, null], 'auditor' => [UserRole::Auditor, null], 'hr' => [UserRole::HrOfficer, null],
            'manager' => [UserRole::BranchManager, $maadi], 'cashier_a' => [UserRole::Receptionist, $maadi], 'cashier_b' => [UserRole::Receptionist, $helio], 'lab' => [UserRole::LabTech, $maadi],
            'layla' => [UserRole::Doctor, $maadi], 'sami' => [UserRole::Doctor, $helio],
        ] as $name => [$role, $branch]) {
            $this->people[$name] = $this->makeUser($role, $this->company, ['name' => ucfirst($name), 'branch_id' => $branch?->id]);
        }

        JournalEntry::created(function () {
            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $step) {
                if (($step['class'] ?? '') === JournalService::class && in_array($step['function'], ['post', 'reverse'], true) && isset($step['file']) && ! str_ends_with($step['file'], 'JournalService.php')) {
                    $this->callers[str_replace(base_path().'/', '', $step['file']).':'.$step['line'].':'.$step['function']] = true;
                }
            }
        });
    }

    /** Plays the whole story and compares the books after every event. */
    protected function play(array $story): void
    {
        foreach ($story['events'] as $i => $event) {
            $this->event = $event;
            Carbon::setTestNow($event['at'].':00');
            $method = 'do'.str_replace(' ', '', ucwords(str_replace('_', ' ', $event['do'])));
            try {
                $this->{$method}($event);
            } catch (\Throwable $e) {
                throw new RuntimeException("The story stops at event {$this->label()}: ".$e->getMessage(), 0, $e);
            }
            $this->compareEntries($story['expect'][$i]);
        }
    }

    protected function label(): string
    {
        $e = $this->event;

        return "#{$e['n']} {$e['at']} {$e['who']} {$e['do']} ".($e['key'] ?? $e['package'] ?? $e['doctor'] ?? $e['month'] ?? '').(isset($e['payment']) ? '/'.$e['payment'] : '');
    }

    private function compareEntries(array $expected): void
    {
        $sum = [];
        $add = function (string $where, string $side, float $v) use (&$sum) {
            $sum[$where] = round(($sum[$where] ?? 0) + ($side === 'in the books' ? $v : -$v), 2);
        };
        $names = collect($this->places)->mapWithKeys(fn ($b, $k) => [$b->id => $k]);
        $seen = [];
        $rows = DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('e.id', '>', $this->lastEntry)->orderBy('l.id')->get(['e.id', 'e.date', 'e.branch_id', 'a.code', 'l.debit', 'l.credit']);
        foreach ($rows as $r) {
            $where = substr($r->date, 0, 10).' '.($r->branch_id ? $names[$r->branch_id] : 'no branch')." {$r->code}";
            $add($where.' debit', 'in the books', (float) $r->debit);
            $add($where.' credit', 'in the books', (float) $r->credit);
            $this->lastEntry = max($this->lastEntry, $r->id);
        }
        foreach ($expected as $entry) {
            foreach ($entry['lines'] as [$code, $debit, $credit]) {
                $where = $entry['date'].' '.($entry['branch'] ?? 'no branch')." {$code}";
                $add($where.' debit', 'expected', $debit);
                $add($where.' credit', 'expected', $credit);
            }
        }
        foreach ($sum as $where => $gap) {
            if (abs($gap) > 0.001) {
                $this->differences[] = $this->label()." | {$where}: the books are ".($gap > 0 ? "{$gap} more" : (-$gap).' less').' than the rules say';
            }
        }
    }

    // ── asking the app ──────────────────────────────────────────────────

    /** Somebody sends a form. The screen must accept it. */
    protected function send(string $who, string $method, string $uri, array $data = [], bool $asJson = false): TestResponse
    {
        Cache::flush();
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->actingAs($this->people[$who]->fresh());
        $r = $asJson ? $this->json($method, $uri, $data) : $this->call($method, $uri, $data);
        if ($r->exception && ! $r->exception instanceof \Illuminate\Validation\ValidationException) {
            throw $r->exception;
        }
        $errors = $this->app['session.store']->get('errors')?->all() ?? [];
        if ($r->status() >= 400 || $errors || $this->app['session.store']->get('error')) {
            throw new RuntimeException("{$method} {$uri} answered {$r->status()}: ".implode(' | ', [...$errors, (string) $this->app['session.store']->get('error'), $asJson && $r->status() >= 400 ? $r->getContent() : '']));
        }

        return $r;
    }

    /** What a screen was given. */
    protected function screen(string $who, string $uri): array
    {
        Cache::flush();
        $this->app['auth']->forgetGuards();
        $r = $this->actingAs($this->people[$who]->fresh())->get($uri);
        if ($r->status() !== 200) {
            throw new RuntimeException("GET {$uri} for {$who} answered {$r->status()}");
        }

        return json_decode(json_encode($r->viewData('page')['props']), true);
    }

    /** The bytes of a file the screen gives. */
    protected function download(string $who, string $uri): string
    {
        Cache::flush();
        $this->app['auth']->forgetGuards();
        $r = $this->actingAs($this->people[$who]->fresh())->get($uri);
        $status = $r->baseResponse->getStatusCode();
        if ($status !== 200) {
            throw new RuntimeException("GET {$uri} for {$who} answered {$status}");
        }
        if ($r->baseResponse instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse) {
            return file_get_contents($r->baseResponse->getFile()->getPathname());
        }

        return $r->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse ? $r->streamedContent() : $r->getContent();
    }

    /** @template T of Model @param class-string<T> $class @return T the row that was made last */
    protected function newest(string $class, string $kind, string $key): Model
    {
        return $this->made[$kind][$key] = $class::withoutGlobalScopes()->where('company_id', $this->company->id)->latest('id')->firstOrFail();
    }

    protected function id(string $kind, string $key): int
    {
        return $this->made[$kind][$key]->id ?? throw new RuntimeException("The story uses {$kind} {$key} before making it");
    }

    private const WHY = 'Entered by mistake';

    // ── setting up ──────────────────────────────────────────────────────

    protected function doService(array $e): void
    {
        $this->send($e['who'], 'POST', '/services', ['name' => ucfirst($e['key']), 'category' => $e['category'], 'price' => $e['price'], 'duration_minutes' => 30, 'taxable' => $e['taxable']]);
        $service = $this->newest(\App\Models\Service::class, 'service', $e['key']);
        if ($e['category'] === 'lab') {
            $this->send($e['who'], 'PUT', "/lab/tests/{$service->id}", ['fields' => [['name' => 'Hemoglobin', 'unit' => 'g/dL', 'ref_low' => 12, 'ref_high' => 16]]]);
        }
    }

    protected function doInsurer(array $e): void
    {
        $this->send($e['who'], 'POST', '/insurers', ['name' => ucfirst($e['key']), 'type' => $e['type'], 'credit_terms_days' => $e['terms']]);
        $insurer = $this->newest(\App\Models\Insurer::class, 'insurer', $e['key']);
        $items = [];
        foreach ($e['prices'] as $service => $price) {
            $items[] = ['service_id' => $this->id('service', $service), 'price' => $price, 'covered' => true];
        }
        foreach ($e['not_covered'] as $service) {
            $items[] = ['service_id' => $this->id('service', $service), 'price' => null, 'covered' => false];
        }
        $this->send($e['who'], 'POST', "/insurers/{$insurer->id}/contracts", ['name' => 'Contract 2035', 'starts_on' => '2035-01-01', 'copay_percent' => $e['copay'], 'unlisted_covered' => true, 'items' => $items]);
    }

    protected function doSupplier(array $e): void
    {
        $this->send($e['who'], 'POST', '/suppliers', ['name' => ucfirst($e['key'])]);
        $this->newest(\App\Models\Supplier::class, 'supplier', $e['key']);
    }

    protected function doPackage(array $e): void
    {
        $this->send($e['who'], 'POST', '/package-templates', ['name' => ucfirst($e['key']), 'service_id' => $this->id('service', $e['service']), 'sessions' => $e['sessions'], 'price' => $e['price'], 'validity_days' => $e['days']]);
        $this->newest(\App\Models\Package::class, 'package', $e['key']);
    }

    protected function doSettings(array $e): void
    {
        $this->send($e['who'], 'PATCH', '/settings/accounting', ['vat_rate' => 14, 'wht_sales' => 1, 'wht_purchases' => 1, 'extra_currencies' => $e['currencies']]);
    }

    protected function doDoctorTerms(array $e): void
    {
        $fees = [];
        foreach ($e['fees'] as $service => $fee) {
            $fees[] = ['service_id' => $this->id('service', $service), 'fee' => $fee];
        }
        $this->send($e['who'], 'PUT', '/doctors/'.$this->people[$e['doctor']]->id.'/contract', ['starts_on' => '2035-01-01', 'percent' => $e['percent'], 'categories' => $e['kinds'], 'fees' => $fees]);
    }

    protected function doPatient(array $e): void
    {
        $type = match ($e['insurer']) { null => 'cash', 'nile' => 'corporate', default => 'insurance' };
        $this->send($e['who'], 'POST', '/patients', ['name' => ucfirst($e['key']).' Golden', 'gender' => 'F', 'phone' => '0100'.str_pad((string) $e['n'], 7, '0', STR_PAD_LEFT), 'payer_type' => $type, 'insurer_id' => $e['insurer'] ? $this->id('insurer', $e['insurer']) : null]);
        $this->newest(\App\Models\Patient::class, 'patient', $e['key']);
    }

    protected function doOpening(array $e): void
    {
        $rows = fn (string $list, string $kind, string $field) => collect($e[$list])->map(fn ($v, $k) => [$field => $this->id($kind, $k), 'amount' => $v])->values()->all();
        $this->send($e['who'], 'POST', '/opening-balances', [
            'as_of' => '2035-11-01', 'bank' => $e['bank'], 'stock' => $e['stock'],
            'cash' => collect($e['cash'])->map(fn ($v, $k) => ['branch_id' => $this->places[$k]->id, 'amount' => $v])->values()->all(),
            'equipment' => array_map(fn ($r) => ['name' => $r[0], 'group' => $r[1], 'cost' => $r[2], 'accumulated' => $r[3]], $e['equipment']),
            'owing' => $rows('owing', 'patient', 'patient_id'), 'advances' => $rows('advances', 'patient', 'patient_id'),
            'insurers' => $rows('insurers', 'insurer', 'insurer_id'), 'suppliers' => $rows('suppliers', 'supplier', 'supplier_id'),
        ]);
        $this->newest(\App\Models\OpeningBalance::class, 'opening', $e['key']);
        if ($e['key'] === 'opening') {
            $opening = \App\Models\Invoice::withoutGlobalScopes()->where('company_id', $this->company->id)->where('status', 'issued')->get();
            $this->made['invoice']['ob_omar'] = $opening->firstOrFail('patient_id', $this->id('patient', 'omar'));
            $this->made['invoice']['ob_mednet'] = $opening->firstOrFail('insurer_id', $this->id('insurer', 'mednet'));
            $this->newest(\App\Models\SupplierBill::class, 'bill', 'ob_pharma');
        }
    }

    protected function doClearOpening(array $e): void
    {
        $this->send($e['who'], 'POST', '/opening-balances/'.$this->id('opening', $e['key']).'/clear', ['reason' => self::WHY]);
    }

    // ── the counter ─────────────────────────────────────────────────────

    protected function doOpenShift(array $e): void
    {
        $this->send($e['who'], 'POST', '/cashier/shifts', ['opening_float' => $e['float']]);
        $this->newest(\App\Models\CashierShift::class, 'shift', $e['key']);
    }

    protected function doCloseShift(array $e): void
    {
        $this->send($e['who'], 'POST', '/cashier/shifts/'.$this->id('shift', $e['key']).'/close', ['counted_cash' => $e['counted']]);
    }

    protected function doDraft(array $e): void
    {
        $this->send($e['who'], 'POST', '/invoices', ['patient_id' => $this->id('patient', $e['patient']), 'doctor_id' => $e['doctor'] ? $this->people[$e['doctor']]->id : null]);
        $this->newest(\App\Models\Invoice::class, 'invoice', $e['key']);
        $this->fill($e, $e['key'], $e['lines'], $e['discount']);
    }

    private function fill(array $e, string $key, array $lines, float $discount): void
    {
        $this->send($e['who'], 'PUT', '/invoices/'.$this->id('invoice', $key), array_filter([
            'lines' => array_map(fn ($l) => isset($l['package']) ? ['package_id' => $this->id('package', $l['package']), 'quantity' => 1] : ['service_id' => $this->id('service', $l[0]), 'quantity' => $l[1]], $lines),
            'discount_type' => 'percent', 'discount_value' => $discount, 'discount_reason' => $discount ? 'Agreed at the counter' : null, 'currency' => $e['currency'] ?? null, 'exchange_rate' => $e['rate'] ?? null,
        ], fn ($v) => $v !== null), true);
    }

    protected function doEdit(array $e): void
    {
        $this->fill($e, $e['key'], $e['lines'], 0);
    }

    protected function doSetDiscount(array $e): void
    {
        $this->fill($e, $e['key'], [['package' => $e['package']]], $e['discount']);
    }

    protected function doApproveDiscount(array $e): void
    {
        $this->send($e['who'], 'POST', '/invoices/'.$this->id('invoice', $e['key']).'/approve-discount');
    }

    protected function doIssue(array $e): void
    {
        $id = $this->id('invoice', $e['key']);
        $this->send($e['who'], 'POST', "/invoices/{$id}/issue");
        $pack = \App\Models\PatientPackage::withoutGlobalScopes()->where('invoice_id', $id)->first();
        if ($pack) {
            $this->made['pack']['P'.substr($e['key'], 1)] = $pack;
        }
    }

    protected function doBackToDraft(array $e): void
    {
        $this->send($e['who'], 'POST', '/invoices/'.$this->id('invoice', $e['key']).'/draft');
    }

    protected function doCancelInvoice(array $e): void
    {
        $this->send($e['who'], 'POST', '/invoices/'.$this->id('invoice', $e['key']).'/cancel', ['reason' => self::WHY]);
    }

    protected function doFindDraft(array $e): void
    {
        $this->newest(\App\Models\Invoice::class, 'invoice', $e['key']);
    }

    protected function doCollect(array $e): void
    {
        $this->send($e['who'], 'POST', '/invoices/'.$this->id('invoice', $e['invoice']).'/payments', array_filter([
            'method' => $e['method'], 'amount' => $e['amount'] ?: null, 'credit_amount' => $e['credit'] ?: null, 'currency' => $e['currency'], 'exchange_rate' => $e['rate'],
        ], fn ($v) => $v !== null));
        if ($e['amount']) {
            $this->newest(\App\Models\Payment::class, 'receipt', $e['key']);
        }
    }

    protected function doAdvance(array $e): void
    {
        $this->send($e['who'], 'POST', '/patients/'.$this->id('patient', $e['patient']).'/advances', ['method' => $e['method'], 'amount' => $e['amount']]);
        $this->newest(\App\Models\Payment::class, 'receipt', $e['key']);
    }

    protected function doRefundCredit(array $e): void
    {
        $this->send($e['who'], 'POST', '/patients/'.$this->id('patient', $e['patient']).'/credit-refunds', ['method' => $e['method'], 'amount' => $e['amount']]);
        $this->newest(\App\Models\Payment::class, 'receipt', $e['key']);
    }

    protected function doVoidReceipt(array $e): void
    {
        $this->send($e['who'], 'POST', '/payments/'.$this->id('receipt', $e['key']).'/void', ['reason' => self::WHY]);
    }

    protected function doCreditNote(array $e): void
    {
        $invoice = $this->id('invoice', $e['invoice']);
        $ids = DB::table('invoice_lines')->where('invoice_id', $invoice)->orderBy('id')->pluck('id');
        $this->send($e['who'], 'POST', "/invoices/{$invoice}/credit-notes", ['lines' => array_map(fn ($l) => ['invoice_line_id' => $ids[$l[0]], 'quantity' => $l[1]], $e['lines']), 'reason' => 'Service not given', 'settlement' => $e['settlement']]);
        $this->newest(\App\Models\CreditNote::class, 'note', $e['key']);
    }

    // ── packages ────────────────────────────────────────────────────────

    protected function doSellPackage(array $e): void
    {
        $this->send($e['who'], 'POST', '/packages/sell', ['patient_id' => $this->id('patient', $e['patient']), 'package_id' => $this->id('package', $e['package']), 'quantity' => 1]);
        $this->newest(\App\Models\Invoice::class, 'invoice', $e['key']);
    }

    protected function doSession(array $e): void
    {
        $this->send($e['who'], 'POST', '/packages/'.$this->id('pack', $e['package']).'/sessions', ['performed_on' => substr($e['at'], 0, 10)]);
        $this->newest(\App\Models\PackageSession::class, 'session', $e['package']);
    }

    protected function doVoidSession(array $e): void
    {
        $this->send($e['who'], 'POST', '/package-sessions/'.$this->id('session', $e['package']).'/void', ['reason' => self::WHY]);
    }

    protected function doCancelPackage(array $e): void
    {
        $this->send($e['who'], 'POST', '/packages/'.$this->id('pack', $e['package']).'/cancel', ['reason' => 'The patient moved away']);
    }

    protected function doExpirePackage(array $e): void
    {
        $this->send($e['who'], 'POST', '/packages/'.$this->id('pack', $e['package']).'/expire');
    }

    // ── laboratory ──────────────────────────────────────────────────────

    protected function doLabRequest(array $e): void
    {
        $this->send($e['who'], 'POST', $e['kind'] === 'lab' ? '/lab' : '/radiology', ['patient_id' => $this->id('patient', $e['patient']), 'service_id' => $this->id('service', $e['service'])]);
        $this->newest(\App\Models\Investigation::class, 'investigation', $e['key']);
    }

    protected function doLabStart(array $e): void
    {
        $this->send($e['who'], 'POST', '/investigations/'.$this->id('investigation', $e['key']).'/start');
    }

    protected function doLabRelease(array $e): void
    {
        $outside = isset($e['supplier']);
        $id = $this->id('investigation', $e['key']);
        $this->screen($e['who'], "/investigations/{$id}");
        $values = DB::table('investigation_results')->where('investigation_id', $id)->pluck('id')->mapWithKeys(fn ($row) => [$row => '13.5'])->all();
        $this->send($e['who'], 'POST', "/investigations/{$id}/release", ['values' => $values, 'findings' => 'Nothing abnormal'] + ($outside ? ['external' => true, 'supplier_id' => $this->id('supplier', $e['supplier']), 'external_cost' => $e['cost'], 'external_ref' => 'AS-77'] : []));
        if ($outside) {
            $this->newest(\App\Models\SupplierBill::class, 'bill', 'outside');
        }
    }

    // ── insurers ────────────────────────────────────────────────────────

    protected function doClaim(array $e): void
    {
        $this->send($e['who'], 'POST', '/claims', ['insurer_id' => $this->id('insurer', $e['insurer']), 'invoice_ids' => array_map(fn ($k) => $this->id('invoice', $k), $e['invoices'])]);
        $claim = $this->newest(\App\Models\Claim::class, 'claim', $e['key']);
        $this->send($e['who'], 'POST', "/claims/{$claim->id}/submit", ['reference' => 'REF-'.$e['key']]);
    }

    private function claimRow(string $claim, string $invoice): int
    {
        return (int) DB::table('claim_invoices')->where('claim_id', $this->id('claim', $claim))->where('invoice_id', $this->id('invoice', $invoice))->value('id');
    }

    protected function doAnswer(array $e): void
    {
        $answers = [];
        foreach ($e['approved'] as $invoice => $amount) {
            $answers[] = ['claim_invoice_id' => $this->claimRow($e['key'], $invoice), 'approved' => $amount, 'reason' => 'As their statement says'];
        }
        $this->send($e['who'], 'POST', '/claims/'.$this->id('claim', $e['key']).'/respond', ['answers' => $answers]);
    }

    protected function doClaimPay(array $e): void
    {
        $this->send($e['who'], 'POST', '/claims/'.$this->id('claim', $e['key']).'/pay', array_filter(['method' => 'transfer', 'gross' => $e['gross'], 'withheld' => $e['withheld']], fn ($v) => $v !== null));
        $this->newest(\App\Models\ClaimPayment::class, 'claim_payment', $e['payment']);
    }

    protected function doClaimVoid(array $e): void
    {
        $this->send($e['who'], 'POST', '/claim-payments/'.$this->id('claim_payment', $e['payment']).'/void', ['reason' => self::WHY]);
    }

    protected function doWriteOff(array $e): void
    {
        $this->send($e['who'], 'POST', '/claims/'.$this->id('claim', $e['key']).'/writeoff', ['claim_invoice_id' => $this->claimRow($e['key'], $e['invoice']), 'amount' => $e['amount'], 'reason' => 'They will not pay it']);
    }

    protected function doTakeOut(array $e): void
    {
        $this->send($e['who'], 'POST', '/claims/'.$this->id('claim', $e['key']).'/release', ['claim_invoice_id' => $this->claimRow($e['key'], $e['invoice'])]);
    }

    // ── money out ───────────────────────────────────────────────────────

    private function category(string $name): int
    {
        if (! DB::table('expense_categories')->where('company_id', $this->company->id)->exists()) {
            $this->screen('accountant', '/expenses');
        }

        return (int) (DB::table('expense_categories')->where('company_id', $this->company->id)->where('name', $name)->value('id') ?: throw new RuntimeException("No expense category {$name}"));
    }

    protected function doExpense(array $e): void
    {
        $this->send($e['who'], 'POST', '/expenses', ['expense_date' => substr($e['at'], 0, 10), 'category_id' => $this->category($e['category']), 'description' => $e['category'], 'net' => $e['net'], 'vat' => $e['vat'], 'paid_from' => $e['paid_from'], 'drawer' => isset($e['shift']) ? (string) $this->id('shift', $e['shift']) : 'safe', 'branch_id' => $e['branch'] ? $this->places[$e['branch']]->id : null] + (isset($e['cash_branch']) ? ['cash_branch_id' => $this->places[$e['cash_branch']]->id] : []));
        $this->newest(\App\Models\Expense::class, 'expense', $e['key']);
    }

    protected function doVoidExpense(array $e): void
    {
        $this->send($e['who'], 'POST', '/expenses/'.$this->id('expense', $e['key']).'/void', ['reason' => self::WHY] + (isset($e['money']) ? ['money' => $e['money']] : []));
    }

    protected function doBill(array $e): void
    {
        $this->category('Rent');
        $this->send($e['who'], 'POST', '/bills', ['supplier_id' => $this->id('supplier', $e['supplier']), 'bill_date' => substr($e['at'], 0, 10), 'due_date' => $e['due'], 'branch_id' => $this->places[$e['branch']]->id,
            'lines' => array_map(fn ($l) => ['category_id' => $this->category($l[0]), 'description' => $l[0], 'amount' => $l[1]], $e['lines']), 'vat' => $e['vat'], 'wht' => $e['wht'], 'wht_rate' => 1]);
        $this->newest(\App\Models\SupplierBill::class, 'bill', $e['key']);
    }

    protected function doPayBill(array $e): void
    {
        $this->send($e['who'], 'POST', '/bills/'.$this->id('bill', $e['key']).'/pay', ['amount' => $e['amount'], 'paid_from' => $e['paid_from'], 'paid_on' => substr($e['at'], 0, 10)]);
        $this->newest(\App\Models\SupplierPayment::class, 'bill_payment', $e['payment']);
    }

    protected function doVoidBillPayment(array $e): void
    {
        $this->send($e['who'], 'POST', '/bill-payments/'.$this->id('bill_payment', $e['payment']).'/void', ['reason' => self::WHY]);
    }

    protected function doCancelBill(array $e): void
    {
        $this->send($e['who'], 'POST', '/bills/'.$this->id('bill', $e['key']).'/cancel', ['reason' => self::WHY]);
    }

    protected function doPayTax(array $e): void
    {
        $this->send($e['who'], 'POST', '/tax/payments', ['kind' => $e['kind'], 'amount' => $e['amount'], 'paid_from' => $e['paid_from'], 'paid_on' => substr($e['at'], 0, 10), 'cash_branch_id' => $this->places[$e['cash_branch']]->id]);
        $this->newest(\App\Models\TaxPayment::class, 'tax_payment', $e['key']);
    }

    protected function doVoidTax(array $e): void
    {
        $this->send($e['who'], 'POST', '/tax/payments/'.$this->id('tax_payment', $e['key']).'/void', ['reason' => self::WHY]);
    }

    protected function doMoveMoney(array $e): void
    {
        $this->send($e['who'], 'POST', '/money', ['kind' => $e['kind'], 'amount' => $e['amount'], 'moved_on' => substr($e['at'], 0, 10), 'place' => $e['place'], 'drawer' => $e['place'] === 'cash' ? 'safe' : null, 'branch_id' => $this->places[$e['branch']]->id]);
        $this->newest(\App\Models\MoneyMovement::class, 'movement', $e['key']);
    }

    protected function doVoidMovement(array $e): void
    {
        $this->send($e['who'], 'POST', '/money/'.$this->id('movement', $e['key']).'/void', ['reason' => self::WHY]);
    }

    // ── equipment ───────────────────────────────────────────────────────

    protected function doAsset(array $e): void
    {
        $this->send($e['who'], 'POST', '/assets', array_filter([
            'name' => ucfirst($e['key']), 'category' => $e['category'], 'branch_id' => $e['branch'] === null ? null : $this->places[$e['branch']]->id, 'purchase_date' => $e['source'] === 'opening' ? '2034-06-01' : substr($e['at'], 0, 10), 'cost' => $e['cost'], 'salvage_value' => $e['salvage'],
            'source' => $e['source'], 'opening_accumulated' => $e['source'] === 'opening' ? $e['accumulated'] : null, 'life_years' => $e['years'], 'start_month' => $e['start'], 'paid_from' => $e['paid_from'], 'funding' => $e['source'] === 'opening' ? null : $e['funding'],
            'down_payment' => $e['down'] ?: null, 'supplier_id' => $e['supplier'] ? $this->id('supplier', $e['supplier']) : null, 'plan' => $e['plan'] ? array_map(fn ($p) => ['mode' => $p[0], 'value' => $p[1], 'due_date' => $p[2]], $e['plan']) : null,
            'lender' => $e['lender'], 'loan_rows' => $e['rows'] ? array_map(fn ($p) => ['due_date' => $p[0], 'principal' => $p[1], 'interest' => $p[2]], $e['rows']) : null,
        ], fn ($v) => $v !== null));
        $this->newest(\App\Models\FixedAsset::class, 'asset', $e['key']);
        if ($e['funding'] === 'credit') {
            $this->newest(\App\Models\SupplierBill::class, 'bill', $e['key']);
        }
        if ($e['funding'] === 'loan') {
            $this->newest(\App\Models\Loan::class, 'loan', $e['key']);
        }
    }

    protected function doRemoveAsset(array $e): void
    {
        $this->send($e['who'], 'POST', '/assets/'.$this->id('asset', $e['key']).'/cancel', ['reason' => self::WHY]);
    }

    private function loanRow(array $e): int
    {
        return (int) DB::table('loan_installments')->where('loan_id', $this->id('loan', $e['key']))->orderBy('sequence')->skip($e['row'])->value('id');
    }

    protected function doRepayLoan(array $e): void
    {
        $this->send($e['who'], 'POST', '/loan-installments/'.$this->loanRow($e).'/pay', ['paid_from' => $e['paid_from'], 'paid_on' => substr($e['at'], 0, 10)]);
    }

    protected function doVoidRepayment(array $e): void
    {
        $this->send($e['who'], 'POST', '/loan-installments/'.$this->loanRow($e).'/void', ['reason' => self::WHY]);
    }

    protected function doDispose(array $e): void
    {
        $this->send($e['who'], 'POST', '/assets/'.$this->id('asset', $e['key']).'/dispose', array_filter(['method' => $e['method'], 'date' => substr($e['at'], 0, 10), 'proceeds' => $e['proceeds'] ?: null, 'proceeds_to' => $e['to']], fn ($v) => $v !== null));
    }

    protected function doDepreciate(array $e): void
    {
        $this->send($e['who'], 'POST', '/assets/depreciation', ['month' => $e['month']]);
        $this->newest(\App\Models\DepreciationRun::class, 'run', 'depreciation');
    }

    protected function doCancelDepreciation(array $e): void
    {
        $this->send($e['who'], 'POST', '/assets/depreciation/'.$this->id('run', 'depreciation').'/cancel', ['reason' => self::WHY]);
    }

    // ── doctors ─────────────────────────────────────────────────────────

    protected function doRunCommissions(array $e): void
    {
        $this->send($e['who'], 'POST', '/doctors/run', $e['doctor'] ? ['doctor_id' => $this->people[$e['doctor']]->id] : []);
    }

    protected function doCancelCommission(array $e): void
    {
        $id = \App\Models\CommissionStatement::withoutGlobalScopes()->where('user_id', $this->people[$e['doctor']]->id)->latest('id')->value('id');
        $this->send($e['who'], 'POST', "/commissions/{$id}/cancel", ['reason' => self::WHY]);
    }

    protected function doPayDoctor(array $e): void
    {
        $this->send($e['who'], 'POST', '/doctors/'.$this->people[$e['doctor']]->id.'/pay', ['amount' => $e['amount'], 'paid_from' => $e['paid_from'], 'paid_on' => substr($e['at'], 0, 10)]);
        $this->newest(\App\Models\DoctorPayment::class, 'doctor_payment', $e['key']);
    }

    protected function doReceiveDoctor(array $e): void
    {
        $this->send($e['who'], 'POST', '/doctors/'.$this->people[$e['doctor']]->id.'/receive', ['amount' => $e['amount'], 'received_in' => $e['received_in'], 'received_on' => substr($e['at'], 0, 10), 'cash_branch_id' => $this->places[$e['cash_branch']]->id]);
        $this->newest(\App\Models\DoctorPayment::class, 'doctor_payment', $e['key']);
    }

    protected function doVoidDoctor(array $e): void
    {
        $this->send($e['who'], 'POST', '/doctor-payments/'.$this->id('doctor_payment', $e['key']).'/void', ['reason' => self::WHY]);
    }

    // ── staff ───────────────────────────────────────────────────────────

    protected function doEmployee(array $e): void
    {
        $this->send($e['who'], 'POST', '/employees', ['name' => ucfirst($e['key']), 'job_title' => 'Nurse', 'department' => 'medical', 'branch_id' => $this->places[$e['branch']]->id, 'join_date' => $e['joined'], 'basic_salary' => $e['basic'],
            'insured' => (bool) $e['insured'], 'insurance_salary' => $e['insured'], 'monthly_income_tax' => $e['tax'], 'allowances' => $e['allowance'] ? [['name' => 'Transport', 'amount' => $e['allowance']]] : [], 'deductions' => $e['deduction'] ? [['name' => 'Advance', 'amount' => $e['deduction']]] : []]);
        $this->newest(\App\Models\Employee::class, 'employee', $e['key']);
    }

    protected function doPayRules(array $e): void
    {
        $this->send($e['who'], 'PUT', '/payroll/rules', ['employee_percent' => $e['employee_percent'], 'employer_percent' => $e['employer_percent'], 'divisor' => $e['divisor'], 'hours_per_day' => $e['hours_per_day'], 'overtime_multiplier' => $e['overtime_multiplier'], 'deduct_late' => false]);
    }

    protected function doAttendance(array $e): void
    {
        $this->send($e['who'], 'PUT', '/attendance/mark', ['employee_id' => $this->id('employee', $e['key']), 'date' => $e['day'], 'status' => $e['absent'] ? 'absent' : 'present', 'overtime_hours' => $e['overtime']]);
    }

    protected function doPayrollPrepare(array $e): void
    {
        $this->send($e['who'], 'POST', '/payroll', ['month' => $e['month']]);
        $this->newest(\App\Models\PayrollRun::class, 'run', 'payroll');
    }

    private function payLine(string $employee): int
    {
        return (int) DB::table('payroll_lines')->where('run_id', $this->id('run', 'payroll'))->where('employee_id', $this->id('employee', $employee))->value('id');
    }

    protected function doPayrollBonus(array $e): void
    {
        $this->send($e['who'], 'PUT', '/payroll/'.$this->id('run', 'payroll').'/lines/'.$this->payLine($e['key']), ['bonus' => $e['bonus'], 'other_deduction' => 0, 'income_tax' => 300, 'excluded' => false]);
    }

    protected function doPayrollPost(array $e): void
    {
        $this->send($e['who'], 'POST', '/payroll/'.$this->id('run', 'payroll').'/post');
    }

    protected function doPayrollCancel(array $e): void
    {
        $this->send($e['who'], 'POST', '/payroll/'.$this->id('run', 'payroll').'/cancel', ['reason' => self::WHY]);
    }

    protected function doPayrollPay(array $e): void
    {
        $this->send($e['who'], 'POST', '/payroll/'.$this->id('run', 'payroll').'/pay', ['paid_from' => $e['paid_from'], 'paid_on' => substr($e['at'], 0, 10), 'line_ids' => array_map(fn ($k) => $this->payLine($k), $e['employees'])]);
        $this->made['salaries'][$e['key']] = \App\Models\PayrollPayment::withoutGlobalScopes()->where('company_id', $this->company->id)->where('status', '!=', 'voided')->get();
    }

    protected function doPayrollVoid(array $e): void
    {
        foreach ($this->made['salaries'][$e['key']] as $payment) {
            $this->send($e['who'], 'POST', "/payroll-payments/{$payment->id}/void", ['reason' => self::WHY]);
        }
    }

    // ── the books ───────────────────────────────────────────────────────

    /** No screen makes an entry without a document, so this one is written straight into the books. */
    protected function doManualEntry(array $e): void
    {
        $this->actingAs($this->people[$e['who']]);
        $this->made['entry'][$e['key']] = JournalService::post($this->company->id, today(), 'An entry with no document', array_map(fn ($l) => ['account' => $l[0], 'debit' => $l[1], 'credit' => $l[2]], $e['lines']), null, null, $this->people[$e['who']]->id);
    }

    protected function doReverseEntry(array $e): void
    {
        $this->send($e['who'], 'POST', '/auditor/journal/'.$this->id('entry', $e['key']).'/reverse', ['reason' => self::WHY]);
    }

    protected function doAdjust(array $e): void
    {
        $this->send($e['who'], 'POST', '/auditor/closing', ['entry_date' => substr($e['at'], 0, 10), 'memo' => $e['memo'], 'lines' => array_map(fn ($l) => ['account_code' => $l[0], 'debit' => $l[1], 'credit' => $l[2]], $e['lines']), 'files' => [UploadedFile::fake()->create('paper.pdf', 20, 'application/pdf')]]);
        $this->newest(\App\Models\AdjustmentEntry::class, 'adjustment', $e['key']);
    }

    protected function doApproveAdjustment(array $e): void
    {
        $this->send($e['who'], 'POST', '/auditor/closing/adjustments/'.$this->id('adjustment', $e['key']).'/approve');
    }

    protected function doRejectAdjustment(array $e): void
    {
        $this->send($e['who'], 'POST', '/auditor/closing/adjustments/'.$this->id('adjustment', $e['key']).'/reject', ['note' => 'No paper supports it']);
    }

    protected function doCloseMonth(array $e): void
    {
        $this->send($e['who'], 'POST', '/month-end/close', ['month' => $e['month'], 'acknowledge' => $e['open_items']]);
    }

    protected function doFileVat(array $e): void
    {
        $this->send($e['who'], 'POST', '/tax/file', ['month' => $e['month']]);
    }

    protected function doReopenVat(array $e): void
    {
        $this->send($e['who'], 'POST', '/tax/reopen', ['month' => $e['month'], 'reason' => 'One bill was missing']);
    }

    protected function doCloseYear(array $e): void
    {
        $this->send($e['who'], 'POST', '/month-end/year/close', ['year' => $e['year']]);
    }

    protected function doReopenYear(array $e): void
    {
        $this->send($e['who'], 'POST', '/month-end/year/reopen', ['year' => $e['year'], 'reason' => 'One entry was missing']);
    }

    // ── keeping what the screens show ───────────────────────────────────

    protected function doShot(array $e): void
    {
        $this->look($e['name']);
    }

    /** The test class says which screens it wants to keep at this moment. */
    abstract protected function look(string $moment): void;
}
