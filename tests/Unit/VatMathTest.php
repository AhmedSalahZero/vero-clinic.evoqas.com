<?php

namespace Tests\Unit;

use App\Support\VatMath;
use PHPUnit\Framework\TestCase;

/** The VAT return against tests/Fixtures/vat_return_cases.json (sales minus purchases, D-10). */
class VatMathTest extends TestCase
{
    private function sheet(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../Fixtures/vat_return_cases.json'), true);
    }

    public function test_each_month_matches_the_sheet(): void
    {
        foreach ($this->sheet()['months'] as $c) {
            $r = VatMath::month($c['output'], $c['input'], $c['brought_forward'], $c['paid']);
            foreach (['net', 'position', 'to_pay', 'carry_forward'] as $k) {
                $this->assertEqualsWithDelta($c[$k], $r[$k], 0.001, $c['why']." / $k");
            }
        }
    }

    public function test_it_is_never_both_to_pay_and_carried_forward(): void
    {
        foreach ($this->sheet()['months'] as $c) {
            $r = VatMath::month($c['output'], $c['input'], $c['brought_forward'], $c['paid']);
            $this->assertTrue($r['to_pay'] == 0.0 || $r['carry_forward'] == 0.0, $c['why']);
        }
    }

    public function test_sales_are_split_into_taxed_and_exempt_after_discounts(): void
    {
        foreach ($this->sheet()['sales'] as $c) {
            $r = VatMath::sales($c['lines']);
            $this->assertEqualsWithDelta($c['taxable'], $r['taxable'], 0.001, $c['why']);
            $this->assertEqualsWithDelta($c['exempt'], $r['exempt'], 0.001, $c['why']);
        }
    }
}
