<?php

namespace Tests\Unit;

use App\Support\QueueFlow;
use Tests\Fixtures\Fixtures;
use Tests\TestCase;

/** The path through the clinic against hand-written answers (tests/Fixtures/queue_flow.json). No database. */
class QueueFlowTest extends TestCase
{
    public function test_the_stages_run_in_the_agreed_order(): void
    {
        $this->assertSame(['waiting', 'vitals', 'inconsult', 'billing', 'done'], QueueFlow::STAGES);
    }

    public function test_each_stage_leads_to_the_next_one_and_done_leads_nowhere(): void
    {
        foreach (Fixtures::load('queue_flow')['next'] as [$from, $to]) {
            $this->assertSame($to, QueueFlow::next($from), "{$from} →");
        }
        $this->assertNull(QueueFlow::next('nonsense'));
    }

    public function test_the_appointment_follows_the_patient(): void
    {
        foreach (Fixtures::load('queue_flow')['appointment_status'] as [$stage, $appointment]) {
            $this->assertSame($appointment, QueueFlow::appointmentStatus($stage), $stage);
        }
        $this->assertSame('booked', QueueFlow::appointmentStatus('left'), 'someone removed from the queue is not "arrived" any more');
    }

    public function test_minutes_waited_and_the_red_line_follow_the_hand_worked_cases(): void
    {
        foreach (Fixtures::load('queue_flow')['waits'] as $case) {
            $minutes = QueueFlow::waitMinutes($case['arrived'], $case['now']);

            $this->assertSame($case['minutes'], $minutes, $case['arrived'].' → '.$case['now']);
            $this->assertSame($case['long'], QueueFlow::isLong($minutes), ($case['why'] ?? 'long or not').' ('.$minutes.' min)');
        }
    }

    public function test_the_long_wait_limit_is_twenty_minutes(): void
    {
        $this->assertSame(20, QueueFlow::LONG_WAIT);
        $this->assertFalse(QueueFlow::isLong(20));
        $this->assertTrue(QueueFlow::isLong(21));
    }
}
