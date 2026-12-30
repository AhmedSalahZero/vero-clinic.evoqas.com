<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Invoice;
use App\Models\Investigation;
use App\Models\Service;
use App\Models\Visit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\BillsPatients;
use Tests\Concerns\MakesInvestigations;
use Tests\TestCase;

/** A finished visit is opened again and changed: whatever the desk does with its bills, every service is billed once. A consultation is 450, a dressing 120. */
class ReopenedVisitBillsTest extends TestCase
{
    use BillsPatients, MakesInvestigations, RefreshDatabase;

    private Visit $visit;

    private Invoice $bill;

    private Service $consult;

    private Service $dressing;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBilling();
        $this->consult  = $this->service(450);
        $this->dressing = $this->service(120, 'proc');
        $this->signIn(UserRole::Owner);
        $this->visit = $this->openVisit($this->makeUser(UserRole::Doctor, $this->company));
    }

    protected function tearDown(): void
    {
        $this->stopBilling();
        parent::tearDown();
    }

    private function press(string $url, array $form = [])
    {
        Cache::flush();

        return $this->post($url, $form)->assertSessionHasNoErrors();
    }

    /** What the visit lists: consultations and dressings. */
    private function lists(int $consultations, int $dressings): void
    {
        $items = array_filter([['service_id' => $this->consult->id, 'quantity' => $consultations], ['service_id' => $this->dressing->id, 'quantity' => $dressings]], fn ($i) => $i['quantity'] > 0);
        $this->putJson("/visits/{$this->visit->id}/services", ['items' => array_values($items)])->assertOk();
    }

    private function finish()
    {
        return $this->press("/visits/{$this->visit->id}/finish");
    }

    private function reopen(): void
    {
        $this->press("/visits/{$this->visit->id}/reopen");
    }

    private function billed(int $consultations, int $dressings, bool $issued): void
    {
        $this->lists($consultations, $dressings);
        $this->finish();
        $this->bill = Invoice::query()->firstOrFail();
        $issued && $this->press("/invoices/{$this->bill->id}/issue");
    }

    private function totals(): array
    {
        return Invoice::query()->where('status', '!=', 'cancelled')->orderBy('id')->get()->map(fn (Invoice $i) => (float) $i->total)->all();
    }

    private function added(): void
    {
        $this->billed(1, 0, true);
        $this->reopen();
        $this->lists(1, 2);
        $this->finish();
        $this->assertSame([450.0, 240.0], $this->totals());
    }

    public function test_the_visits_own_bill_made_again_leaves_out_what_was_added_later(): void
    {
        $this->added();

        $this->press("/invoices/{$this->bill->id}/draft");
        $this->press("/invoices/{$this->bill->id}/refresh");

        $this->assertSame([450.0, 240.0], $this->totals());
    }

    public function test_a_new_bill_after_the_first_was_cancelled_leaves_out_what_was_added_later(): void
    {
        $this->added();
        $this->press('/invoices/'.Invoice::query()->max('id').'/issue');
        $this->press("/invoices/{$this->bill->id}/cancel", ['reason' => 'Wrong doctor']);

        $this->reopen();
        $this->finish();

        $this->assertSame([240.0, 450.0], $this->totals());
    }

    public function test_what_was_added_stays_billed_once_when_its_bill_is_corrected_in_a_later_month(): void
    {
        $this->added();
        $later = Invoice::query()->latest('id')->firstOrFail();
        $this->press("/invoices/{$later->id}/issue");
        \Illuminate\Support\Carbon::setTestNow('2026-12-03 10:00:00');
        $this->press("/invoices/{$later->id}/draft");
        $this->press("/invoices/{$this->bill->id}/draft");
        $this->press('/invoices/'.Invoice::query()->where('visit_id', $this->visit->id)->max('id').'/refresh');

        $this->assertSame([240.0, 450.0], $this->totals());
    }

    public function test_what_the_desk_refreshed_and_issued_meanwhile_is_not_billed_again(): void
    {
        $this->billed(1, 0, false);
        $this->reopen();
        $this->lists(1, 2);
        $this->press("/invoices/{$this->bill->id}/refresh");
        $this->press("/invoices/{$this->bill->id}/issue");
        $this->finish();

        $this->assertSame([690.0], $this->totals());
    }

    public function test_what_the_desk_refreshed_meanwhile_is_not_taken_off_again(): void
    {
        $this->billed(1, 3, false);
        $this->reopen();
        $this->lists(1, 2);
        $this->press("/invoices/{$this->bill->id}/refresh");
        $this->finish();

        $this->assertSame([690.0], $this->totals());
    }

    public function test_what_was_added_by_mistake_goes_with_its_draft_and_nobody_is_sent_for_a_credit_note(): void
    {
        $this->added();
        $this->reopen();
        $this->lists(1, 0);
        $this->finish()->assertSessionMissing('warning');

        $this->assertSame([450.0], $this->totals());
    }

    public function test_a_credited_service_taken_off_the_visit_asks_for_no_second_credit_note(): void
    {
        $this->billed(1, 1, true);
        $line = $this->bill->lines()->where('service_id', $this->dressing->id)->firstOrFail();
        $this->openShift();
        $this->press("/invoices/{$this->bill->id}/credit-notes", ['lines' => [['invoice_line_id' => $line->id, 'quantity' => 1]], 'reason' => 'Not given', 'settlement' => 'credit']);
        $this->reopen();
        $this->lists(1, 0);
        $this->finish()->assertSessionMissing('warning');
    }

    public function test_a_test_typed_and_ordered_and_taken_off_before_it_started_asks_for_no_credit_note(): void
    {
        $this->billed(1, 0, true);
        $cbc = $this->labTest();
        $this->reopen();
        $this->putJson("/visits/{$this->visit->id}/orders", ['service_ids' => [$cbc->id]])->assertOk();
        $this->putJson("/visits/{$this->visit->id}/services", ['items' => [['service_id' => $this->consult->id, 'quantity' => 1], ['service_id' => $cbc->id, 'quantity' => 1]]])->assertOk();
        $this->finish();
        $this->assertSame([450.0], $this->totals());

        $this->reopen();
        $this->putJson("/visits/{$this->visit->id}/orders", ['service_ids' => []])->assertOk();
        $this->lists(1, 0);
        $this->finish()->assertSessionMissing('warning');
        $this->assertSame([450.0], $this->totals());
    }

    public function test_a_test_started_later_joins_the_draft_of_what_was_added_and_is_not_counted_twice(): void
    {
        $this->added();
        $cbc = $this->labTest();
        $this->reopen();
        $this->putJson("/visits/{$this->visit->id}/orders", ['service_ids' => [$cbc->id]])->assertOk();
        $owner = auth()->user();
        $this->actingAs($this->makeUser(UserRole::LabTech, $this->company));
        $this->press('/investigations/'.Investigation::query()->firstOrFail()->id.'/start');
        $this->actingAs($owner);
        $this->finish();
        $this->assertSame([450.0, 420.0], $this->totals());

        $this->press("/invoices/{$this->bill->id}/draft");
        $this->press("/invoices/{$this->bill->id}/refresh");
        $this->assertSame([450.0, 420.0], $this->totals());
    }

    public function test_what_was_added_does_not_join_the_desks_draft_of_another_doctor(): void
    {
        $this->billed(1, 0, true);
        $this->press('/invoices', ['patient_id' => $this->visit->patient_id]);
        $desk = Invoice::query()->latest('id')->firstOrFail();
        $this->putJson("/invoices/{$desk->id}", ['lines' => [['service_id' => $this->service(1000)->id, 'quantity' => 1]], 'discount_type' => 'percent', 'discount_value' => 50, 'discount_reason' => 'Friend'])->assertOk();
        $this->reopen();
        $this->lists(1, 2);
        $this->finish();

        $this->assertSame([450.0, 500.0, 240.0], $this->totals());
        $this->assertSame($this->visit->doctor_id, Invoice::query()->latest('id')->firstOrFail()->doctor_id);
    }

    /** The desk presses "refresh from the visit" while the doctor is still changing it: 3 dressings, then 1, then 3 again; or none, 2, none. */
    public function test_a_refresh_while_the_visit_is_open_does_not_lose_what_the_doctor_changes_after_it(): void
    {
        foreach ([[3, 1, 3, 810.0], [0, 2, 0, 450.0]] as [$first, $meanwhile, $last, $total]) {
            $this->billed(1, $first, false);
            $this->reopen();
            $this->lists(1, $meanwhile);
            $this->press("/invoices/{$this->bill->id}/refresh");
            $this->lists(1, $last);
            $this->finish()->assertSessionMissing('warning');
            $this->assertSame([$total], $this->totals());
            $this->press("/invoices/{$this->bill->id}/issue");
            $this->press("/invoices/{$this->bill->id}/cancel", ['reason' => 'Next case']);
            $this->visit = $this->openVisit($this->visit->doctor);
            $this->bill->delete();
        }
    }

    public function test_a_service_refreshed_onto_the_bill_issued_and_then_taken_off_asks_for_a_credit_note(): void
    {
        $this->billed(1, 0, false);
        $this->reopen();
        $this->lists(1, 2);
        $this->press("/invoices/{$this->bill->id}/refresh");
        $this->press("/invoices/{$this->bill->id}/issue");
        $this->lists(1, 0);

        $this->finish()->assertSessionHas('warning');
    }

    /** Two dressings wait on the later draft. The doctor takes them off, and the desk refreshes the visit's own bill before he finishes. */
    public function test_a_refresh_of_the_first_bill_does_not_hide_what_was_taken_off_a_later_one(): void
    {
        $this->added();
        $this->press("/invoices/{$this->bill->id}/draft");
        $this->reopen();
        $this->lists(1, 0);
        $this->press("/invoices/{$this->bill->id}/refresh");
        $this->finish();

        $this->assertSame([450.0], $this->totals());
    }

    /** Typed by the doctor and billed, then ordered because the laboratory needs an order. */
    public function test_a_typed_test_ordered_later_is_billed_once_whichever_bill_it_is_on(): void
    {
        $this->assertSame(1, $this->typedThenOrdered(1, true, false));
        $this->assertSame(1, $this->typedThenOrdered(1, false, true));
        $this->assertSame(1, $this->typedThenOrdered(1, false, false));
    }

    public function test_two_of_a_test_typed_and_one_ordered_with_them_are_billed_as_two(): void
    {
        $cbc = $this->labTest();
        foreach ([true, false] as $issued) {
            $this->visit = $this->openVisit($this->visit->doctor);
            $this->lists(1, 0);
            $this->finish();
            $issued && $this->press('/invoices/'.Invoice::query()->max('id').'/issue');
            $this->reopen();
            $this->typeTest($cbc, 2);
            $this->putJson("/visits/{$this->visit->id}/orders", ['service_ids' => [$cbc->id]])->assertOk();
            $this->finish();
            $this->startTest();
            $this->assertSame(2, $this->billedTests($cbc));
        }
    }

    private function typeTest(Service $test, int $quantity): void
    {
        $this->putJson("/visits/{$this->visit->id}/services", ['items' => [['service_id' => $this->consult->id, 'quantity' => 1], ['service_id' => $test->id, 'quantity' => $quantity]]])->assertOk();
    }

    private function startTest(): void
    {
        $owner = auth()->user();
        $this->actingAs($this->makeUser(UserRole::LabTech, $this->company));
        $this->press('/investigations/'.Investigation::query()->latest('id')->firstOrFail()->id.'/start');
        $this->actingAs($owner);
    }

    private function billedTests(Service $test): int
    {
        $bills = Invoice::query()->where('status', '!=', 'cancelled')->where(fn ($q) => $q->where('visit_id', $this->visit->id)->orWhere('later_visit_id', $this->visit->id))->pluck('id');

        return (int) \App\Models\InvoiceLine::query()->whereIn('invoice_id', $bills)->where('service_id', $test->id)->sum('quantity');
    }

    private function typedThenOrdered(int $quantity, bool $laterIssued, bool $nextDay): int
    {
        \Illuminate\Support\Carbon::setTestNow('2026-11-02 10:00:00');
        $test        = $this->labTest();
        $this->visit = $this->openVisit($this->visit->doctor);
        $this->lists(1, 0);
        $this->finish();
        $this->press('/invoices/'.Invoice::query()->max('id').'/issue');
        $this->reopen();
        $this->typeTest($test, $quantity);
        $this->finish();
        $laterIssued && $this->press('/invoices/'.Invoice::query()->max('id').'/issue');
        $nextDay && \Illuminate\Support\Carbon::setTestNow('2026-11-03 10:00:00');
        $this->reopen();
        $this->putJson("/visits/{$this->visit->id}/orders", ['service_ids' => [$test->id]])->assertOk();
        $this->finish();
        $this->startTest();

        $count = Invoice::query()->where('patient_id', $this->visit->patient_id)->where('status', '!=', 'cancelled')->get()->sum(fn (Invoice $i) => $i->lines()->where('service_id', $test->id)->sum('quantity'));

        return (int) $count;
    }

    public function test_the_same_service_on_two_lines_of_the_draft_is_taken_off_both(): void
    {
        $this->billed(1, 2, false);
        $draft = fn (int ...$dressings) => $this->putJson("/invoices/{$this->bill->id}", ['lines' => [['service_id' => $this->consult->id, 'quantity' => 1], ...array_map(fn ($q) => ['service_id' => $this->dressing->id, 'quantity' => $q], $dressings)],
            'discount_type' => 'percent', 'discount_value' => 0])->assertOk();
        $draft(1, 1);
        $this->reopen();
        $this->lists(1, 0);
        $this->finish();

        $this->assertSame([450.0], $this->totals());
    }

    /** Insured in November, paying cash from December: his November invoice corrected in December is still the insurer's. */
    public function test_the_copy_of_a_corrected_invoice_keeps_who_pays(): void
    {
        $patient     = $this->insuredPatient($this->insurer());
        $this->visit = $this->openVisit($this->visit->doctor, $patient);
        $this->lists(1, 0);
        $this->finish();
        $this->press('/invoices/'.Invoice::query()->max('id').'/issue');
        \App\Models\PatientPayer::query()->where('patient_id', $patient->id)->update(['ends_on' => '2026-11-30']);
        \App\Models\PatientPayer::create(['company_id' => $this->company->id, 'patient_id' => $patient->id, 'payer_type' => 'cash', 'starts_on' => '2026-12-01']);
        \Illuminate\Support\Carbon::setTestNow('2026-12-03 10:00:00');
        $this->press('/invoices/'.Invoice::query()->max('id').'/draft');
        $copy   = Invoice::query()->latest('id')->firstOrFail();
        $shares = fn () => [(float) $copy->refresh()->insurer_share, (float) $copy->patient_share];
        $this->assertSame([360.0, 90.0], $shares());

        $this->press("/invoices/{$copy->id}/refresh");
        $this->assertSame([360.0, 90.0], $shares());
        $this->putJson("/invoices/{$copy->id}", ['lines' => [['service_id' => $this->consult->id, 'quantity' => 1]], 'discount_type' => 'percent', 'discount_value' => 0, 'invoice_date' => '2026-12-02'])->assertOk();
        $this->assertSame([360.0, 90.0], $shares());
    }

    public function test_a_visit_is_not_finished_when_its_bill_could_not_be_changed(): void
    {
        $this->billed(1, 0, true);
        $this->reopen();
        $this->lists(1, 2);
        Invoice::creating(fn () => throw new \RuntimeException('no room'));
        Cache::flush();
        $this->post("/visits/{$this->visit->id}/finish")->assertStatus(500);
        Invoice::flushEventListeners();
        Invoice::clearBootedModels();

        $this->assertSame('open', $this->visit->fresh()->status);
        $this->assertNotNull($this->visit->fresh()->reopened_services);
    }
}
