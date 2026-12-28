<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Services\JournalService;
use App\Services\StatementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\BillsPatients;
use Tests\TestCase;

/** The statements after equipment has been bought, depreciated and sold: the cash flow reads the way an accountant expects. "Now" is Monday 2 Nov 2026. */
class StatementsAssetsTest extends TestCase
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

    private function lines(array $section): array
    {
        $out = [];
        foreach ($section['lines'] as $l) {
            $out[$l['key'] === 'account' ? 'account:'.$l['code'] : $l['key']] = round((float) $l['amount'], 2);
        }

        return $out;
    }

    private function buyDepreciateSell(): void
    {
        $branch = (int) Branch::query()->where('company_id', $this->company->id)->orderBy('id')->value('id');
        JournalService::post($this->company->id, '2026-01-01', 'Test funds', [['account' => '1000', 'debit' => 50000, 'credit' => 0], ['account' => '3000', 'debit' => 0, 'credit' => 50000]], null, $branch);
        $this->signIn(UserRole::Owner);

        Cache::flush();
        $this->post('/assets', ['name' => 'Ultrasound', 'category' => 'medical', 'purchase_date' => '2026-01-10', 'cost' => 12000, 'source' => 'purchase', 'paid_from' => 'cash', 'life_years' => 2, 'start_month' => '2026-01'])->assertSessionHasNoErrors();
        Cache::flush();
        $this->post('/assets/depreciation', ['month' => '2026-05'])->assertSessionHasNoErrors();                         // 5 × 500
        Cache::flush();
        $asset = \App\Models\FixedAsset::query()->firstOrFail();
        $this->post("/assets/{$asset->id}/dispose", ['method' => 'sold', 'date' => '2026-07-15', 'proceeds' => 10000, 'proceeds_to' => 'bank'])->assertSessionHasNoErrors();   // June 500 more, gain 1,000
    }

    public function test_the_cash_flow_shows_the_wear_the_gain_and_the_money_from_the_sale(): void
    {
        $this->buyDepreciateSell();

        $cash = StatementService::pack($this->company, '2026-01-01', '2026-11-30', null, false)['cash'];

        $this->assertSame(['profit' => -2000.0, 'depreciation' => 3000.0, 'gain_on_disposal' => -1000.0], $this->lines($cash['operating']));
        $this->assertSame(['equipment_sold' => 10000.0, 'equipment_bought' => -12000.0], $this->lines($cash['investing']));
        $this->assertEqualsWithDelta(0, $cash['operating']['total'], 0.001, 'the day-to-day business made no cash from this');
        $this->assertEqualsWithDelta(-2000, $cash['investing']['total'], 0.001);
        $this->assertEqualsWithDelta(50000, $cash['financing']['total'], 0.001);
        $this->assertEqualsWithDelta(48000, $cash['net_change'], 0.001);
        $this->assertTrue($cash['reconciles'], 'it still agrees with the cash and bank');
    }

    public function test_a_period_with_no_equipment_is_unchanged(): void
    {
        $this->buyDepreciateSell();

        $cash = StatementService::pack($this->company, '2026-09-01', '2026-11-30', null, false)['cash'];            // after everything: nothing about equipment left

        $this->assertSame(['profit' => 0.0], $this->lines($cash['operating']));
        $this->assertSame([], $this->lines($cash['investing']));
        $this->assertEqualsWithDelta(0, $cash['net_change'], 0.001);
        $this->assertTrue($cash['reconciles']);
    }

    public function test_the_wear_of_a_period_after_the_purchase_is_added_back_and_equipment_stays_one_line(): void
    {
        $branch = (int) Branch::query()->where('company_id', $this->company->id)->orderBy('id')->value('id');
        JournalService::post($this->company->id, '2026-01-01', 'Test funds', [['account' => '1000', 'debit' => 50000, 'credit' => 0], ['account' => '3000', 'debit' => 0, 'credit' => 50000]], null, $branch);
        $this->signIn(UserRole::Owner);
        Cache::flush();
        $this->post('/assets', ['name' => 'Ultrasound', 'category' => 'medical', 'purchase_date' => '2026-01-10', 'cost' => 12000, 'source' => 'purchase', 'paid_from' => 'cash', 'life_years' => 2, 'start_month' => '2026-01'])->assertSessionHasNoErrors();
        Cache::flush();
        $this->post('/assets/depreciation', ['month' => '2026-06'])->assertSessionHasNoErrors();                         // 6 × 500, dated 30 June
        Cache::flush();
        $this->post('/assets/depreciation', ['month' => '2026-10'])->assertSessionHasNoErrors();                         // July to October: 4 × 500, dated 31 October

        $july = StatementService::pack($this->company, '2026-07-01', '2026-10-31', null, false)['cash'];               // a later period: only the wear of July to October

        $this->assertSame(['profit' => -2000.0, 'depreciation' => 2000.0], $this->lines($july['operating']));
        $this->assertSame([], $this->lines($july['investing']), 'nothing was bought or sold in these months');
        $this->assertTrue($july['reconciles']);
    }
}
