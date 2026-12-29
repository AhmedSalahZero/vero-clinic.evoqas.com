<?php

namespace Tests\Feature\Golden;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\FixedAsset;
use App\Models\Invoice;
use App\Models\OpeningBalance;
use App\Models\Package;
use App\Models\PatientPackage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\BillsPatients;
use Tests\Concerns\CreatesClinics;
use Tests\TestCase;

/** What the golden month showed, on the smallest story that shows it, each beside a case that is right. */
class GoldenEdgesTest extends TestCase
{
    use BillsPatients, CreatesClinics, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBilling();
    }

    protected function tearDown(): void
    {
        $this->stopBilling();
        parent::tearDown();
    }

    private function send(string $method, string $uri, array $data = []): void
    {
        Cache::flush();
        $this->call($method, $uri, $data)->assertSessionHasNoErrors()->assertStatus(302);
    }

    private function props(string $uri): array
    {
        Cache::flush();

        return json_decode(json_encode($this->get($uri)->assertOk()->viewData('page')['props']), true);
    }

    private function opening(float $cash): OpeningBalance
    {
        $this->send('POST', '/opening-balances', ['as_of' => '2026-11-01', 'cash' => [['branch_id' => Branch::query()->value('id'), 'amount' => $cash]], 'bank' => 100]);

        return OpeningBalance::query()->latest('id')->firstOrFail();
    }

    private function check(string $key): array
    {
        return collect($this->props('/auditor/checks')['report']['checks'])->firstWhere('key', $key);
    }

    // ── cash flow after an opening balance typed twice ──────────────────

    public function test_control_cash_flow_of_the_year_with_one_opening_balance(): void
    {
        $this->signIn(UserRole::Owner);
        $this->opening(500);
        $cash = $this->props('/statements?from=2026-01-01&to=2026-11-02')['pack']['cash'];
        $this->assertEquals([600, 0, 600], [$cash['opening_cash'], $cash['net_change'], $cash['closing_cash']]);
    }

    /** docs/FINANCIAL_STATEMENTS.md: opening balances are the starting position, not a movement of cash. 900 was a typing mistake for 500. */
    public function test_an_opening_balance_typed_again_is_not_a_movement_of_cash(): void
    {
        $this->signIn(UserRole::Owner);
        $wrong = $this->opening(900);
        $this->send('POST', "/opening-balances/{$wrong->id}/clear", ['reason' => 'Typed wrong']);
        $this->opening(500);
        $cash = $this->props('/statements?from=2026-01-01&to=2026-11-02')['pack']['cash'];
        $this->assertEquals([600, 0, 600], [$cash['opening_cash'], $cash['net_change'], $cash['closing_cash']], 'opening cash, movement, closing cash');
    }

    // ── a cancelled package with VAT ────────────────────────────────────

    public function test_the_vat_check_stays_green_when_a_package_with_vat_is_cancelled(): void
    {
        $this->signIn(UserRole::Owner);
        $laser = $this->service(1000, 'derm', true);
        $this->send('POST', '/package-templates', ['name' => 'Laser x3', 'service_id' => $laser->id, 'sessions' => 3, 'price' => 900]);
        $this->send('POST', '/packages/sell', ['patient_id' => $this->patient()->id, 'package_id' => Package::query()->value('id'), 'quantity' => 1]);
        $invoice = Invoice::query()->latest('id')->firstOrFail();
        $this->send('POST', "/invoices/{$invoice->id}/issue");
        $this->openShift(0);
        $this->pay($invoice, ['method' => 'cash', 'amount' => 1026]);
        $this->assertTrue($this->check('vat_output')['ok'], 'control: sold and paid');

        $this->send('POST', '/packages/'.PatientPackage::query()->value('id').'/cancel', ['reason' => 'He moved away']);
        $check = $this->check('vat_output');
        $this->assertEquals(0, $check['ledger'], 'the 126 of VAT went back to him');
        $this->assertTrue($check['ok'], "the books say {$check['ledger']}, the documents {$check['other']}");
    }

    // ── the VAT return of a month that is over ──────────────────────────

    private function octoberSale(): Invoice
    {
        Carbon::setTestNow('2026-10-20 10:00:00');
        $this->signIn(UserRole::Owner);
        $invoice = $this->issuedInvoice([[$this->service(1000, 'derm', true), 1]]);
        Carbon::setTestNow('2026-11-02 10:00:00');
        $this->send('POST', '/tax/file', ['month' => '2026-10']);
        $vat = $this->props('/tax?tab=vat&month=2026-10')['vat'];
        $this->assertEquals([1000, 140], [$vat['taxable_sales'], $vat['output']], 'as it was filed');

        return $invoice;
    }

    public function test_control_a_credit_note_in_november_leaves_the_filed_return_of_october_as_it_was(): void
    {
        $invoice = $this->octoberSale();
        $this->send('POST', "/invoices/{$invoice->id}/credit-notes", ['lines' => [['invoice_line_id' => $invoice->lines()->value('id'), 'quantity' => 1]], 'reason' => 'Not given', 'settlement' => 'cash']);
        $october = $this->props('/tax?tab=vat&month=2026-10')['vat'];
        $november = $this->props('/tax?tab=vat&month=2026-11')['vat'];
        $this->assertEquals([1000, 140], [$october['taxable_sales'], $october['output']]);
        $this->assertEquals([1000, -140], [$november['credit_notes_base'], $november['output']]);
    }

    /** docs/AGING_AND_TAX.md: "a correction made later (e.g. an invoice cancelled) is dated the day it is made, so it lands in the current month's return". */
    public function test_an_invoice_cancelled_in_november_leaves_the_filed_return_of_october_as_it_was(): void
    {
        $invoice = $this->octoberSale();
        $this->send('POST', "/invoices/{$invoice->id}/cancel", ['reason' => 'Issued by mistake']);
        $october = $this->props('/tax?tab=vat&month=2026-10')['vat'];
        $november = $this->props('/tax?tab=vat&month=2026-11')['vat'];
        $this->assertEquals([140, -140], [$october['output'], $november['output']], 'the VAT is in the right months');
        $this->assertEquals([1000, 1000], [$october['taxable_sales'], $november['credit_notes_base']], 'sales with VAT of October, sales cancelled in November');
    }

    // ── equipment sold after the months before were closed ──────────────

    public function test_equipment_not_worn_down_for_months_can_still_be_sold_after_they_are_closed(): void
    {
        $this->signIn(UserRole::Owner);
        $this->opening(500);
        $this->send('POST', '/assets', ['name' => 'Chair', 'category' => 'furniture', 'branch_id' => Branch::query()->value('id'), 'purchase_date' => '2026-07-10', 'cost' => 1200, 'source' => 'opening', 'opening_accumulated' => 0, 'life_years' => 1, 'start_month' => '2026-08']);
        for ($m = 1; $m <= 10; $m++) {
            $this->send('POST', '/month-end/close', ['month' => sprintf('2026-%02d', $m), 'acknowledge' => true]);
        }
        $chair = FixedAsset::query()->firstOrFail();
        $this->send('POST', "/assets/{$chair->id}/dispose", ['method' => 'sold', 'date' => '2026-11-02', 'proceeds' => 1000, 'proceeds_to' => 'cash']);
        $this->assertEqualsWithDelta(300, $this->ledger('5400'), 0.001, 'August, September and October at 100');
        $this->assertEqualsWithDelta(-100, $this->ledger('4110'), 0.001, 'sold at 1,000, worth 900');
    }
}
