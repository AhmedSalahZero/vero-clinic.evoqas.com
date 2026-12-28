<?php

namespace Tests\Unit;

use App\Models\Service;
use Tests\Fixtures\Fixtures;
use Tests\TestCase;

/** The margin of a service and its categories, against hand-worked answers. No database. */
class ServiceRulesTest extends TestCase
{
    public function test_the_margin_follows_the_hand_worked_cases(): void
    {
        foreach (Fixtures::load('service_cases')['margins'] as $case) {
            $service = new Service(['price' => $case['price'], 'cost' => $case['cost']]);

            if ($case['margin'] === null) {
                $this->assertNull($service->marginPercent(), "price {$case['price']}, cost ".var_export($case['cost'], true));
            } else {
                $this->assertEqualsWithDelta($case['margin'], $service->marginPercent(), 0.001, "price {$case['price']}, cost {$case['cost']}");
            }
        }
    }

    public function test_the_categories_are_those_of_the_prototype(): void
    {
        $this->assertSame(Fixtures::load('service_cases')['categories'], Service::CATEGORIES);
    }

    public function test_every_category_has_a_name_in_both_languages(): void
    {
        foreach (Service::CATEGORIES as $category) {
            foreach (['en', 'ar'] as $lang) {
                $key = "ui.sv_cat_{$category}";
                $this->assertNotSame($key, __($key, [], $lang), "{$category} in {$lang}");
            }
            $this->assertNotSame(__("ui.sv_cat_{$category}", [], 'en'), __("ui.sv_cat_{$category}", [], 'ar'), "{$category}: Arabic must differ from English");
        }
    }

    public function test_a_service_is_never_deleted_only_switched_off(): void
    {
        $this->assertTrue((new Service)->forceFill(['is_active' => true])->is_active);
        $this->assertFalse(in_array(\Illuminate\Database\Eloquent\SoftDeletes::class, class_uses_recursive(Service::class), true), 'services are switched off, not soft-deleted');
    }
}
