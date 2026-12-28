<?php

namespace Tests\Unit;

use App\Models\Company;
use Illuminate\Support\Carbon;
use Tests\Fixtures\Fixtures;
use Tests\TestCase;

/**
 * The money and date rules of a subscription, checked against hand-written numbers
 * (tests/Fixtures/subscription_cases.json). No database. Run:  php artisan test --filter=SubscriptionRulesTest
 */
class SubscriptionRulesTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_monthly_total_is_users_times_price(): void
    {
        foreach (Fixtures::load('subscription_cases')['totals'] as $case) {
            $company = new Company(['max_users' => $case['users'], 'price_per_user' => $case['price']]);

            $this->assertEqualsWithDelta($case['total'], $company->monthlyTotal(), 0.001, "{$case['users']} × {$case['price']}");
        }
    }

    public function test_no_user_limit_means_no_money_can_be_counted(): void
    {
        $company = new Company(['max_users' => null, 'price_per_user' => 150]);

        $this->assertNull($company->userLimit());
        $this->assertSame(0.0, $company->monthlyTotal());
    }

    public function test_lapse_days_left_and_the_warning_follow_the_agreed_dates(): void
    {
        $fx = Fixtures::load('subscription_cases');
        Carbon::setTestNow($fx['today'].' 15:30:00');
        config(['subscription.notify_days_before' => 7]);

        foreach ($fx['days'] as $case) {
            $company = new Company(['subscription_ends_at' => $case['ends']]);

            $this->assertSame($case['lapsed'], $company->hasLapsed(), "lapsed on {$case['ends']}");
            $this->assertSame($case['days_left'], $company->daysUntilExpiry(), "days left on {$case['ends']}");
            $this->assertSame($case['expiring'], $company->isExpiringSoon(), "warning on {$case['ends']}");
        }
    }

    public function test_the_last_day_still_works_even_late_in_the_evening(): void
    {
        Carbon::setTestNow('2026-11-01 23:59:00');

        $this->assertFalse((new Company(['subscription_ends_at' => '2026-11-01']))->hasLapsed());

        Carbon::setTestNow('2026-11-02 00:00:01');
        $this->assertTrue((new Company(['subscription_ends_at' => '2026-11-01']))->hasLapsed());
    }

    public function test_without_an_end_date_nothing_lapses_and_nothing_warns(): void
    {
        $company = new Company;

        $this->assertFalse($company->hasLapsed());
        $this->assertNull($company->daysUntilExpiry());
        $this->assertFalse($company->isExpiringSoon());
    }

    public function test_the_warning_window_follows_the_setting(): void
    {
        Carbon::setTestNow('2026-11-01 09:00:00');
        $company = new Company(['subscription_ends_at' => '2026-11-11']);   // 10 days left

        config(['subscription.notify_days_before' => 7]);
        $this->assertFalse($company->isExpiringSoon());

        config(['subscription.notify_days_before' => 14]);
        $this->assertTrue($company->isExpiringSoon());
    }
}
