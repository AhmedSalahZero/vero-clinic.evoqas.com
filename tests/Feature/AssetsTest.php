<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AccountingPeriod;
use App\Models\Branch;
use App\Models\DepreciationLine;
use App\Models\DepreciationRun;
use App\Models\FixedAsset;
use App\Services\AssetService;
use App\Services\JournalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BillsPatients;
use Tests\TestCase;

/**
 * Phase 8, step 4 — fixed assets and depreciation. "Now" is Monday 2 Nov 2026. The usual asset: a 12,000 ultrasound bought on 10 Jan 2026,
 * 24 months, nothing left at the end, depreciation starting in January (chosen — the default would be February), so 500 a month.
 */
class AssetsTest extends TestCase
{
    use RefreshDatabase, BillsPatients;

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

    private function again(): void
    {
        Cache::flush();
    }

    private function branchId(): int
    {
        return (int) Branch::query()->where('company_id', $this->company->id)->orderBy('id')->value('id');
    }

    private function fund(string $to, float $amount, ?int $branch = null): void
    {
        JournalService::post($this->company->id, '2026-01-01', 'Test funds', [
            ['account' => $to === 'cash' ? '1000' : '1010', 'debit' => $amount, 'credit' => 0], ['account' => '3000', 'debit' => 0, 'credit' => $amount],
        ], null, $branch ?? $this->branchId());
    }

    private function body(array $over = []): array
    {
        return array_merge(['name' => 'Ultrasound', 'category' => 'medical', 'purchase_date' => '2026-01-10', 'cost' => 12000, 'source' => 'purchase', 'paid_from' => 'cash', 'life_years' => 2, 'start_month' => '2026-01'], $over);
    }

    private function buy(array $over = []): FixedAsset
    {
        $this->again();
        $this->post('/assets', $this->body($over))->assertSessionHasNoErrors();

        return FixedAsset::query()->orderByDesc('id')->firstOrFail();
    }

    private function runTo(string $month)
    {
        $this->again();

        return $this->post('/assets/depreciation', ['month' => $month]);
    }

    // ── the register ────────────────────────────────────────────────────

    public function test_buying_an_asset_registers_it_and_puts_the_cost_in_the_books(): void
    {
        $owner = $this->signIn(UserRole::Owner);
        $this->fund('cash', 20000);

        $a = $this->buy();

        $this->assertSame('FA-0001', $a->code);
        $this->assertSame('purchase', $a->source);
        $this->assertSame(24, $a->life_months);
        $this->assertEquals(12000, $a->cost);
        $this->assertEquals(500, $a->monthly());
        $this->assertSame($owner->id, $a->created_by);
        $this->assertSame([['1000', 0.0, 12000.0], ['1300', 12000.0, 0.0]], $this->linesOf($a->purchase_entry_id));
        $this->assertEqualsWithDelta(8000, $this->ledger('1000'), 0.001);
        $this->assertDatabaseHas('audit_logs', ['event' => 'asset.registered']);
    }

    public function test_furniture_goes_to_its_own_account_and_the_bank_or_the_owner_can_pay(): void
    {
        $this->signIn(UserRole::Accountant);
        $this->fund('bank', 10000);

        $this->buy(['name' => 'Desk', 'category' => 'furniture', 'cost' => 4000, 'paid_from' => 'bank']);
        $this->assertEqualsWithDelta(4000, $this->ledger('1310'), 0.001);
        $this->assertEqualsWithDelta(6000, $this->ledger('1010'), 0.001);

        $this->buy(['name' => 'Gift from the owner', 'cost' => 9000, 'paid_from' => 'owner']);
        $this->assertEqualsWithDelta(-9000, $this->ledger('3100'), 0.001, 'the owner put it in');
        $this->assertSame('FA-0002', FixedAsset::query()->orderByDesc('id')->value('code'));
    }

    public function test_an_asset_the_clinic_already_owned_is_only_registered_not_booked_again(): void
    {
        $this->signIn(UserRole::Owner);

        $a = $this->buy(['source' => 'opening', 'cost' => 20000, 'salvage_value' => 2000, 'opening_accumulated' => 8000, 'life_years' => 1.5, 'start_month' => '2026-11', 'paid_from' => null]);

        $this->assertSame('opening', $a->source);
        $this->assertNull($a->purchase_entry_id);
        $this->assertSame(18, $a->life_months);
        $this->assertEquals(10000, $a->depreciable());
        $this->assertEqualsWithDelta(0, $this->ledger('1300'), 0.001, 'nothing posted: it is already in the opening balances');
        $this->assertEquals(12000, $a->bookValue());
    }

    public function test_the_asset_form_is_checked(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $cases = [
            'name' => ['name' => ''], 'category' => ['category' => 'vehicle'], 'purchase_date' => ['purchase_date' => 'soon'], 'cost' => ['cost' => 0], 'life_years' => ['life_years' => 0.25],
            'source' => ['source' => 'gift'], 'paid_from' => ['paid_from' => 'cheque'], 'start_month' => ['start_month' => '2026-13'], 'salvage_value' => ['salvage_value' => -1],
        ];

        foreach ($cases as $field => $over) {
            $this->again();
            $this->post('/assets', $this->body($over))->assertSessionHasErrors($field);
        }
        $this->again();
        $this->post('/assets', $this->body(['branch_id' => Branch::withoutGlobalScopes()->where('company_id', '!=', $this->company->id)->value('id') ?? 99999]))->assertSessionHasErrors('branch_id');
        $this->assertSame(0, FixedAsset::query()->count());
    }

    public function test_the_money_terms_make_sense_and_a_purchase_must_say_what_paid_for_it(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);

        $this->post('/assets', $this->body(['salvage_value' => 13000]))->assertSessionHasErrors('salvage_value');                       // more than it cost
        $this->again();
        $this->post('/assets', $this->body(['source' => 'opening', 'salvage_value' => 5000, 'opening_accumulated' => 8000]))->assertSessionHasErrors('salvage_value');
        $this->again();
        $this->post('/assets', $this->body(['paid_from' => null]))->assertSessionHasErrors('paid_from');
        $this->again();
        $this->post('/assets', $this->body(['purchase_date' => '2026-11-09']))->assertSessionHasErrors('purchase_date');                // in the future
        $this->assertSame(0, FixedAsset::query()->count());
    }

    public function test_an_asset_cannot_be_bought_with_more_cash_than_there_is(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 5000);

        $this->post('/assets', $this->body())->assertSessionHasErrors('cost');

        $this->assertSame(0, FixedAsset::query()->count());
        $this->assertEqualsWithDelta(5000, $this->ledger('1000'), 0.001);
    }

    public function test_a_closed_month_cannot_be_bought_into_and_nothing_is_half_made(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        AccountingPeriod::create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 10, 'status' => 'closed']);

        $this->post('/assets', $this->body(['purchase_date' => '2026-10-15', 'start_month' => '2026-10']))->assertSessionHasErrors();

        $this->assertSame(0, FixedAsset::query()->count());
    }

    public function test_only_the_owner_and_the_accountant_use_the_assets_screens(): void
    {
        foreach ([UserRole::Owner, UserRole::Accountant] as $role) {
            $this->signIn($role);
            $this->get('/assets')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Assets/Index'));
            $this->get('/assets/create')->assertOk();
        }
        foreach ([UserRole::BranchManager, UserRole::HrOfficer, UserRole::Doctor, UserRole::Nurse, UserRole::Receptionist, UserRole::Cashier, UserRole::Pharmacist, UserRole::LabTech, UserRole::Auditor] as $role) {
            $this->signIn($role);
            $this->get('/assets')->assertForbidden();
            $this->post('/assets', $this->body())->assertForbidden();
            $this->post('/assets/depreciation', ['month' => '2026-10'])->assertForbidden();
        }
    }

    // ── changing and removing ───────────────────────────────────────────

    public function test_the_description_changes_freely_but_a_bought_assets_cost_never(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $a = $this->buy();

        $this->again();
        $this->patch("/assets/{$a->id}", $this->body(['name' => 'Ultrasound Pro', 'serial_no' => 'SN-1', 'notes' => 'Room 3']))->assertSessionHasNoErrors();
        $a->refresh();
        $this->assertSame('Ultrasound Pro', $a->name);
        $this->assertSame('SN-1', $a->serial_no);

        $this->again();
        $this->patch("/assets/{$a->id}", $this->body(['cost' => 13000]))->assertSessionHasErrors('cost');
        $this->again();
        $this->patch("/assets/{$a->id}", $this->body(['category' => 'furniture']))->assertSessionHasErrors('cost');
        $this->assertEquals(12000, $a->refresh()->cost);
        $this->assertSame('medical', $a->category);
    }

    public function test_the_life_and_values_change_until_depreciation_starts_and_then_are_locked(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $a = $this->buy();

        $this->again();
        $this->patch("/assets/{$a->id}", $this->body(['life_years' => 3, 'salvage_value' => 1200]))->assertSessionHasNoErrors();
        $a->refresh();
        $this->assertSame(36, $a->life_months);
        $this->assertEquals(1200, $a->salvage_value);

        $this->runTo('2026-01')->assertSessionHasNoErrors();
        $this->again();
        $this->patch("/assets/{$a->id}", $this->body(['life_years' => 5, 'salvage_value' => 1200]))->assertSessionHasErrors('life_months');
        $this->assertSame(36, $a->refresh()->life_months);
        $this->again();
        $this->patch("/assets/{$a->id}", $this->body(['life_years' => 3, 'salvage_value' => 1200, 'name' => 'Renamed']))->assertSessionHasNoErrors();      // the same terms and a new name are fine
        $this->assertSame('Renamed', $a->refresh()->name);
    }

    public function test_an_opening_asset_can_be_corrected_before_depreciation(): void
    {
        $this->signIn(UserRole::Owner);
        $a = $this->buy(['source' => 'opening', 'cost' => 20000, 'opening_accumulated' => 8000, 'paid_from' => null]);

        $this->again();
        $this->patch("/assets/{$a->id}", $this->body(['source' => 'opening', 'cost' => 22000, 'opening_accumulated' => 9000, 'paid_from' => null]))->assertSessionHasNoErrors();

        $a->refresh();
        $this->assertEquals(22000, $a->cost);
        $this->assertEquals(9000, $a->opening_accumulated);
    }

    public function test_a_mistaken_asset_is_removed_with_its_purchase_reversed_but_only_before_any_depreciation(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $a = $this->buy();

        $this->again();
        $this->post("/assets/{$a->id}/cancel", [])->assertSessionHasErrors('reason');
        $this->again();
        $this->post("/assets/{$a->id}/cancel", ['reason' => 'Entered twice'])->assertRedirect('/assets');

        $this->assertSame('cancelled', $a->refresh()->status);
        $this->assertEqualsWithDelta(0, $this->ledger('1300'), 0.001);
        $this->assertEqualsWithDelta(50000, $this->ledger('1000'), 0.001);
        $this->get('/assets')->assertInertia(fn (Assert $p) => $p->where('assets.total', 0));

        $b = $this->buy(['name' => 'Second']);
        $this->runTo('2026-01');
        $this->again();
        $this->post("/assets/{$b->id}/cancel", ['reason' => 'Late'])->assertSessionHasErrors('reason');
        $this->assertSame('active', $b->refresh()->status);
    }

    // ── depreciation ────────────────────────────────────────────────────

    public function test_depreciation_up_to_a_month_charges_every_month_not_yet_charged(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $a = $this->buy();

        $this->runTo('2026-03')->assertSessionHasNoErrors();                    // Jan, Feb and Mar: three months, 1,500

        $run = DepreciationRun::query()->firstOrFail();
        $this->assertSame('DR-2026-03-00001', $run->number);
        $this->assertEquals(1500, $run->total);
        $this->assertSame([['1390', 0.0, 1500.0], ['5400', 1500.0, 0.0]], $this->linesOf($run->entry_ids[0]));
        $a->refresh();
        $this->assertEquals(1500, $a->accumulated);
        $this->assertSame('2026-03', $a->last_month);
        $line = DepreciationLine::query()->firstOrFail();
        $this->assertSame(['2026-01', '2026-03'], [$line->from_month, $line->to_month]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'asset.depreciation_run']);

        $this->runTo('2026-03')->assertSessionHasErrors('month');                 // nothing more up to March
        $this->runTo('2026-06')->assertSessionHasNoErrors();                     // April, May, June
        $this->assertEquals(3000, $a->refresh()->accumulated);
        $this->assertEquals(9000, $a->bookValue());
    }

    public function test_the_last_month_takes_the_cents_so_the_total_is_exactly_the_cost(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $a = $this->buy(['cost' => 1000, 'life_years' => 0.5, 'purchase_date' => '2026-01-05']);                  // 6 months: 166.67 × 5 + 166.65

        $this->runTo('2026-05');
        $this->assertEquals(833.35, $a->refresh()->accumulated);
        $this->runTo('2026-10');
        $this->assertEquals(1000, $a->refresh()->accumulated);
        $this->assertEquals(0, $a->bookValue());
        $this->runTo('2026-10')->assertSessionHasErrors('month');                  // fully written off: nothing more, ever
    }

    public function test_the_salvage_value_stays_in_the_books(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $a = $this->buy(['cost' => 10000, 'salvage_value' => 1000, 'life_years' => 3]);                           // 9,000 over 36 months = 250

        $this->runTo('2026-10');                                                    // January to October: 10 months
        $this->assertEquals(2500, $a->refresh()->accumulated);
        $this->runTo('2026-10');                                                    // nothing new
        $this->assertEquals(7500, $a->bookValue());
        $this->assertGreaterThanOrEqual(1000, $a->bookValue(), 'it never goes below the value kept at the end of its life');
    }

    public function test_an_asset_that_starts_later_is_not_charged_before_its_start_month(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $a = $this->buy(['start_month' => '2026-10']);

        $this->runTo('2026-09')->assertSessionHasErrors('month');
        $this->runTo('2026-10')->assertSessionHasNoErrors();
        $this->assertEquals(500, $a->refresh()->accumulated);
    }

    public function test_an_asset_already_owned_depreciates_what_is_left_over_the_life_that_is_left(): void
    {
        $this->signIn(UserRole::Owner);
        $a = $this->buy(['source' => 'opening', 'cost' => 20000, 'salvage_value' => 2000, 'opening_accumulated' => 8000, 'life_years' => 20 / 12, 'start_month' => '2026-10', 'paid_from' => null]);
        $this->assertSame(20, $a->life_months);

        $this->runTo('2026-11')->assertSessionHasNoErrors();                        // October and November: 2 × 500

        $a->refresh();
        $this->assertEquals(1000, $a->accumulated);
        $this->assertEquals(9000, $a->totalAccumulated());
        $this->assertEquals(11000, $a->bookValue());
    }

    public function test_each_branch_gets_its_own_entry_and_the_month_must_have_started(): void
    {
        $heli = Branch::factory()->create(['company_id' => $this->company->id, 'name' => 'Heliopolis', 'code' => 'HELI']);
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $this->fund('cash', 50000, $heli->id);
        $this->buy(['name' => 'Maadi unit', 'branch_id' => $this->branchId()]);
        $this->buy(['name' => 'Heliopolis unit', 'branch_id' => $heli->id, 'cost' => 6000]);

        $this->runTo('2026-12')->assertSessionHasErrors('month');                      // December has not started

        $this->runTo('2026-01')->assertSessionHasNoErrors();
        $run = DepreciationRun::query()->firstOrFail();
        $this->assertCount(2, $run->entry_ids);
        $byBranch = DB::table('journal_entries')->whereIn('id', $run->entry_ids)->pluck('id', 'branch_id');
        $this->assertSame([['1390', 0.0, 250.0], ['5400', 250.0, 0.0]], $this->linesOf($byBranch[$heli->id]));
        $this->assertEquals(750, $run->total);
    }

    public function test_depreciation_is_dated_the_last_day_of_the_month_or_today(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $this->buy();

        $this->runTo('2026-10');
        $this->assertSame('2026-10-31', DB::table('journal_entries')->where('id', DepreciationRun::query()->firstOrFail()->entry_ids[0])->value('date'));
        $this->runTo('2026-11');
        $this->assertSame('2026-11-02', DB::table('journal_entries')->where('id', DepreciationRun::query()->orderByDesc('id')->firstOrFail()->entry_ids[0])->value('date'), 'the month is not over: today');
    }

    public function test_a_closed_month_cannot_be_depreciated_into_and_nothing_is_half_made(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $a = $this->buy();
        AccountingPeriod::create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 10, 'status' => 'closed']);

        $this->runTo('2026-10')->assertSessionHasErrors();

        $this->assertSame(0, DepreciationRun::query()->count());
        $this->assertEquals(0, $a->refresh()->accumulated);
    }

    public function test_the_latest_run_can_be_cancelled_and_the_months_are_charged_again(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $a = $this->buy();
        $this->runTo('2026-03');
        $this->runTo('2026-06');
        $first = DepreciationRun::query()->orderBy('id')->firstOrFail();
        $second = DepreciationRun::query()->orderByDesc('id')->firstOrFail();

        $this->again();
        $this->post("/assets/depreciation/{$first->id}/cancel", ['reason' => 'x'])->assertSessionHasErrors('reason');          // not the latest
        $this->again();
        $this->post("/assets/depreciation/{$second->id}/cancel", [])->assertSessionHasErrors('reason');
        $this->again();
        $this->post("/assets/depreciation/{$second->id}/cancel", ['reason' => 'Wrong life'])->assertSessionHasNoErrors();

        $a->refresh();
        $this->assertSame('cancelled', $second->refresh()->status);
        $this->assertEquals(1500, $a->accumulated);
        $this->assertSame('2026-03', $a->last_month);
        $this->assertEqualsWithDelta(1500, $this->ledger('5400'), 0.001, 'the second run was reversed');
        $this->assertDatabaseHas('audit_logs', ['event' => 'asset.depreciation_cancelled']);

        $this->runTo('2026-06')->assertSessionHasNoErrors();                    // April to June again
        $this->assertEquals(3000, $a->refresh()->accumulated);
    }

    public function test_the_preview_shows_what_a_run_would_charge(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $this->buy();
        $this->buy(['name' => 'Desk', 'category' => 'furniture', 'cost' => 2400, 'life_years' => 2, 'purchase_date' => '2026-03-01', 'start_month' => '2026-03']);

        $this->get('/assets?tab=depreciation&month=2026-04')->assertInertia(fn (Assert $p) => $p->component('Assets/Index')->where('tab', 'depreciation')->where('month', '2026-04')
            ->has('preview.rows', 2)->where('preview.total', fn ($v) => abs($v - (2000 + 200)) < 0.01)->where('preview.rows.0.from', '2026-01')->where('preview.rows.1.from', '2026-03'));
        $this->get('/assets?month=junk')->assertInertia(fn (Assert $p) => $p->where('month', '2026-10'));            // today is early in the month: last month
    }

    // ── selling and scrapping ───────────────────────────────────────────

    public function test_selling_above_its_worth_charges_depreciation_first_and_records_a_gain(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $a = $this->buy();
        $this->runTo('2026-05');                                                    // 5 × 500 = 2,500 written off

        $this->again();
        $this->post("/assets/{$a->id}/dispose", ['method' => 'sold', 'date' => '2026-07-15', 'proceeds' => 10000, 'proceeds_to' => 'bank'])->assertSessionHasNoErrors();

        $a->refresh();
        $this->assertSame('disposed', $a->status);
        $this->assertEquals(3000, $a->accumulated, 'June is added: depreciation is charged up to the month before the sale (June counts, July does not)');
        $this->assertEquals(9000, $a->bookValue());
        $this->assertEquals(10000, $a->disposal_proceeds);
        $this->assertSame('sold', $a->disposal_method);
        $this->assertSame('2026-07-15', $a->disposed_on->toDateString());
        // cost 12,000, wear 3,000 (2,500 booked + 500 now) → worth 9,000, sold for 10,000 → gain 1,000
        $this->assertSame([['1010', 10000.0, 0.0], ['1300', 0.0, 12000.0], ['1390', 2500.0, 0.0], ['4110', 0.0, 1000.0], ['5400', 500.0, 0.0]], $this->linesOf($a->disposal_entry_id));
        $this->assertEqualsWithDelta(0, $this->ledger('1300'), 0.001);
        $this->assertEqualsWithDelta(0, $this->ledger('1390'), 0.001, 'the wear left the books with the asset');
        $this->assertSame(1, DepreciationLine::query()->whereNull('run_id')->count());
        $this->assertDatabaseHas('audit_logs', ['event' => 'asset.disposed']);
    }

    public function test_selling_for_less_records_a_loss_and_scrapping_loses_what_is_left(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $sold = $this->buy(['name' => 'Sold cheap']);
        $scrap = $this->buy(['name' => 'Scrapped']);
        $this->runTo('2026-06');                                                    // 6 × 500 = 3,000 each

        $this->again();
        $this->post("/assets/{$sold->id}/dispose", ['method' => 'sold', 'date' => '2026-07-02', 'proceeds' => 6000, 'proceeds_to' => 'cash'])->assertSessionHasNoErrors();
        // worth 9,000 (12,000 − 3,000; nothing more until July is over), sold for 6,000 → loss 3,000
        $this->assertSame([['1000', 6000.0, 0.0], ['1300', 0.0, 12000.0], ['1390', 3000.0, 0.0], ['5940', 3000.0, 0.0]], $this->linesOf($sold->refresh()->disposal_entry_id));

        $this->again();
        $this->post("/assets/{$scrap->id}/dispose", ['method' => 'scrapped', 'date' => '2026-07-02'])->assertSessionHasNoErrors();
        $this->assertSame([['1300', 0.0, 12000.0], ['1390', 3000.0, 0.0], ['5940', 9000.0, 0.0]], $this->linesOf($scrap->refresh()->disposal_entry_id));
        $this->assertEquals(0, $scrap->disposal_proceeds);
    }

    public function test_a_fully_written_off_asset_scrapped_makes_no_gain_and_no_loss(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $a = $this->buy(['cost' => 1000, 'life_years' => 0.5, 'purchase_date' => '2026-01-05']);
        $this->runTo('2026-06');

        $this->again();
        $this->post("/assets/{$a->id}/dispose", ['method' => 'scrapped', 'date' => '2026-09-01'])->assertSessionHasNoErrors();

        $this->assertSame([['1300', 0.0, 1000.0], ['1390', 1000.0, 0.0]], $this->linesOf($a->refresh()->disposal_entry_id));
    }

    public function test_a_sale_needs_a_date_that_fits_and_says_where_the_money_went(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $a = $this->buy();
        $this->runTo('2026-05');
        $url = "/assets/{$a->id}/dispose";

        $this->again();
        $this->post($url, ['method' => 'sold', 'date' => '2026-05-20', 'proceeds' => 100, 'proceeds_to' => 'cash'])->assertSessionHasErrors('date');       // depreciation already charged for May
        $this->again();
        $this->post($url, ['method' => 'sold', 'date' => '2026-01-05', 'proceeds' => 100, 'proceeds_to' => 'cash'])->assertSessionHasErrors('date');       // before it was bought
        $this->again();
        $this->post($url, ['method' => 'sold', 'date' => '2026-11-09', 'proceeds' => 100, 'proceeds_to' => 'cash'])->assertSessionHasErrors('date');       // the future
        $this->again();
        $this->post($url, ['method' => 'sold', 'date' => '2026-07-01', 'proceeds' => 100])->assertSessionHasErrors('proceeds_to');
        $this->again();
        $this->post($url, ['method' => 'gifted', 'date' => '2026-07-01'])->assertSessionHasErrors('method');
        $this->again();
        $this->post($url, ['method' => 'sold', 'date' => '2026-07-01', 'proceeds' => -5, 'proceeds_to' => 'cash'])->assertSessionHasErrors('proceeds');
        $this->assertSame('active', $a->refresh()->status);
        $this->assertSame(0, DepreciationLine::query()->whereNull('run_id')->count());
    }

    public function test_a_sold_asset_is_gone_from_depreciation_and_cannot_be_sold_twice(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $a = $this->buy();
        $this->runTo('2026-02');
        $this->again();
        $this->post("/assets/{$a->id}/dispose", ['method' => 'scrapped', 'date' => '2026-03-10'])->assertSessionHasNoErrors();

        $this->again();
        $this->post("/assets/{$a->id}/dispose", ['method' => 'scrapped', 'date' => '2026-03-11'])->assertSessionHasErrors('status');
        $this->runTo('2026-10')->assertSessionHasErrors('month');                       // nothing left to charge
        $this->get('/assets')->assertInertia(fn (Assert $p) => $p->where('assets.total', 0)->where('tiles.cost', fn ($v) => $v == 0));
        $this->get('/assets?status=disposed')->assertInertia(fn (Assert $p) => $p->where('assets.total', 1));
    }

    public function test_a_run_cannot_be_cancelled_after_one_of_its_assets_was_sold(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $a = $this->buy();
        $this->runTo('2026-02');
        $run = DepreciationRun::query()->firstOrFail();
        $this->again();
        $this->post("/assets/{$a->id}/dispose", ['method' => 'scrapped', 'date' => '2026-04-10'])->assertSessionHasNoErrors();

        $this->again();
        $this->post("/assets/depreciation/{$run->id}/cancel", ['reason' => 'x'])->assertSessionHasErrors('reason');
        $this->assertSame('posted', $run->refresh()->status);
    }

    // ── the screens ─────────────────────────────────────────────────────

    public function test_the_register_shows_each_asset_with_its_values_and_the_tiles(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $this->buy();
        $this->buy(['name' => 'Desk', 'category' => 'furniture', 'cost' => 2400, 'purchase_date' => '2026-03-01', 'start_month' => '2026-03']);
        $this->runTo('2026-04');

        $this->get('/assets')->assertInertia(fn (Assert $p) => $p->component('Assets/Index')->where('assets.total', 2)->where('assets.data.0.code', 'FA-0001')
            ->where('assets.data.0.accumulated', fn ($v) => abs($v - 2000) < 0.01)->where('assets.data.0.book_value', fn ($v) => abs($v - 10000) < 0.01)->where('assets.data.0.life_years', fn ($v) => abs($v - 2) < 0.01)
            ->where('tiles.cost', fn ($v) => abs($v - 14400) < 0.01)->where('tiles.accumulated', fn ($v) => abs($v - 2200) < 0.01)->where('tiles.book', fn ($v) => abs($v - 12200) < 0.01)
            ->where('tiles.monthly', fn ($v) => abs($v - 600) < 0.01)->has('runs', 1));
        $this->get('/assets?q=desk')->assertInertia(fn (Assert $p) => $p->where('assets.total', 1));
        $this->get('/assets?q=FA-0001')->assertInertia(fn (Assert $p) => $p->where('assets.total', 1)->where('assets.data.0.name', 'Ultrasound'));
    }

    public function test_the_register_is_compared_with_the_books_and_a_difference_shows(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $this->buy();
        $this->runTo('2026-02');

        $this->get('/assets')->assertInertia(fn (Assert $p) => $p->where('agreement.medical.difference', fn ($v) => abs($v) < 0.01)->where('agreement.accumulated.books', fn ($v) => abs($v - 1000) < 0.01)->where('agreement.accumulated.difference', fn ($v) => abs($v) < 0.01));

        // equipment typed in the opening balances but never registered: the books have it, the register does not
        JournalService::post($this->company->id, '2026-01-01', 'Equipment typed in the opening balances', [['account' => '1300', 'debit' => 5000, 'credit' => 0], ['account' => '3000', 'debit' => 0, 'credit' => 5000]], null, $this->branchId());
        $this->get('/assets')->assertInertia(fn (Assert $p) => $p->where('agreement.medical.register', fn ($v) => abs($v - 12000) < 0.01)->where('agreement.medical.books', fn ($v) => abs($v - 17000) < 0.01)->where('agreement.medical.difference', fn ($v) => abs($v + 5000) < 0.01));
    }

    public function test_one_asset_page_shows_the_values_the_history_and_what_it_is_worth_today(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $a = $this->buy();
        $this->runTo('2026-08');

        $this->get("/assets/{$a->id}")->assertInertia(fn (Assert $p) => $p->component('Assets/Show')->where('a.code', 'FA-0001')->where('a.depreciable', fn ($v) => abs($v - 12000) < 0.01)
            ->where('a.accumulated', fn ($v) => abs($v - 4000) < 0.01)->where('a.book_value', fn ($v) => abs($v - 8000) < 0.01)->has('history', 1)->where('history.0.run', 'DR-2026-08-00001')
            ->where('book_today', fn ($v) => abs($v - 7000) < 0.01)->where('locked', true));
    }

    public function test_the_asset_form_opens_for_a_new_and_for_an_existing_asset(): void
    {
        $this->signIn(UserRole::Accountant);
        $this->fund('cash', 50000);
        $a = $this->buy();

        $this->get('/assets/create')->assertInertia(fn (Assert $p) => $p->component('Assets/Form')->where('a', null)->where('this_month', '2026-11'));
        $this->get("/assets/{$a->id}/edit")->assertInertia(fn (Assert $p) => $p->where('a.name', 'Ultrasound')->where('a.source', 'purchase')->where('locked', false));
    }

    // ── other clinics, and the database ─────────────────────────────────

    public function test_another_clinics_assets_do_not_exist_for_us(): void
    {
        $other = $this->makeCompany();
        $theirs = FixedAsset::withoutGlobalScopes()->create(['company_id' => $other->id, 'seq' => 1, 'code' => 'FA-0001', 'name' => 'Theirs', 'category' => 'medical', 'purchase_date' => '2026-01-10', 'cost' => 100, 'life_months' => 12, 'start_month' => '2026-01', 'source' => 'opening']);
        $run = DepreciationRun::withoutGlobalScopes()->create(['company_id' => $other->id, 'number' => 'DR-2026-01-00001', 'series_ym' => 202601, 'seq' => 1, 'month' => '2026-01', 'status' => 'posted']);
        $this->signIn(UserRole::Owner);

        $this->get("/assets/{$theirs->id}")->assertNotFound();
        $this->get("/assets/{$theirs->id}/edit")->assertNotFound();
        $this->patch("/assets/{$theirs->id}", $this->body())->assertNotFound();
        $this->post("/assets/{$theirs->id}/dispose", ['method' => 'scrapped', 'date' => '2026-03-01'])->assertNotFound();
        $this->post("/assets/{$theirs->id}/cancel", ['reason' => 'x'])->assertNotFound();
        $this->post("/assets/depreciation/{$run->id}/cancel", ['reason' => 'x'])->assertNotFound();
        $this->get('/assets')->assertInertia(fn (Assert $p) => $p->where('assets.total', 0)->has('runs', 0));
        $this->runTo('2026-10')->assertSessionHasErrors('month');                       // their asset is not ours to depreciate
    }

    public function test_the_new_tables_and_accounts_exist(): void
    {
        foreach (['fixed_assets', 'depreciation_runs', 'depreciation_lines'] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
            $this->assertTrue(Schema::hasColumn($table, 'company_id'), "{$table} must carry company_id so deleting an organization removes it");
        }
        foreach (['5400', '4110', '5940'] as $code) {
            $this->assertTrue(\App\Models\Account::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', $code)->exists(), "account {$code}");
        }
    }

    public function test_a_gain_and_a_loss_on_disposal_are_other_income_and_other_expense_in_the_statements(): void
    {
        $this->assertContains('4110', \App\Support\StatementMath::OTHER_INCOME);
        $this->assertContains('4110', \App\Support\StatementMath::REVENUE_EXCLUDED);
        $this->assertContains('5940', \App\Support\StatementMath::OTHER_EXPENSE);
    }

    public function test_the_books_balance_after_buying_depreciating_and_selling(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $a = $this->buy();
        $this->runTo('2026-05');
        $this->again();
        $this->post("/assets/{$a->id}/dispose", ['method' => 'sold', 'date' => '2026-07-15', 'proceeds' => 10000, 'proceeds_to' => 'bank']);

        $this->assertEqualsWithDelta(0, (float) DB::table('journal_lines')->where('company_id', $this->company->id)->selectRaw('sum(debit) - sum(credit) as d')->value('d'), 0.001);
        $this->assertEqualsWithDelta(3000 - 1000, $this->ledger('5400') + $this->ledger('4110'), 0.001, 'depreciation 3,000 less the gain 1,000 = a net cost of 2,000');
        $this->assertEqualsWithDelta(0, $this->ledger('1390'), 0.001);
    }

    // ── a run is taken back in its own month ────────────────────────────

    /** Depreciation, by month, on the lines of the books. */
    private function charged(string $month, ?int $branch = null): float
    {
        return round((float) DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('e.company_id', $this->company->id)->where('a.code', '5400')->where('e.date', 'like', "{$month}-%")->when($branch, fn ($q) => $q->where('e.branch_id', $branch))->sum(DB::raw('l.debit - l.credit')), 2);
    }

    private function cancelRun(DepreciationRun $run)
    {
        $this->again();

        return $this->post("/assets/depreciation/{$run->id}/cancel", ['reason' => 'Wrong life']);
    }

    public function test_a_run_cancelled_in_the_next_month_and_run_again_charges_its_own_month_once(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $this->buy(['purchase_date' => '2026-10-01', 'start_month' => '2026-10']);                    // 12,000 over 24 months: 500 a month
        $this->runTo('2026-10')->assertSessionHasNoErrors();                                          // on 2 November, dated 31 October
        $run = DepreciationRun::query()->firstOrFail();

        $this->cancelRun($run)->assertSessionHasNoErrors();
        $this->assertSame([0.0, 0.0], [$this->charged('2026-10'), $this->charged('2026-11')]);
        $back = \App\Models\JournalEntry::query()->where('reverses_id', $run->entry_ids[0])->firstOrFail();
        $this->assertSame('2026-10-31', $back->date->toDateString());
        $this->assertSame([['1390', 500.0, 0.0], ['5400', 0.0, 500.0]], $this->linesOf($back->id));

        $this->runTo('2026-10')->assertSessionHasNoErrors();
        $this->assertSame([500.0, 0.0], [$this->charged('2026-10'), $this->charged('2026-11')]);
        $this->cancelRun($run)->assertSessionHasErrors('reason');                                     // the first one is taken back already
        $this->assertSame(500.0, $this->charged('2026-10'));
    }

    public function test_a_run_of_a_closed_month_cannot_be_cancelled(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $a = $this->buy(['purchase_date' => '2026-10-01', 'start_month' => '2026-10']);
        $this->runTo('2026-10');
        AccountingPeriod::create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 10, 'status' => 'closed']);

        $this->cancelRun(DepreciationRun::query()->firstOrFail())->assertSessionHasErrors('reason');
        $this->assertSame('posted', DepreciationRun::query()->value('status'));
        $this->assertEquals(500, $a->refresh()->accumulated);
        $this->assertSame(500.0, $this->charged('2026-10'));
    }

    public function test_a_run_can_be_cancelled_after_the_vat_of_its_month_was_filed(): void
    {
        $this->company->update(['features' => array_merge($this->company->features ?? [], ['vat' => true])]);
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $this->buy(['purchase_date' => '2026-10-01', 'start_month' => '2026-10']);
        $this->runTo('2026-10');
        $this->again();
        $this->post('/tax/file', ['month' => '2026-10'])->assertSessionHasNoErrors();
        $this->assertSame(1, \App\Models\TaxFiling::query()->count());
        $before = \App\Services\TaxService::vatMonth($this->company->id, 2026, 10);

        $this->cancelRun(DepreciationRun::query()->firstOrFail())->assertSessionHasNoErrors();
        $this->assertSame(0.0, $this->charged('2026-10'));
        $this->assertEquals($before, \App\Services\TaxService::vatMonth($this->company->id, 2026, 10));
    }

    public function test_cancelling_a_run_of_two_branches_gives_each_branch_its_own_back(): void
    {
        $dokki = $this->dokki();
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $this->fund('cash', 50000, $dokki->id);
        $this->buy(['branch_id' => $this->branchId(), 'purchase_date' => '2026-10-01', 'start_month' => '2026-10']);
        $this->buy(['branch_id' => $dokki->id, 'cost' => 6000, 'purchase_date' => '2026-10-01', 'start_month' => '2026-10']);
        $this->runTo('2026-10');
        $this->assertSame([500.0, 250.0], [$this->charged('2026-10', $this->branchId()), $this->charged('2026-10', $dokki->id)]);

        $this->cancelRun(DepreciationRun::query()->firstOrFail())->assertSessionHasNoErrors();
        foreach ([$this->branchId(), $dokki->id] as $branch) {
            $this->assertSame([0.0, 0.0], [$this->charged('2026-10', $branch), $this->charged('2026-11', $branch)]);
        }
    }

    // ── an asset every branch uses ──────────────────────────────────────

    private function dokki(): Branch
    {
        return Branch::factory()->create(['company_id' => $this->company->id, 'name' => 'Dokki', 'code' => 'DOK']);
    }

    private function branchOfEntry(int $id): ?int
    {
        return DB::table('journal_entries')->where('id', $id)->value('branch_id');
    }

    public function test_an_asset_with_no_branch_stays_shared_and_its_depreciation_shows_only_under_all_branches(): void
    {
        $dokki = $this->dokki();
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $this->fund('cash', 50000, $dokki->id);
        $shared = $this->buy(['name' => 'Server', 'branch_id' => null, 'purchase_date' => '2026-10-01', 'start_month' => '2026-10']);
        $own    = $this->buy(['name' => 'Chair', 'branch_id' => $dokki->id, 'cost' => 6000, 'purchase_date' => '2026-10-01', 'start_month' => '2026-10']);
        $this->assertSame([null, $dokki->id], [$shared->branch_id, $own->branch_id]);
        $this->assertSame($this->branchId(), $this->branchOfEntry($shared->purchase_entry_id), 'the money left a real branch');
        $this->assertEqualsWithDelta(88000 - 6000, $this->ledger('1000'), 0.001);

        $this->runTo('2026-10')->assertSessionHasNoErrors();
        $run = DepreciationRun::query()->firstOrFail();
        $by  = collect($run->entry_ids)->mapWithKeys(fn ($id) => [$this->branchOfEntry($id) ?? 0 => $this->linesOf($id)])->all();
        $this->assertEquals([0 => [['1390', 0.0, 500.0], ['5400', 500.0, 0.0]], $dokki->id => [['1390', 0.0, 250.0], ['5400', 250.0, 0.0]]], $by);

        $this->assertSame([750.0, 0.0, 250.0], [$this->charged('2026-10'), $this->charged('2026-10', $this->branchId()), $this->charged('2026-10', $dokki->id)]);
    }

    public function test_a_shared_asset_on_credit_or_by_a_loan_is_owed_by_a_real_branch(): void
    {
        $this->dokki();
        $this->signIn(UserRole::Owner);
        $this->fund('bank', 50000);
        $supplier = \App\Models\Supplier::create(['company_id' => $this->company->id, 'name' => 'MedSupply']);

        $credit = $this->buy(['branch_id' => null, 'paid_from' => 'bank', 'funding' => 'credit', 'down_payment' => 2000, 'supplier_id' => $supplier->id, 'plan' => [['mode' => 'amount', 'value' => 10000, 'due_date' => '2026-12-01']]]);
        $loan   = $this->buy(['branch_id' => null, 'paid_from' => 'bank', 'funding' => 'loan', 'down_payment' => 2000, 'lender' => 'Bank', 'loan_rows' => [['due_date' => '2026-12-01', 'principal' => 10000, 'interest' => 100]]]);

        $this->assertSame([null, null], [$credit->branch_id, $loan->branch_id]);
        $this->assertSame($this->branchId(), \App\Models\SupplierBill::query()->findOrFail($credit->supplier_bill_id)->branch_id);
        $this->assertSame($this->branchId(), \App\Models\Loan::query()->findOrFail($loan->loan_id)->branch_id);
        $this->assertSame([['1010', 0.0, 2000.0], ['1300', 12000.0, 0.0], ['2000', 0.0, 10000.0]], $this->linesOf($credit->purchase_entry_id));

        $this->again();
        $row = \App\Models\LoanInstallment::query()->firstOrFail();
        $this->post("/loan-installments/{$row->id}/pay", ['paid_from' => 'bank', 'paid_on' => '2026-11-02'])->assertSessionHasNoErrors();
        $this->assertSame($this->branchId(), $this->branchOfEntry($row->refresh()->payment_entry_id));
    }

    public function test_the_loss_of_a_shared_asset_is_of_no_branch_and_its_cash_is_of_the_branch_that_got_it(): void
    {
        $this->dokki();
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $sold  = $this->buy(['branch_id' => null, 'purchase_date' => '2026-10-01', 'start_month' => '2026-10']);
        $thrown = $this->buy(['branch_id' => null, 'cost' => 6000, 'purchase_date' => '2026-10-01', 'start_month' => '2026-10']);

        $this->again();
        $this->post("/assets/{$sold->id}/dispose", ['method' => 'sold', 'date' => '2026-11-02', 'proceeds' => 9000, 'proceeds_to' => 'cash'])->assertSessionHasNoErrors();
        $this->again();
        $this->post("/assets/{$thrown->id}/dispose", ['method' => 'scrapped', 'date' => '2026-11-02'])->assertSessionHasNoErrors();

        // sold: 12,000 less the 500 of October = 11,500 in the books, 9,000 in hand, a loss of 2,500
        $this->assertNull($this->branchOfEntry($sold->refresh()->disposal_entry_id));
        $this->assertEqualsWithDelta(50000 - 12000 - 6000 + 9000, \App\Services\CashBalance::ledger($this->company->id, $this->branchId()), 0.001);
        $this->assertEqualsWithDelta(50000 - 12000 - 6000 + 9000, $this->ledger('1000'), 0.001);
        $this->assertNull($this->branchOfEntry($thrown->refresh()->disposal_entry_id));
        $this->assertEqualsWithDelta(2500 + 5750, $this->ledger('5940'), 0.001);
        $this->assertEqualsWithDelta(0, $this->ledger('1300'), 0.001);
    }

    public function test_an_asset_can_be_set_to_shared_later_but_not_by_somebody_of_one_branch(): void
    {
        $dokki = $this->dokki();
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000, $dokki->id);
        $a = $this->buy(['branch_id' => $dokki->id]);

        $this->actingAs($this->makeUser(UserRole::Accountant, $this->company, ['branch_id' => $dokki->id]));
        $this->again();
        $this->patch("/assets/{$a->id}", $this->body(['branch_id' => null]))->assertSessionHasErrors('branch_id');
        $this->again();
        $this->post('/assets', $this->body(['branch_id' => null]))->assertSessionHasErrors('branch_id');
        $this->assertSame($dokki->id, $a->refresh()->branch_id);

        $this->signIn(UserRole::Owner);
        $this->again();
        $this->patch("/assets/{$a->id}", $this->body(['branch_id' => null]))->assertSessionHasNoErrors();
        $this->assertNull($a->refresh()->branch_id);
    }

    public function test_with_one_branch_an_asset_always_belongs_to_it(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $a = $this->buy(['branch_id' => null]);
        $this->assertSame($this->branchId(), $a->branch_id);

        $this->again();
        $this->patch("/assets/{$a->id}", $this->body(['branch_id' => null, 'name' => 'Renamed']))->assertSessionHasNoErrors();
        $this->assertSame([$this->branchId(), 'Renamed'], [$a->refresh()->branch_id, $a->name]);
    }

    // ── dates that make no sense ────────────────────────────────────────

    public function test_an_asset_already_owned_cannot_have_been_bought_tomorrow(): void
    {
        $this->signIn(UserRole::Owner);
        $owned = ['source' => 'opening', 'opening_accumulated' => 0, 'start_month' => '2026-11'];

        $this->post('/assets', $this->body($owned + ['purchase_date' => '2026-11-03']))->assertSessionHasErrors(['purchase_date' => __('ui.px_future_date')]);
        $this->assertSame(0, FixedAsset::query()->count());
        $a = $this->buy($owned + ['purchase_date' => '2026-11-02']);

        $this->again();
        $this->patch("/assets/{$a->id}", $this->body($owned + ['purchase_date' => '2026-11-03', 'start_month' => '2026-12']))->assertSessionHasErrors('purchase_date');
        $this->assertSame('2026-11-02', $a->refresh()->purchase_date->toDateString());
    }

    public function test_depreciation_cannot_start_before_the_month_of_purchase(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        $why = ['start_month' => __('ui.fa_start_before')];

        $this->post('/assets', $this->body(['purchase_date' => '2026-10-10', 'start_month' => '2026-09']))->assertSessionHasErrors($why);
        $this->assertSame(0, FixedAsset::query()->count());

        $a = $this->buy(['purchase_date' => '2026-10-10', 'start_month' => '2026-10']);                          // the month itself is allowed
        $this->again();
        $this->patch("/assets/{$a->id}", $this->body(['purchase_date' => '2026-10-10', 'start_month' => '2026-09']))->assertSessionHasErrors($why);
        $this->assertSame('2026-10', $a->refresh()->start_month);

        // one saved like this before can still get another name
        $a->update(['start_month' => '2026-01']);
        $this->again();
        $this->patch("/assets/{$a->id}", $this->body(['purchase_date' => '2026-10-10', 'start_month' => '2026-01', 'name' => 'Renamed']))->assertSessionHasNoErrors();
        $this->assertSame('Renamed', $a->refresh()->name);
    }

    public function test_an_asset_bought_before_the_opening_day_is_refused_and_one_of_that_day_is_accepted(): void
    {
        $this->signIn(UserRole::Owner);
        $this->post('/opening-balances', ['as_of' => '2026-10-01', 'cash' => [['branch_id' => $this->branchId(), 'amount' => 30000]]])->assertSessionHasNoErrors();
        $this->again();
        $this->post('/assets', $this->body(['paid_from' => 'owner', 'purchase_date' => '2026-09-30', 'start_month' => '2026-10']))->assertSessionHasErrors(['purchase_date' => __('ui.fa_before_start', ['date' => '2026-10-01'])]);
        $this->assertSame(0, FixedAsset::query()->count());

        $this->buy(['purchase_date' => '2026-10-01', 'start_month' => '2026-10']);
        $this->buy(['source' => 'opening', 'purchase_date' => '2024-01-01', 'start_month' => '2026-10']);        // owned already: any day before
        $this->assertSame(2, FixedAsset::query()->count());
    }

    public function test_selling_needs_a_price_and_scrapping_does_not(): void
    {
        $this->signIn(UserRole::Owner);
        $this->fund('cash', 50000);
        [$a, $b] = [$this->buy(), $this->buy()];
        $sell = fn (FixedAsset $asset, array $d) => tap($this, fn () => $this->again())->post("/assets/{$asset->id}/dispose", $d + ['date' => '2026-11-02']);

        $sell($a, ['method' => 'sold', 'proceeds' => null, 'proceeds_to' => 'cash'])->assertSessionHasErrors('proceeds');
        $this->assertSame('active', $a->refresh()->status);
        $sell($a, ['method' => 'sold', 'proceeds' => 0, 'proceeds_to' => 'cash'])->assertSessionHasNoErrors();
        $this->assertSame('disposed', $a->refresh()->status);
        $sell($b, ['method' => 'scrapped', 'proceeds' => null])->assertSessionHasNoErrors();
        $this->assertSame('disposed', $b->refresh()->status);
    }
}
