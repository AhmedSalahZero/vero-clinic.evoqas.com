<?php

namespace Tests\Unit;

use App\Support\Aging;
use App\Support\AgingMath;
use PHPUnit\Framework\TestCase;

/** Who owes how much and how late, against tests/Fixtures/aging_parties_cases.json. */
class AgingMathTest extends TestCase
{
    public function test_every_party_and_band_matches_the_sheet(): void
    {
        $s = json_decode(file_get_contents(__DIR__.'/../Fixtures/aging_parties_cases.json'), true);
        $r = AgingMath::bands($s['items'], $s['as_of']);

        $this->assertSame(array_keys($s['rows']), array_keys($r['rows']));
        foreach ($s['rows'] as $party => $expected) {
            foreach (Aging::BUCKETS as $b) {
                $this->assertEqualsWithDelta($expected[$b], $r['rows'][$party]['buckets'][$b], 0.001, "$party / $b");
            }
            $this->assertEqualsWithDelta($expected['total'], $r['rows'][$party]['total'], 0.001, $party);
        }
        foreach (Aging::BUCKETS as $b) {
            $this->assertEqualsWithDelta($s['totals'][$b], $r['totals'][$b], 0.001, "total / $b");
        }
        $this->assertEqualsWithDelta($s['total'], $r['total'], 0.001);
    }

    public function test_the_bands_add_up_to_the_total(): void
    {
        $r = AgingMath::bands([['party' => 1, 'due' => '2026-01-01', 'amount' => 10.1], ['party' => 1, 'due' => '2026-11-02', 'amount' => 20.2]], '2026-11-02');
        $this->assertEqualsWithDelta(30.3, array_sum($r['totals']), 0.001);
        $this->assertEqualsWithDelta(30.3, $r['total'], 0.001);
    }

    public function test_nothing_open_gives_nothing(): void
    {
        $r = AgingMath::bands([], '2026-11-02');
        $this->assertSame([], $r['rows']);
        $this->assertEquals(0, $r['total']);
    }
}
