<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Investigation;
use App\Models\Invoice;
use App\Models\InvestigationResult;
use App\Models\Service;
use App\Models\ServiceResultField;
use App\Models\SupplierBill;
use App\Models\VisitOrder;
use App\Models\VisitService;
use App\Services\PayablesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BillsPatients;
use Tests\Concerns\MakesInvestigations;
use Tests\TestCase;

/** Phase 7, step 1 — laboratory and radiology. "Now" is Monday 2 Nov 2026, 10:00. */
class InvestigationsTest extends TestCase
{
    use RefreshDatabase, BillsPatients, MakesInvestigations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBilling();
        PayablesService::ensureCategories($this->company->id);
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        $this->stopBilling();
        parent::tearDown();
    }

    // ── the doctor's order becomes a request and a charge ───────────────

    public function test_an_order_in_the_visit_becomes_a_numbered_request_and_nothing_is_charged(): void
    {
        $doctor = $this->signIn(UserRole::Doctor);
        $visit  = $this->openVisit($doctor);
        $cbc    = $this->labTest();
        $xray   = $this->scanService();

        $this->putJson("/visits/{$visit->id}/orders", ['service_ids' => [$cbc->id, $xray->id]])->assertOk()->assertJsonPath('count', 2)->assertJsonCount(0, 'services');

        $this->assertSame(['LAB-2026-11-00001', 'RAD-2026-11-00001'], Investigation::query()->orderBy('id')->pluck('number')->all());
        $this->assertSame(['requested', 'requested'], Investigation::query()->pluck('status')->all());
        $this->assertSame([$visit->patient_id], Investigation::query()->pluck('patient_id')->unique()->values()->all());
        $this->assertSame($doctor->id, Investigation::query()->first()->ordered_by);
        $this->assertSame(0, VisitService::query()->where('visit_id', $visit->id)->count(), 'ordering a test never puts it on the bill');
        $this->assertNull(Investigation::query()->first()->charged_at);
    }

    public function test_the_lab_request_copies_the_values_of_the_test_and_a_scan_has_none(): void
    {
        $doctor = $this->signIn(UserRole::Doctor);
        $visit  = $this->openVisit($doctor);
        $cbc = $this->labTest(); $xray = $this->scanService(); $plain = $this->labTest('Pregnancy test', false);

        $this->putJson("/visits/{$visit->id}/orders", ['service_ids' => [$cbc->id, $xray->id, $plain->id]])->assertOk();

        $lab = Investigation::query()->where('service_id', $cbc->id)->first();
        $this->assertSame(['Hemoglobin', 'WBC'], $lab->results()->pluck('name')->all());
        $this->assertEquals([12, 4], $lab->results()->pluck('ref_low')->all());
        $this->assertSame(0, InvestigationResult::query()->where('investigation_id', Investigation::query()->where('service_id', $xray->id)->value('id'))->count());
        $this->assertSame(['Pregnancy test'], Investigation::query()->where('service_id', $plain->id)->first()->results()->pluck('name')->all(), 'a test with no values gets one result box');
    }

    public function test_taking_the_order_off_before_the_lab_starts_removes_the_request(): void
    {
        $doctor = $this->signIn(UserRole::Doctor);
        $visit  = $this->openVisit($doctor);
        $cbc = $this->labTest(); $xray = $this->scanService();

        $this->putJson("/visits/{$visit->id}/orders", ['service_ids' => [$cbc->id, $xray->id]])->assertOk();
        $this->putJson("/visits/{$visit->id}/orders", ['service_ids' => [$xray->id]])->assertOk()->assertJsonPath('count', 1);
        $this->assertSame(['RAD-2026-11-00001'], Investigation::query()->pluck('number')->all());

        $this->putJson("/visits/{$visit->id}/orders", ['service_ids' => []])->assertOk()->assertJsonPath('count', 0);
        $this->assertSame(0, Investigation::query()->count());
        $this->assertSame(0, VisitService::query()->where('visit_id', $visit->id)->count());
    }

    public function test_a_request_the_lab_has_started_cannot_be_taken_off_the_visit_and_stays_charged(): void
    {
        $doctor = $this->signIn(UserRole::Doctor);
        $visit  = $this->openVisit($doctor);
        $cbc = $this->labTest();

        $this->putJson("/visits/{$visit->id}/orders", ['service_ids' => [$cbc->id]])->assertOk();
        $this->startAs(UserRole::LabTech, Investigation::query()->firstOrFail());
        $this->actingAs($doctor);

        $this->putJson("/visits/{$visit->id}/orders", ['service_ids' => []])->assertStatus(422)->assertJsonValidationErrors('service_ids');
        $this->assertSame(1, Investigation::query()->count());
        $this->assertSame(1, VisitOrder::query()->count());
        $this->assertSame(1, VisitService::query()->where('visit_id', $visit->id)->count(), 'the charge stays too');
    }

    public function test_a_test_the_doctor_already_added_to_the_bill_is_not_charged_twice(): void
    {
        $doctor = $this->signIn(UserRole::Doctor);
        $visit  = $this->openVisit($doctor);
        $cbc = $this->labTest();

        $this->putJson("/visits/{$visit->id}/services", ['items' => [['service_id' => $cbc->id, 'quantity' => 1]]])->assertOk();
        $this->putJson("/visits/{$visit->id}/orders", ['service_ids' => [$cbc->id]])->assertOk();
        $this->startAs(UserRole::LabTech, Investigation::query()->firstOrFail());

        $this->assertSame(1, VisitService::query()->where('visit_id', $visit->id)->count());
        $this->assertNotNull(Investigation::query()->first()->charged_at, 'it counts as charged: it is on the bill already');
    }

    public function test_a_screen_that_was_open_before_the_charge_cannot_take_the_charge_off(): void
    {
        $doctor = $this->signIn(UserRole::Doctor);
        $visit  = $this->openVisit($doctor);
        $cbc = $this->labTest(); $consult = $this->service(450);

        $this->putJson("/visits/{$visit->id}/orders", ['service_ids' => [$cbc->id]])->assertOk();
        $this->startAs(UserRole::LabTech, Investigation::query()->firstOrFail());     // the lab charges it while the doctor's screen is still open
        $this->actingAs($doctor);

        // the doctor's old screen saves its list, which never had the test
        $this->putJson("/visits/{$visit->id}/services", ['items' => [['service_id' => $consult->id, 'quantity' => 1]]])->assertOk()->assertJsonCount(2, 'services');
        $this->assertEqualsCanonicalizing([$consult->id, $cbc->id], VisitService::query()->where('visit_id', $visit->id)->pluck('service_id')->all());
        $this->assertNotNull(VisitService::query()->where('service_id', $cbc->id)->value('visit_order_id'));
    }

    public function test_an_order_saved_before_this_phase_gets_its_request_on_the_next_save(): void
    {
        $doctor = $this->signIn(UserRole::Doctor);
        $visit  = $this->openVisit($doctor);
        $cbc = $this->labTest();
        VisitOrder::create(['company_id' => $this->company->id, 'visit_id' => $visit->id, 'service_id' => $cbc->id, 'kind' => 'lab', 'name' => 'CBC']);

        $this->putJson("/visits/{$visit->id}/orders", ['service_ids' => [$cbc->id]])->assertOk();

        $this->assertSame(1, Investigation::query()->count());
        $this->assertSame(1, VisitOrder::query()->count());
    }

    public function test_the_visit_screen_shows_how_far_each_ordered_test_has_got(): void
    {
        $doctor = $this->signIn(UserRole::Doctor);
        $visit  = $this->openVisit($doctor);
        $cbc = $this->labTest();
        $this->putJson("/visits/{$visit->id}/orders", ['service_ids' => [$cbc->id]])->assertOk();
        Investigation::query()->update(['status' => 'sample']);

        $this->get("/visits/{$visit->id}")->assertInertia(fn (Assert $p) => $p->component('Visits/Show')
            ->where('orders.0.status', 'sample')->where('orders.0.locked', true)->where('orders.0.can_open', true)->where('orders.0.number', 'LAB-2026-11-00001'));
    }

    public function test_a_finished_visit_cannot_change_its_orders(): void
    {
        $doctor = $this->signIn(UserRole::Doctor);
        $visit  = $this->openVisit($doctor);
        $visit->update(['status' => 'finished']);

        $this->putJson("/visits/{$visit->id}/orders", ['service_ids' => []])->assertStatus(422);
    }

    // ── charged when the sample is taken / the scan is done ─────────────

    /** Someone with this role marks the request as started (sample taken / scan done) — and we go back to the person who was signed in. */
    private function startAs(UserRole $role, Investigation $inv): void
    {
        $before = auth()->user();
        $this->again();
        $this->actingAs($this->makeUser($role, $this->company))->post("/investigations/{$inv->id}/start")->assertSessionHasNoErrors();
        if ($before) {
            $this->actingAs($before);
        }
    }

    public function test_the_test_goes_on_the_bill_when_the_sample_is_taken_and_not_before(): void
    {
        $doctor = $this->signIn(UserRole::Doctor);
        $visit  = $this->openVisit($doctor);
        $cbc = $this->labTest(); $xray = $this->scanService();
        $this->putJson("/visits/{$visit->id}/orders", ['service_ids' => [$cbc->id, $xray->id]])->assertOk();

        $this->assertSame(0, VisitService::query()->count());

        $this->startAs(UserRole::Nurse, Investigation::query()->where('kind', 'lab')->firstOrFail());
        $this->assertSame([$cbc->id], VisitService::query()->where('visit_id', $visit->id)->pluck('service_id')->all());
        $line = VisitService::query()->firstOrFail();
        $this->assertEqualsWithDelta(180, (float) $line->unit_price, 0.001);
        $this->assertNotNull(Investigation::query()->where('kind', 'lab')->first()->charged_at);
        $this->assertNull(Investigation::query()->where('kind', 'rad')->first()->charged_at, 'the scan has not been done');

        $this->startAs(UserRole::LabTech, Investigation::query()->where('kind', 'rad')->firstOrFail());
        $this->assertEqualsCanonicalizing([$cbc->id, $xray->id], VisitService::query()->pluck('service_id')->all());
    }

    public function test_a_test_never_started_is_never_charged(): void
    {
        $doctor = $this->signIn(UserRole::Doctor);
        $visit  = $this->openVisit($doctor);
        $cbc = $this->labTest();
        $this->putJson("/visits/{$visit->id}/orders", ['service_ids' => [$cbc->id]])->assertOk();
        $visit->update(['status' => 'finished']);

        $this->assertNull(\App\Services\InvoiceBuilder::forVisit($visit->refresh(), $doctor), 'nothing to bill: the visit has no charged service');
        $this->assertSame(0, Invoice::query()->count());
    }

    public function test_when_the_visit_is_finished_later_the_bill_made_from_it_includes_the_test(): void
    {
        $doctor = $this->signIn(UserRole::Doctor);
        $visit  = $this->openVisit($doctor);
        $cbc = $this->labTest();
        $this->putJson("/visits/{$visit->id}/orders", ['service_ids' => [$cbc->id]])->assertOk();
        $this->startAs(UserRole::LabTech, Investigation::query()->firstOrFail());

        $visit->update(['status' => 'finished']);
        $invoice = \App\Services\InvoiceBuilder::forVisit($visit->refresh(), $doctor);

        $this->assertNotNull($invoice);
        $this->assertSame([$cbc->id], $invoice->lines()->pluck('service_id')->all());
        $this->assertSame('draft', $invoice->status);
    }

    public function test_a_test_done_after_the_visit_was_finished_is_added_to_the_draft_bill(): void
    {
        $doctor = $this->signIn(UserRole::Doctor);
        $visit  = $this->openVisit($doctor);
        $cbc = $this->labTest(); $consult = $this->service(450);
        $this->putJson("/visits/{$visit->id}/orders", ['service_ids' => [$cbc->id]])->assertOk();
        $this->putJson("/visits/{$visit->id}/services", ['items' => [['service_id' => $consult->id, 'quantity' => 1]]])->assertOk();
        $visit->update(['status' => 'finished']);
        $draft = \App\Services\InvoiceBuilder::forVisit($visit->refresh(), $doctor);
        $this->assertSame([$consult->id], $draft->lines()->pluck('service_id')->all());

        $this->startAs(UserRole::LabTech, Investigation::query()->firstOrFail());

        $draft->refresh();
        $this->assertEqualsCanonicalizing([$consult->id, $cbc->id], $draft->lines()->pluck('service_id')->all());
        $this->assertEqualsWithDelta(630, (float) $draft->total, 0.01);
        $this->assertSame(1, Invoice::query()->count());
        $this->assertSame($draft->id, Investigation::query()->first()->invoice_id);
    }

    public function test_when_the_visits_bill_is_already_issued_it_is_left_alone_and_a_new_draft_is_made(): void
    {
        $doctor  = $this->makeUser(UserRole::Doctor, $this->company);
        $patient = $this->patient();
        $cbc = $this->labTest(); $consult = $this->service(450);
        $visit = $this->openVisit($doctor, $patient);
        $this->actingAs($doctor)->putJson("/visits/{$visit->id}/orders", ['service_ids' => [$cbc->id]])->assertOk();

        $this->signIn(UserRole::Owner);
        $issued = $this->issuedInvoice([[$consult, 1]], [], $patient);
        $issued->update(['visit_id' => $visit->id]);
        $visit->update(['status' => 'finished']);
        $totalBefore = (float) $issued->refresh()->total;

        $this->startAs(UserRole::LabTech, Investigation::query()->firstOrFail());

        $issued->refresh();
        $this->assertSame('issued', $issued->status);
        $this->assertEqualsWithDelta($totalBefore, (float) $issued->total, 0.001);
        $this->assertSame(1, $issued->lines()->count(), 'the issued bill is never changed behind the cashier');

        $new = Invoice::query()->where('id', '!=', $issued->id)->firstOrFail();
        $this->assertSame('draft', $new->status);
        $this->assertSame($patient->id, $new->patient_id);
        $this->assertSame([$cbc->id], $new->lines()->pluck('service_id')->all());
        $this->assertSame($new->id, Investigation::query()->first()->invoice_id);
    }

    /** The doctor opens the visit again and orders a test: finishing it again makes no second bill, so the test goes on a bill by itself. */
    #[\PHPUnit\Framework\Attributes\DataProvider('billsOfAReopenedVisit')]
    public function test_a_test_ordered_after_the_visit_was_opened_again_is_billed(bool $issued): void
    {
        $owner = $this->signIn(UserRole::Owner);
        $visit = $this->openVisit($this->makeUser(UserRole::Doctor, $this->company));
        $cbc = $this->labTest(); $consult = $this->service(450);
        $this->putJson("/visits/{$visit->id}/services", ['items' => [['service_id' => $consult->id, 'quantity' => 1]]])->assertOk();
        $this->again();
        $visit->update(['status' => 'finished']);
        $bill = \App\Services\InvoiceBuilder::forVisit($visit->refresh(), $owner);
        if ($issued) {
            $this->post("/invoices/{$bill->id}/issue")->assertSessionHasNoErrors();
        }

        $this->again();
        $this->post("/visits/{$visit->id}/reopen")->assertSessionHasNoErrors();
        $this->putJson("/visits/{$visit->id}/orders", ['service_ids' => [$cbc->id]])->assertOk();
        $this->startAs(UserRole::LabTech, Investigation::query()->firstOrFail());

        $this->assertSame($issued ? [450.0, 180.0] : [630.0], Invoice::query()->orderBy('id')->get()->map(fn ($i) => (float) $i->total)->all());
        $this->assertSame(Invoice::query()->max('id'), Investigation::query()->first()->invoice_id);
    }

    /** Ordered and also typed under Services: the bill was made before that line, so the line in the visit's list does not mean it is on the bill. */
    #[\PHPUnit\Framework\Attributes\DataProvider('billsOfAReopenedVisit')]
    public function test_a_test_also_typed_by_the_doctor_after_the_visit_was_opened_again_is_billed_once(bool $issued): void
    {
        [$visit, $bill, $cbc, $consult] = $this->billedVisit($issued);
        $this->post("/visits/{$visit->id}/reopen")->assertSessionHasNoErrors();
        $this->putJson("/visits/{$visit->id}/orders", ['service_ids' => [$cbc->id]])->assertOk();
        $this->putJson("/visits/{$visit->id}/services", ['items' => [['service_id' => $consult->id, 'quantity' => 1], ['service_id' => $cbc->id, 'quantity' => 1]]])->assertOk();
        $this->startAs(UserRole::LabTech, Investigation::query()->firstOrFail());

        $this->assertSame($issued ? [450.0, 180.0] : [630.0], $this->billTotals());
        $this->assertSame(Invoice::query()->max('id'), Investigation::query()->first()->invoice_id);
    }

    /** A dressing added after the bill was made used to be on no bill, and nobody was told. */
    #[\PHPUnit\Framework\Attributes\DataProvider('billsOfAReopenedVisit')]
    public function test_a_service_added_after_the_visit_was_opened_again_is_billed_when_it_is_finished(bool $issued): void
    {
        [$visit, $bill, , $consult] = $this->billedVisit($issued);
        $dressing = $this->service(120, 'proc');
        $services = fn (array $items) => $this->putJson("/visits/{$visit->id}/services", ['items' => collect($items)->map(fn ($i) => ['service_id' => $i[0]->id, 'quantity' => $i[1]])->all()])->assertOk();
        $finish   = function () use ($visit) {
            $this->again();

            return $this->post("/visits/{$visit->id}/finish")->assertSessionHasNoErrors();
        };
        $reopen = function () use ($visit) {
            $this->again();
            $this->post("/visits/{$visit->id}/reopen")->assertSessionHasNoErrors();
        };

        $reopen();
        $services([[$consult, 1], [$dressing, 2]]);
        $finish();
        $this->assertSame($issued ? [450.0, 240.0] : [690.0], $this->billTotals());

        // opened and finished with nothing changed: nothing more is billed
        $reopen();
        $finish();
        $this->assertSame($issued ? [450.0, 240.0] : [690.0], $this->billTotals());

        // the consultation is taken off: the draft follows, an issued bill does not and the person is told
        $reopen();
        $services([[$dressing, 2]]);
        $said = $finish();
        $this->assertSame($issued ? [450.0, 240.0] : [240.0], $this->billTotals());
        $issued ? $said->assertSessionHas('warning', __('ui.vs_bill_has_more')) : $said->assertSessionMissing('warning');
    }

    /** The bill was cancelled: finishing makes a whole new one from the visit, and nothing is taken off it a second time. */
    public function test_a_bill_made_again_when_a_reopened_visit_is_finished_has_what_the_visit_lists(): void
    {
        [$visit, $bill] = $this->billedVisit(true);
        $dressing = $this->service(120, 'proc');
        $visit->update(['status' => 'open']);
        $this->putJson("/visits/{$visit->id}/services", ['items' => [['service_id' => $dressing->id, 'quantity' => 2]]])->assertOk();
        $visit->update(['status' => 'finished']);
        $this->post("/invoices/{$bill->id}/cancel", ['reason' => 'Wrong'])->assertSessionHasNoErrors();
        $this->again();
        $this->post("/visits/{$visit->id}/reopen")->assertSessionHasNoErrors();
        $this->putJson("/visits/{$visit->id}/services", ['items' => [['service_id' => $dressing->id, 'quantity' => 1]]])->assertOk();
        $this->again();
        $this->post("/visits/{$visit->id}/finish")->assertSessionHasNoErrors();

        $new = Invoice::query()->where('visit_id', $visit->id)->where('status', 'draft')->firstOrFail();
        $this->assertEqualsWithDelta(120, (float) $new->total, 0.01);
        $this->assertNull($visit->fresh()->reopened_services);
    }

    /** Typed on the visit and ordered, and the visit is finished before the lab starts: it is billed when the lab starts, once. */
    #[\PHPUnit\Framework\Attributes\DataProvider('billsOfAReopenedVisit')]
    public function test_a_test_typed_and_ordered_on_a_reopened_visit_is_billed_once_when_the_lab_starts_later(bool $issued): void
    {
        [$visit, , $cbc, $consult] = $this->billedVisit($issued);
        $this->again();
        $this->post("/visits/{$visit->id}/reopen")->assertSessionHasNoErrors();
        $this->putJson("/visits/{$visit->id}/orders", ['service_ids' => [$cbc->id]])->assertOk();
        $this->putJson("/visits/{$visit->id}/services", ['items' => [['service_id' => $consult->id, 'quantity' => 1], ['service_id' => $cbc->id, 'quantity' => 1]]])->assertOk();
        $this->again();
        $this->post("/visits/{$visit->id}/finish")->assertSessionHasNoErrors();
        $this->assertSame([450.0], $this->billTotals(), 'nothing for a test that was not started');

        $this->startAs(UserRole::LabTech, Investigation::query()->firstOrFail());
        $this->assertSame($issued ? [450.0, 180.0] : [630.0], $this->billTotals());
    }

    /** The test went on a bill of its own because the visit's bill was issued. The visit's bill is corrected later: the test does not come on it as well. */
    public function test_a_test_with_its_own_bill_does_not_come_again_when_the_visits_bill_is_made_again(): void
    {
        [$visit, $bill, $cbc] = $this->billedVisit(true, true);
        $this->startAs(UserRole::LabTech, Investigation::query()->firstOrFail());
        $this->assertSame([450.0, 180.0], $this->billTotals());

        $this->again();
        $this->post("/invoices/{$bill->id}/draft")->assertSessionHasNoErrors();
        $this->again();
        $this->post("/invoices/{$bill->id}/refresh")->assertSessionHasNoErrors();
        $this->assertSame([450.0, 180.0], $this->billTotals(), 'the test is on two bills');

        // the bill is cancelled and the visit finished again
        $this->again();
        $this->post("/invoices/{$bill->id}/issue")->assertSessionHasNoErrors();
        $this->again();
        $this->post("/invoices/{$bill->id}/cancel", ['reason' => 'Wrong'])->assertSessionHasNoErrors();
        $again = \App\Services\InvoiceBuilder::forVisit($visit->refresh(), auth()->user());
        $this->assertEqualsWithDelta(450, (float) $again->total, 0.01);

        // control: its own bill is cancelled as well, so now it does come back
        $own = Investigation::query()->first()->invoice;
        $this->again();
        $this->post("/invoices/{$own->id}/issue")->assertSessionHasNoErrors();
        $this->again();
        $this->post("/invoices/{$own->id}/cancel", ['reason' => 'Wrong'])->assertSessionHasNoErrors();
        $this->again();
        $this->post("/invoices/{$again->id}/refresh")->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(630, (float) $again->refresh()->total, 0.01);
    }

    /** @return array{0: \App\Models\Visit, 1: Invoice, 2: Service, 3: Service} a finished visit with a consultation of 450 on its bill, and a CBC of 180 */
    private function billedVisit(bool $issued, bool $ordered = false): array
    {
        $owner = $this->signIn(UserRole::Owner);
        $visit = $this->openVisit($this->makeUser(UserRole::Doctor, $this->company));
        $cbc = $this->labTest(); $consult = $this->service(450);
        if ($ordered) {
            $this->putJson("/visits/{$visit->id}/orders", ['service_ids' => [$cbc->id]])->assertOk();
        }
        $this->putJson("/visits/{$visit->id}/services", ['items' => [['service_id' => $consult->id, 'quantity' => 1]]])->assertOk();
        $visit->update(['status' => 'finished']);
        $bill = \App\Services\InvoiceBuilder::forVisit($visit->refresh(), $owner);
        $this->again();
        if ($issued) {
            $this->post("/invoices/{$bill->id}/issue")->assertSessionHasNoErrors();
            $this->again();
        }

        return [$visit, $bill, $cbc, $consult];
    }

    /** @return array<int, float> */
    private function billTotals(): array
    {
        return Invoice::query()->orderBy('id')->get()->map(fn ($i) => (float) $i->total)->all();
    }

    public static function billsOfAReopenedVisit(): array
    {
        return ['the bill is still a draft' => [false], 'the bill is issued' => [true]];
    }

    public function test_a_walk_in_who_does_the_same_test_twice_in_a_day_pays_for_two(): void
    {
        $this->signIn(UserRole::LabTech);
        $patient = $this->patient(); $cbc = $this->labTest();
        [$a, $b] = [$this->walkIn($cbc, $patient), $this->walkIn($cbc, $patient)];

        foreach ([[$a, 180.0], [$b, 360.0], [$b, 360.0]] as [$request, $total]) {
            $this->post("/investigations/{$request->id}/start");
            $this->again();
            $this->assertSame($total, (float) Invoice::query()->sum('total'));
        }
        $this->assertSame([2], Invoice::query()->firstOrFail()->lines()->pluck('quantity')->map(fn ($q) => (int) $q)->all());
    }

    public function test_a_test_the_cashier_already_put_on_the_draft_is_not_charged_again(): void
    {
        $this->signIn(UserRole::Owner);
        $patient = $this->patient(); $cbc = $this->labTest();
        $this->post('/invoices', ['patient_id' => $patient->id])->assertSessionHasNoErrors();
        $draft = Invoice::query()->firstOrFail();
        $this->putJson("/invoices/{$draft->id}", ['lines' => [['service_id' => $cbc->id, 'quantity' => 1]], 'discount_type' => 'percent', 'discount_value' => 0])->assertOk();

        foreach ([180.0, 360.0] as $total) {
            $request = $this->walkIn($cbc, $patient);
            $this->again();
            $this->post("/investigations/{$request->id}/start")->assertSessionHasNoErrors();
            $this->again();
            $this->assertSame([$total], Invoice::query()->get()->map(fn ($i) => (float) $i->total)->all());
        }
    }

    public function test_a_walk_in_gets_a_draft_bill_and_the_next_test_of_the_day_goes_on_the_same_draft(): void
    {
        $this->signIn(UserRole::LabTech);
        $patient = $this->patient(); $cbc = $this->labTest(); $tsh = $this->labTest('TSH');
        $a = $this->walkIn($cbc, $patient); $b = $this->walkIn($tsh, $patient);
        $this->assertSame(0, Invoice::query()->count());

        $this->post("/investigations/{$a->id}/start")->assertSessionHasNoErrors();
        $draft = Invoice::query()->firstOrFail();
        $this->assertSame('draft', $draft->status);
        $this->assertNull($draft->visit_id);
        $this->assertSame([$cbc->id], $draft->lines()->pluck('service_id')->all());

        $this->again();
        $this->post("/investigations/{$b->id}/start")->assertSessionHasNoErrors();
        $this->assertSame(1, Invoice::query()->count());
        $this->assertEqualsCanonicalizing([$cbc->id, $tsh->id], $draft->refresh()->lines()->pluck('service_id')->all());
        $this->assertEqualsWithDelta(360, (float) $draft->total, 0.01);
    }

    public function test_releasing_without_the_middle_step_charges_once_and_a_correction_never_charges_again(): void
    {
        $this->signIn(UserRole::LabTech);
        $patient = $this->patient();
        $inv = $this->walkIn($this->labTest(), $patient);
        $ids = $this->resultIds($inv);

        $this->post("/investigations/{$inv->id}/release", ['values' => [$ids['Hemoglobin'] => '13']])->assertSessionHasNoErrors();
        $this->assertNotNull($inv->refresh()->charged_at);
        $draft = Invoice::query()->firstOrFail();
        $this->assertSame(1, $draft->lines()->count());

        $this->again();
        $this->post("/investigations/{$inv->id}/reopen")->assertRedirect();
        $this->again();
        $this->post("/investigations/{$inv->id}/release")->assertSessionHasNoErrors();
        $this->assertSame(1, Invoice::query()->count());
        $this->assertSame(1, $draft->refresh()->lines()->count(), 'charged once');
    }

    public function test_the_request_screen_tells_whether_and_where_it_was_charged(): void
    {
        $this->signIn(UserRole::Owner);
        $inv = $this->walkIn($this->labTest());

        $this->get("/investigations/{$inv->id}")->assertInertia(fn (Assert $p) => $p->where('inv.charged_at', null)->where('inv.invoice', null));
        $this->again();
        $this->post("/investigations/{$inv->id}/start")->assertSessionHasNoErrors();
        $this->get("/investigations/{$inv->id}")->assertInertia(fn (Assert $p) => $p->where('inv.charged_at', '2026-11-02')->where('inv.invoice.status', 'draft')->where('can_invoices', true));
    }

    // ── numbering ───────────────────────────────────────────────────────

    public function test_numbers_restart_every_month_and_each_kind_has_its_own_series(): void
    {
        $this->signIn(UserRole::LabTech);
        $cbc = $this->labTest(); $xray = $this->scanService();

        $a = $this->walkIn($cbc); $b = $this->walkIn($cbc); $c = $this->walkIn($xray);
        Carbon::setTestNow('2026-12-01 09:00:00');
        $d = $this->walkIn($cbc);

        $this->assertSame(['LAB-2026-11-00001', 'LAB-2026-11-00002', 'RAD-2026-11-00001', 'LAB-2026-12-00001'], [$a->number, $b->number, $c->number, $d->number]);
    }

    // ── walk-in requests ────────────────────────────────────────────────

    public function test_the_lab_adds_a_request_for_a_patient_who_walked_in(): void
    {
        $this->signIn(UserRole::LabTech);
        $patient = $this->patient(); $cbc = $this->labTest();

        $this->post('/lab', ['patient_id' => $patient->id, 'service_id' => $cbc->id])->assertRedirect();

        $inv = Investigation::query()->firstOrFail();
        $this->assertNull($inv->visit_id);
        $this->assertSame('LAB-2026-11-00001', $inv->number);
        $this->assertDatabaseHas('audit_logs', ['event' => 'investigation.requested']);
    }

    public function test_a_walk_in_request_must_be_for_this_clinics_patient_and_the_right_kind_of_test(): void
    {
        $this->signIn(UserRole::LabTech);
        $other = $this->makeCompany();
        $stranger = \App\Models\Patient::factory()->create(['company_id' => $other->id]);
        $cbc = $this->labTest(); $xray = $this->scanService();

        $this->post('/lab', ['patient_id' => $stranger->id, 'service_id' => $cbc->id])->assertSessionHasErrors('patient_id');
        $this->again();
        $this->post('/lab', ['patient_id' => $this->patient()->id, 'service_id' => $xray->id])->assertSessionHasErrors('service_id');   // a scan is not a lab test
        $this->assertSame(0, Investigation::query()->count());
    }

    public function test_the_patient_search_finds_this_clinics_patients_only(): void
    {
        $this->signIn(UserRole::LabTech);
        $mine = $this->patient(['name' => 'Mona Fathy']);
        \App\Models\Patient::factory()->create(['company_id' => $this->makeCompany()->id, 'name' => 'Mona Other']);

        $this->getJson('/lab/patients?q=Mona')->assertOk()->assertJsonCount(1, 'patients')->assertJsonPath('patients.0.id', $mine->id);
        $this->getJson('/lab/patients?q=M')->assertOk()->assertJsonCount(0, 'patients');
    }

    public function test_only_an_unstarted_walk_in_can_be_removed(): void
    {
        $this->signIn(UserRole::LabTech);
        $cbc = $this->labTest();
        $mine = $this->walkIn($cbc);

        $this->delete("/investigations/{$mine->id}")->assertRedirect('/lab');
        $this->assertSame(0, Investigation::query()->count());

        $started = $this->walkIn($cbc);
        $started->update(['status' => 'sample']);
        $this->delete("/investigations/{$started->id}")->assertStatus(422);

        $doctor = $this->makeUser(UserRole::Doctor, $this->company);
        $visit  = $this->openVisit($doctor);
        $this->actingAs($doctor)->putJson("/visits/{$visit->id}/orders", ['service_ids' => [$cbc->id]])->assertOk();
        $this->delete('/investigations/'.Investigation::query()->where('visit_id', $visit->id)->value('id'))->assertStatus(422);   // an ordered one goes through the visit
    }

    // ── doing the work: laboratory ──────────────────────────────────────

    public function test_the_lab_takes_the_sample_types_the_results_and_releases_them(): void
    {
        $this->signIn(UserRole::LabTech);
        $inv = $this->walkIn($this->labTest());
        $ids = $this->resultIds($inv);

        $this->post("/investigations/{$inv->id}/start")->assertRedirect();
        $inv->refresh();
        $this->assertSame('sample', $inv->status);
        $this->assertNotNull($inv->started_at);

        $this->put("/investigations/{$inv->id}", ['values' => [$ids['Hemoglobin'] => '17', $ids['WBC'] => '5'], 'comment' => 'Fasting'])->assertRedirect();
        $this->assertSame('high', InvestigationResult::find($ids['Hemoglobin'])->flag);
        $this->assertSame('normal', InvestigationResult::find($ids['WBC'])->flag);
        $this->assertTrue($inv->refresh()->has_abnormal);
        $this->assertSame('sample', $inv->status, 'saving does not finish it');

        $this->again();
        $this->post("/investigations/{$inv->id}/release", ['values' => [$ids['Hemoglobin'] => '17', $ids['WBC'] => '5']])->assertRedirect()->assertSessionHasNoErrors();
        $inv->refresh();
        $this->assertSame('released', $inv->status);
        $this->assertNotNull($inv->released_at);
        $this->assertSame(auth()->id(), $inv->released_by);
        $this->assertDatabaseHas('audit_logs', ['event' => 'investigation.released']);
    }

    public function test_marks_come_from_the_server_not_from_the_screen(): void
    {
        $this->signIn(UserRole::LabTech);
        $inv = $this->walkIn($this->labTest());
        $ids = $this->resultIds($inv);

        $this->put("/investigations/{$inv->id}", ['values' => [$ids['Hemoglobin'] => '11,9', $ids['WBC'] => 'Positive'], 'flag' => 'normal'])->assertRedirect();

        $this->assertSame('low', InvestigationResult::find($ids['Hemoglobin'])->flag, 'a decimal comma is understood');
        $this->assertNull(InvestigationResult::find($ids['WBC'])->flag, 'a word gets no mark');
        $this->again();
        $this->put("/investigations/{$inv->id}", ['values' => [$ids['Hemoglobin'] => '14', $ids['WBC'] => '']])->assertRedirect();
        $this->assertFalse($inv->refresh()->has_abnormal);
        $this->assertNull(InvestigationResult::find($ids['WBC'])->value, 'an empty box is nothing, not an empty word');
    }

    public function test_a_result_cannot_be_released_with_nothing_typed_and_what_was_typed_is_kept(): void
    {
        $this->signIn(UserRole::LabTech);
        $inv = $this->walkIn($this->labTest());

        $this->post("/investigations/{$inv->id}/release", ['comment' => 'wait'])->assertSessionHasErrors('results');

        $inv->refresh();
        $this->assertSame('requested', $inv->status);
        $this->assertSame('wait', $inv->comment);
    }

    public function test_a_released_result_is_locked_until_someone_corrects_it(): void
    {
        $this->signIn(UserRole::LabTech);
        $inv = $this->walkIn($this->labTest());
        $ids = $this->resultIds($inv);
        $this->post("/investigations/{$inv->id}/release", ['values' => [$ids['Hemoglobin'] => '13']])->assertSessionHasNoErrors();

        $this->again();
        $this->put("/investigations/{$inv->id}", ['values' => [$ids['Hemoglobin'] => '99']])->assertSessionHasErrors('status');
        $this->assertSame('13', InvestigationResult::find($ids['Hemoglobin'])->value);
        $this->post("/investigations/{$inv->id}/start")->assertSessionHasErrors('status');

        $this->post("/investigations/{$inv->id}/reopen")->assertRedirect();
        $this->assertSame('sample', $inv->refresh()->status);
        $this->assertNull($inv->released_at);
        $this->assertSame('13', InvestigationResult::find($ids['Hemoglobin'])->value, 'what was typed is kept');

        $this->again();
        $this->put("/investigations/{$inv->id}", ['values' => [$ids['Hemoglobin'] => '14']])->assertSessionHasNoErrors();
        $this->again();
        $this->post("/investigations/{$inv->id}/release")->assertSessionHasNoErrors();
        $this->assertSame('released', $inv->refresh()->status);
        $this->assertDatabaseHas('audit_logs', ['event' => 'investigation.reopened']);
    }

    public function test_changing_the_test_list_later_never_changes_an_old_result(): void
    {
        $user = $this->signIn(UserRole::LabTech);
        $cbc = $this->labTest();
        $inv = $this->walkIn($cbc);
        $ids = $this->resultIds($inv);
        $this->put("/investigations/{$inv->id}", ['values' => [$ids['Hemoglobin'] => '13']])->assertRedirect();

        $this->again();
        $this->put("/lab/tests/{$cbc->id}", ['fields' => [['name' => 'Hb', 'unit' => 'g/dL', 'ref_low' => 13, 'ref_high' => 17]]])->assertRedirect();

        $row = InvestigationResult::find($ids['Hemoglobin']);
        $this->assertSame('Hemoglobin', $row->name);
        $this->assertEquals(12, $row->ref_low);
        $this->assertSame(['Hb'], ServiceResultField::query()->where('service_id', $cbc->id)->pluck('name')->all());
    }

    public function test_the_last_result_of_the_same_test_is_shown_for_comparison(): void
    {
        $this->signIn(UserRole::LabTech);
        $cbc = $this->labTest(); $patient = $this->patient();
        $old = $this->walkIn($cbc, $patient); $oldIds = $this->resultIds($old);
        $this->post("/investigations/{$old->id}/release", ['values' => [$oldIds['Hemoglobin'] => '12.9']])->assertSessionHasNoErrors();

        $new = $this->walkIn($cbc, $patient);
        $this->get("/investigations/{$new->id}")->assertInertia(fn (Assert $p) => $p->component('Investigations/Show')
            ->where('previous.number', $old->number)->where('previous.values.Hemoglobin', '12.9'));
    }

    // ── doing the work: radiology ───────────────────────────────────────

    public function test_a_scan_needs_its_findings_before_the_report_is_signed(): void
    {
        $this->signIn(UserRole::Doctor);
        $inv = $this->walkIn($this->scanService());

        $this->post("/investigations/{$inv->id}/start")->assertRedirect();
        $this->assertSame('scanned', $inv->refresh()->status);

        $this->post("/investigations/{$inv->id}/release", ['impression' => 'Normal'])->assertSessionHasErrors('findings');
        $this->assertSame('scanned', $inv->refresh()->status);

        $this->again();
        $this->post("/investigations/{$inv->id}/release", ['findings' => 'Clear lungs.', 'impression' => 'Normal study.'])->assertSessionHasNoErrors();
        $inv->refresh();
        $this->assertSame('reported', $inv->status);
        $this->assertSame('Clear lungs.', $inv->findings);
        $this->assertSame(0, $inv->results()->count());
    }

    // ── attached files ──────────────────────────────────────────────────

    public function test_images_can_be_attached_downloaded_and_removed_until_the_report_is_signed(): void
    {
        $this->signIn(UserRole::LabTech);
        $inv = $this->walkIn($this->scanService());

        $this->post("/investigations/{$inv->id}/files", ['file' => UploadedFile::fake()->image('chest.png')])->assertRedirect();
        $file = $inv->files()->firstOrFail();
        Storage::disk('local')->assertExists($file->path);
        $this->assertStringStartsWith("companies/{$this->company->id}/investigations/{$inv->id}/", $file->path);

        $this->get("/investigations/{$inv->id}/files/{$file->id}")->assertOk();

        $this->again();
        $this->post("/investigations/{$inv->id}/files", ['file' => UploadedFile::fake()->create('virus.exe', 10)])->assertSessionHasErrors('file');
        $this->assertSame(1, $inv->files()->count());

        $this->delete("/investigations/{$inv->id}/files/{$file->id}")->assertRedirect();
        Storage::disk('local')->assertMissing($file->path);

        $this->again();
        $this->post("/investigations/{$inv->id}/release", ['findings' => 'Clear.'])->assertSessionHasNoErrors();
        $this->again();
        $this->post("/investigations/{$inv->id}/files", ['file' => UploadedFile::fake()->image('late.png')])->assertStatus(422);
    }

    public function test_a_file_cannot_be_fetched_through_another_request(): void
    {
        $this->signIn(UserRole::LabTech);
        $a = $this->walkIn($this->scanService()); $b = $this->walkIn($this->scanService());
        $this->post("/investigations/{$a->id}/files", ['file' => UploadedFile::fake()->image('a.png')]);
        $file = $a->files()->firstOrFail();

        $this->get("/investigations/{$b->id}/files/{$file->id}")->assertNotFound();
    }

    // ── done at an outside lab ──────────────────────────────────────────

    public function test_an_outside_request_needs_the_lab_and_the_cost_before_it_is_released(): void
    {
        $this->signIn(UserRole::LabTech);
        $inv = $this->walkIn($this->labTest());
        $ids = $this->resultIds($inv);

        $this->post("/investigations/{$inv->id}/release", ['values' => [$ids['Hemoglobin'] => '13'], 'external' => true])->assertSessionHasErrors('external_cost');
        $this->assertSame('requested', $inv->refresh()->status);
        $this->assertSame(0, SupplierBill::query()->count());
    }

    public function test_releasing_an_outside_request_adds_what_they_charge_to_the_bills_to_pay_once(): void
    {
        $this->signIn(UserRole::LabTech);
        $inv = $this->walkIn($this->labTest());
        $ids = $this->resultIds($inv);
        $lab = $this->supplier();
        $body = ['values' => [$ids['Hemoglobin'] => '13'], 'external' => true, 'supplier_id' => $lab->id, 'external_cost' => 150, 'external_ref' => 'AL-77'];

        $this->post("/investigations/{$inv->id}/release", $body)->assertSessionHasNoErrors();

        $bill = SupplierBill::query()->firstOrFail();
        $this->assertSame($lab->id, $bill->supplier_id);
        $this->assertEqualsWithDelta(150, (float) $bill->payable, 0.001);
        $this->assertSame('AL-77', $bill->supplier_ref);
        $this->assertSame($bill->id, $inv->refresh()->supplier_bill_id);

        // the books: cost of outsourced lab & imaging against what we owe the supplier
        $lines = DB::table('journal_lines as l')->join('accounts as a', 'a.id', '=', 'l.account_id')->where('l.journal_entry_id', $bill->journal_entry_id)->orderBy('a.code')->get(['a.code', 'l.debit', 'l.credit']);
        $this->assertSame([['2000', 0.0, 150.0], ['5020', 150.0, 0.0]], $lines->map(fn ($l) => [$l->code, (float) $l->debit, (float) $l->credit])->all());

        // a correction and a second release never make a second bill
        $this->again();
        $this->post("/investigations/{$inv->id}/reopen")->assertRedirect();
        $this->again();
        $this->post("/investigations/{$inv->id}/release", $body + ['comment' => 'rechecked'])->assertSessionHasNoErrors();
        $this->assertSame(1, SupplierBill::query()->count());
    }

    /** The bill of an outside request is dated today, so a clinic that starts today still gets it, also when the request is older. */
    public function test_a_request_released_on_the_opening_day_makes_its_bill(): void
    {
        Carbon::setTestNow('2026-11-01 10:00');
        $this->signIn(UserRole::LabTech);
        $inv = $this->walkIn($this->labTest());
        $ids = $this->resultIds($inv);
        Carbon::setTestNow('2026-11-02 10:00');
        \App\Services\OpeningBalanceService::post($this->company, auth()->user(), ['as_of' => '2026-11-02', 'bank' => 1000]);

        $this->post("/investigations/{$inv->id}/release", ['values' => [$ids['Hemoglobin'] => '13'], 'external' => true, 'supplier_id' => $this->supplier()->id, 'external_cost' => 150])->assertSessionHasNoErrors();
        $this->assertSame('2026-11-02', SupplierBill::query()->firstOrFail()->bill_date->toDateString());
    }

    public function test_the_outside_details_can_be_switched_off_again_before_the_release(): void
    {
        $this->signIn(UserRole::LabTech);
        $inv = $this->walkIn($this->labTest());
        $lab = $this->supplier();

        $this->put("/investigations/{$inv->id}", ['external' => true, 'supplier_id' => $lab->id, 'external_cost' => 90])->assertSessionHasNoErrors();
        $this->assertTrue($inv->refresh()->external);

        $this->again();
        $this->put("/investigations/{$inv->id}", ['external' => false])->assertSessionHasNoErrors();
        $inv->refresh();
        $this->assertFalse($inv->external);
        $this->assertNull($inv->supplier_id);
        $this->assertNull($inv->external_cost);
    }

    public function test_the_outside_lab_must_be_one_of_this_clinics_suppliers(): void
    {
        $this->signIn(UserRole::LabTech);
        $inv = $this->walkIn($this->labTest());
        $other = \App\Models\Supplier::withoutGlobalScopes()->create(['company_id' => $this->makeCompany()->id, 'name' => 'Stranger Lab']);

        $this->put("/investigations/{$inv->id}", ['external' => true, 'supplier_id' => $other->id, 'external_cost' => 90])->assertSessionHasErrors('supplier_id');
    }

    /** El Borg charged 1,900 typed for 190. The accountant cancels that bill, the lab corrects the request: one new bill of 190, and the books hold 190. */
    public function test_a_request_whose_bill_was_cancelled_asks_for_the_cost_again_and_makes_one_new_bill(): void
    {
        $tech = $this->signIn(UserRole::LabTech);
        $inv = $this->walkIn($this->labTest());
        $ids = $this->resultIds($inv);
        $lab = $this->supplier('El Borg');
        $out = ['external' => true, 'supplier_id' => $lab->id, 'external_ref' => 'EB-1'];
        $this->post("/investigations/{$inv->id}/release", ['values' => [$ids['Hemoglobin'] => '13'], 'external_cost' => 1900] + $out)->assertSessionHasNoErrors();
        $first = SupplierBill::query()->firstOrFail();
        PayablesService::cancelBill($first, $this->makeUser(UserRole::Accountant, $this->company), 'Typed 1,900 for 190');

        $this->again();
        $this->post("/investigations/{$inv->id}/reopen")->assertRedirect();
        $this->get("/investigations/{$inv->id}")->assertInertia(fn (Assert $p) => $p->where('inv.bill', ['id' => $first->id, 'number' => $first->number, 'cancelled' => true])->where('inv.external_cost', null)->where('inv.supplier.id', $lab->id));

        // only a result is corrected: no bill until the cost is typed
        $this->post("/investigations/{$inv->id}/release", ['values' => [$ids['Hemoglobin'] => '14'], 'external_cost' => null, 'was' => ['values' => [$ids['Hemoglobin'] => '13']]] + $out)->assertSessionHasErrors('external_cost');
        $this->assertSame(1, SupplierBill::query()->count());

        $this->again();
        $this->post("/investigations/{$inv->id}/release", ['external_cost' => 190, 'was' => ['outside' => true]] + $out)->assertSessionHasNoErrors();
        $live = SupplierBill::query()->where('status', 'posted')->get();
        $this->assertSame([190.0], $live->map(fn ($b) => (float) $b->payable)->all());
        $this->assertSame($live[0]->id, $inv->refresh()->supplier_bill_id);
        $this->assertSame('14', $inv->results()->first()->value);
        $net = fn (string $code) => round((float) DB::table('journal_lines as l')->join('accounts as a', 'a.id', '=', 'l.account_id')->where('l.company_id', $this->company->id)->where('a.code', $code)->selectRaw('sum(l.debit - l.credit) as n')->value('n'), 2);
        $this->assertSame([190.0, -190.0], [$net('5020'), $net('2000')]);

        // released once more with its bill standing: still one, and its cost cannot be changed from here
        $this->again();
        $this->post("/investigations/{$inv->id}/reopen")->assertRedirect();
        $this->get("/investigations/{$inv->id}")->assertInertia(fn (Assert $p) => $p->where('inv.bill.cancelled', false)->where('inv.external_cost', fn ($c) => (float) $c === 190.0));
        $this->post("/investigations/{$inv->id}/release", ['external_cost' => 5] + $out)->assertSessionHasNoErrors();
        $this->assertSame(1, SupplierBill::query()->where('status', 'posted')->count());
        $this->assertEquals(190, $inv->refresh()->external_cost);

        // cancelled a second time, while the request is open and the page still shows the old cost: the old cost is not taken again
        $this->again();
        $this->post("/investigations/{$inv->id}/reopen")->assertRedirect();
        PayablesService::cancelBill($live[0], $tech, 'Again');
        $this->post("/investigations/{$inv->id}/release", ['external_cost' => 190, 'was' => []] + $out)->assertSessionHasErrors('external_cost');
        $this->again();
        $this->post("/investigations/{$inv->id}/release", ['external_cost' => 200, 'was' => ['outside' => true]] + $out)->assertSessionHasNoErrors();
        $this->assertSame([200.0], SupplierBill::query()->where('status', 'posted')->get()->map(fn ($b) => (float) $b->payable)->all());
    }

    // ── two people on the same request ──────────────────────────────────

    public function test_two_people_type_results_and_both_stay(): void
    {
        $this->signIn(UserRole::LabTech);
        $inv = $this->walkIn($this->labTest());
        ['Hemoglobin' => $hb, 'WBC' => $wbc] = $this->resultIds($inv);
        $lab = $this->supplier();
        $values = fn () => $inv->results()->pluck('value', 'id')->all();

        $this->put("/investigations/{$inv->id}", ['values' => [$hb => '13', $wbc => ''], 'comment' => '', 'external' => true, 'supplier_id' => $lab->id, 'external_cost' => 90, 'was' => ['values' => [$hb => ''], 'outside' => true]])->assertSessionHasNoErrors();
        // the second page was opened before that
        $old = ['comment' => 'Repeat in a week', 'external' => false];
        $this->put("/investigations/{$inv->id}", ['values' => [$hb => '', $wbc => '15'], 'was' => ['values' => [$wbc => ''], 'comment' => '']] + $old)->assertSessionHasNoErrors();
        $this->assertSame([$hb => '13', $wbc => '15'], $values());
        $this->assertSame(['Repeat in a week', true, true], [$inv->refresh()->comment, $inv->external, $inv->has_abnormal]);

        // the same value: refused once, with the number of the other person, also when releasing
        foreach (['put' => '', 'post' => '/release'] as $verb => $path) {
            $this->from("/investigations/{$inv->id}")->{$verb}("/investigations/{$inv->id}{$path}", ['values' => [$hb => '12', $wbc => '9'], 'was' => ['values' => [$hb => '', $wbc => '15']]] + $old)
                ->assertSessionHasErrors(["values.{$hb}" => __('ui.pt_changed_meanwhile', ['now' => '13']), 'clash' => "values.{$hb}"]);
            $this->assertSame([$hb => '13', $wbc => '15'], $values());
        }
        $this->again();
        $this->post("/investigations/{$inv->id}/release", ['values' => [$hb => '12', $wbc => '9'], 'was' => ['values' => [$hb => '13', $wbc => '15']]] + $old)->assertSessionHasNoErrors();
        $this->assertSame([[$hb => '12', $wbc => '9'], false], [$values(), $inv->refresh()->has_abnormal]);

        // without `was` everything sent is written, as before
        $this->again();
        $this->post("/investigations/{$inv->id}/reopen");
        $this->put("/investigations/{$inv->id}", ['values' => [$hb => '']])->assertSessionHasNoErrors();
        $this->assertSame([null, '9', null], [...array_values($values()), $inv->refresh()->comment]);
    }

    public function test_two_people_write_the_report_of_a_scan(): void
    {
        $this->signIn(UserRole::LabTech);
        $inv = $this->walkIn($this->scanService());
        $this->put("/investigations/{$inv->id}", ['findings' => 'Clear lungs', 'was' => ['findings' => '']])->assertSessionHasNoErrors();
        $this->put("/investigations/{$inv->id}", ['findings' => '', 'impression' => 'Normal', 'was' => ['impression' => '']])->assertSessionHasNoErrors();
        $this->assertSame(['Clear lungs', 'Normal'], [$inv->refresh()->findings, $inv->impression]);

        $this->put("/investigations/{$inv->id}", ['findings' => 'Small nodule', 'was' => ['findings' => '']])->assertSessionHasErrors(['findings' => __('ui.lx_wrote_meanwhile'), 'clash' => 'findings']);
        $this->assertSame('Clear lungs', $inv->refresh()->findings);
    }

    public function test_the_new_request_button_is_only_for_those_who_may_add_one(): void
    {
        $permissions = ['permissions' => ['lab', 'radiology']];
        foreach ([[UserRole::Receptionist, false], [UserRole::Nurse, true], [UserRole::LabTech, true]] as [$role, $may]) {
            $this->signIn($role, $permissions);
            foreach (['/lab', '/radiology'] as $list) {
                $this->get($list)->assertInertia(fn (Assert $p) => $p->where('can_start', $may));
            }
            $r = $this->post('/lab', ['patient_id' => $this->patient()->id, 'service_id' => $this->labTest()->id]);
            $may ? $r->assertRedirect() : $r->assertForbidden();
        }
    }

    // ── who may do what ─────────────────────────────────────────────────

    public function test_the_nurse_may_take_the_sample_but_not_type_or_release_results(): void
    {
        $this->signIn(UserRole::Nurse);
        $inv = $this->walkIn($this->labTest());
        $ids = $this->resultIds($inv);

        $this->post("/investigations/{$inv->id}/start")->assertRedirect();
        $this->put("/investigations/{$inv->id}", ['values' => [$ids['Hemoglobin'] => '13']])->assertForbidden();
        $this->post("/investigations/{$inv->id}/release", ['values' => [$ids['Hemoglobin'] => '13']])->assertForbidden();
        $this->post("/investigations/{$inv->id}/files", ['file' => UploadedFile::fake()->image('x.png')])->assertForbidden();
        $this->get("/investigations/{$inv->id}")->assertOk()->assertInertia(fn (Assert $p) => $p->where('can_write', false));
    }

    public function test_people_without_the_lab_screen_cannot_open_lists_or_requests(): void
    {
        $lab = $this->signIn(UserRole::LabTech);
        $inv = $this->walkIn($this->labTest());

        foreach ([UserRole::Receptionist, UserRole::Cashier, UserRole::Pharmacist, UserRole::Accountant, UserRole::HrOfficer, UserRole::Auditor] as $role) {
            $this->actingAs($this->makeUser($role, $this->company));
            $this->get('/lab')->assertForbidden();
            $this->get('/radiology')->assertForbidden();
            $this->get("/investigations/{$inv->id}")->assertForbidden();
            $this->post("/investigations/{$inv->id}/start")->assertForbidden();
            $this->get('/lab/tests')->assertForbidden();
            $this->again();
        }
    }

    public function test_a_request_of_a_switched_off_module_cannot_be_opened(): void
    {
        $this->signIn(UserRole::Owner);
        $inv = $this->walkIn($this->scanService());
        $this->company->update(['features' => array_merge($this->company->features, ['radiology' => false])]);
        auth()->user()->unsetRelation('company');

        $this->get("/investigations/{$inv->id}")->assertForbidden();
        $this->get('/radiology')->assertForbidden();
        $this->get('/lab')->assertOk();
    }

    public function test_a_lab_request_cannot_be_opened_through_a_scan_only_permission(): void
    {
        $user = $this->signIn(UserRole::Doctor, ['permissions' => ['radiology', 'clinical']]);   // ticked: radiology, not the lab
        $lab  = $this->walkIn($this->labTest());
        $rad  = $this->walkIn($this->scanService());

        $this->get("/investigations/{$lab->id}")->assertForbidden();
        $this->get("/investigations/{$rad->id}")->assertOk();
    }

    public function test_only_the_owner_branch_manager_and_lab_technician_write_the_test_list(): void
    {
        $cbc = $this->labTest();
        $fields = ['fields' => [['name' => 'Hemoglobin', 'unit' => 'g/dL', 'ref_low' => 12, 'ref_high' => 16]]];

        foreach ([UserRole::Doctor, UserRole::Nurse] as $role) {
            $this->actingAs($this->makeUser($role, $this->company));
            $this->get('/lab/tests')->assertForbidden();
            $this->put("/lab/tests/{$cbc->id}", $fields)->assertForbidden();
        }
        foreach ([UserRole::Owner, UserRole::BranchManager, UserRole::LabTech] as $role) {
            $this->again();
            $this->actingAs($this->makeUser($role, $this->company));
            $this->get('/lab/tests')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Investigations/Tests')->has('tests'));
            $this->put("/lab/tests/{$cbc->id}", $fields)->assertSessionHasNoErrors();
        }
    }

    public function test_the_test_list_rejects_a_range_that_runs_backwards_and_anything_that_is_not_a_lab_test(): void
    {
        $this->signIn(UserRole::LabTech);
        $cbc = $this->labTest(); $xray = $this->scanService();

        $this->put("/lab/tests/{$cbc->id}", ['fields' => [['name' => 'X', 'ref_low' => 20, 'ref_high' => 10]]])->assertSessionHasErrors('fields.0.ref_high');
        $this->again();
        $this->put("/lab/tests/{$cbc->id}", ['fields' => [['name' => '', 'ref_low' => 1]]])->assertSessionHasErrors('fields.0.name');
        $this->again();
        $this->put("/lab/tests/{$xray->id}", ['fields' => []])->assertNotFound();
        $this->assertSame(2, ServiceResultField::query()->where('service_id', $cbc->id)->count(), 'nothing changed by the refused saves');
    }

    public function test_the_test_list_can_have_only_one_end_of_the_range_and_can_be_emptied(): void
    {
        $this->signIn(UserRole::LabTech);
        $cbc = $this->labTest();

        $this->put("/lab/tests/{$cbc->id}", ['fields' => [['name' => 'HbA1c', 'unit' => '%', 'ref_low' => null, 'ref_high' => 5.7]]])->assertSessionHasNoErrors();
        $f = ServiceResultField::query()->where('service_id', $cbc->id)->firstOrFail();
        $this->assertNull($f->ref_low);
        $this->assertEquals(5.7, $f->ref_high);

        $this->again();
        $this->putJson("/lab/tests/{$cbc->id}", ['fields' => []])->assertSessionHasNoErrors();
        $this->assertSame(0, ServiceResultField::query()->where('service_id', $cbc->id)->count());
    }

    /** The person at the lab who writes the request is not the doctor of the bill, or the reports would list them among the doctors. */
    public function test_a_walk_in_bill_has_no_doctor_unless_a_doctor_asked_for_the_test(): void
    {
        $this->signIn(UserRole::LabTech);
        $one = \App\Services\InvestigationService::walkIn(auth()->user(), $this->patient(), $this->labTest());
        $this->post("/investigations/{$one->id}/start")->assertSessionHasNoErrors();
        $this->assertNull(Invoice::query()->latest('id')->firstOrFail()->doctor_id);

        $this->again();
        $two = \App\Services\InvestigationService::walkIn(auth()->user(), $this->patient(), $this->labTest('TSH'));
        $doctor = $this->makeUser(UserRole::Doctor, $this->company);
        $two->forceFill(['ordered_by' => $doctor->id])->save();
        $this->post("/investigations/{$two->id}/start")->assertSessionHasNoErrors();
        $this->assertSame($doctor->id, Invoice::query()->latest('id')->firstOrFail()->doctor_id);
    }

    // ── other clinics ───────────────────────────────────────────────────

    public function test_another_clinics_request_does_not_exist_for_us(): void
    {
        $other = $this->makeCompany();
        $this->actingAs($this->makeUser(UserRole::LabTech, $other));
        $theirs = InvestigationServiceFor::request($other);

        $this->actingAs($this->makeUser(UserRole::Owner, $this->company));
        $this->get("/investigations/{$theirs->id}")->assertNotFound();
        $this->post("/investigations/{$theirs->id}/start")->assertNotFound();
        $this->get('/lab')->assertInertia(fn (Assert $p) => $p->where('rows.total', 0));
    }

    // ── the list, the report, the profile ───────────────────────────────

    public function test_the_list_filters_by_status_and_search_and_counts_what_is_waiting(): void
    {
        $this->signIn(UserRole::LabTech);
        $cbc = $this->labTest(); $tsh = $this->labTest('TSH');
        $a = $this->walkIn($cbc, $this->patient(['name' => 'Mona Fathy'])); $b = $this->walkIn($tsh); $c = $this->walkIn($cbc);
        $b->update(['status' => 'sample']); $c->update(['status' => 'released', 'released_at' => now(), 'has_abnormal' => true]);
        $this->walkIn($this->scanService());

        $this->get('/lab')->assertInertia(fn (Assert $p) => $p->component('Investigations/Index')->where('kind', 'lab')->where('rows.total', 3)
            ->where('counts.requested', 1)->where('counts.sample', 1)->where('counts.released', 1)->where('counts.abnormal', 1)
            ->where('tiles.waiting', 1)->where('tiles.working', 1)->where('can_write', true)->where('can_edit_tests', true));
        $this->get('/lab?status=sample')->assertInertia(fn (Assert $p) => $p->where('rows.total', 1)->where('rows.data.0.name', 'TSH'));
        $this->get('/lab?status=abnormal')->assertInertia(fn (Assert $p) => $p->where('rows.total', 1));
        $this->get('/lab?q=Mona')->assertInertia(fn (Assert $p) => $p->where('rows.total', 1)->where('rows.data.0.id', $a->id));
        $this->get('/radiology')->assertInertia(fn (Assert $p) => $p->where('kind', 'rad')->where('rows.total', 1)->where('can_edit_tests', false));
    }

    public function test_unfinished_work_is_listed_before_finished_work(): void
    {
        $this->signIn(UserRole::LabTech);
        $cbc = $this->labTest();
        $done = $this->walkIn($cbc); $done->update(['status' => 'released']);
        $open = $this->walkIn($cbc);

        $this->get('/lab')->assertInertia(fn (Assert $p) => $p->where('rows.data.0.id', $open->id)->where('rows.data.1.id', $done->id));
    }

    public function test_the_report_opens_only_when_the_work_is_finished(): void
    {
        $this->signIn(UserRole::LabTech);
        $inv = $this->walkIn($this->labTest());
        $ids = $this->resultIds($inv);

        $this->get("/investigations/{$inv->id}/report")->assertNotFound();

        $this->post("/investigations/{$inv->id}/release", ['values' => [$ids['Hemoglobin'] => '17']])->assertSessionHasNoErrors();
        $this->get("/investigations/{$inv->id}/report")->assertOk()->assertInertia(fn (Assert $p) => $p->component('Investigations/Report')
            ->where('inv.number', $inv->number)->where('inv.results.0.flag', 'high')->where('inv.results.0.range', '12 – 16')->has('clinic.name'));
    }

    public function test_the_patient_profile_lists_tests_and_scans_for_those_who_may_see_the_record(): void
    {
        $doctor = $this->signIn(UserRole::Doctor);
        $patient = $this->patient();
        $cbc = $this->labTest();
        $inv = $this->walkIn($cbc, $patient);

        $this->get("/patients/{$patient->id}")->assertInertia(fn (Assert $p) => $p->where('tests.0.number', $inv->number)->where('tests.0.can_open', true)->where('tests.0.status', 'requested'));

        $this->actingAs($this->makeUser(UserRole::Receptionist, $this->company));
        $this->get("/patients/{$patient->id}")->assertInertia(fn (Assert $p) => $p->where('tests', []));
    }

    // ── the database ────────────────────────────────────────────────────

    public function test_the_new_tables_exist_and_all_belong_to_an_organization(): void
    {
        foreach (['service_result_fields', 'investigations', 'investigation_results', 'investigation_files'] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
            $this->assertTrue(Schema::hasColumn($table, 'company_id'), "{$table} must carry company_id so deleting an organization removes it");
        }
        foreach (['kind', 'number', 'status', 'visit_order_id', 'external', 'supplier_bill_id', 'findings', 'impression', 'has_abnormal'] as $column) {
            $this->assertTrue(Schema::hasColumn('investigations', $column), $column);
        }
        $this->assertTrue(Schema::hasColumn('visit_services', 'visit_order_id'));
    }

    public function test_the_same_number_cannot_exist_twice_in_one_clinic(): void
    {
        $this->signIn(UserRole::LabTech);
        $a = $this->walkIn($this->labTest());

        $this->expectException(\Illuminate\Database\QueryException::class);
        Investigation::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'patient_id' => $a->patient_id, 'kind' => 'lab', 'name' => 'x', 'number' => $a->number, 'series_ym' => 202611, 'seq' => 9, 'requested_at' => now()]);
    }

    /** Ordered at 180, the list went up to 200 before the lab started: the patient pays what the doctor ordered. */
    public function test_a_test_costs_what_it_cost_on_the_day_it_was_ordered(): void
    {
        $doctor = $this->signIn(UserRole::Doctor);
        $visit  = $this->openVisit($doctor);
        $cbc    = $this->labTest();
        $this->putJson("/visits/{$visit->id}/orders", ['service_ids' => [$cbc->id]])->assertOk();
        $cbc->update(['price' => 200]);
        $this->putJson("/visits/{$visit->id}/orders", ['service_ids' => [$cbc->id]])->assertOk();        // saved again, still the same order

        $this->startAs(UserRole::Nurse, Investigation::query()->firstOrFail());
        $this->assertEquals(180, VisitService::query()->sole()->unit_price);
        $visit->update(['status' => 'finished']);
        $bill = \App\Services\InvoiceBuilder::forVisit($visit->refresh(), $this->signIn(UserRole::Owner));
        $this->assertEquals(180, $bill->refresh()->total);
    }

    public static function billsOfTheVisit(): array
    {
        return ['no bill yet' => [null], 'a draft bill' => [false], 'an issued bill' => [true]];
    }

    /** The visit is finished, the list goes up two days later, and only then the sample is taken. */
    #[\PHPUnit\Framework\Attributes\DataProvider('billsOfTheVisit')]
    public function test_the_price_of_the_order_stays_when_the_lab_starts_after_the_visit(?bool $issued): void
    {
        $doctor = $this->signIn(UserRole::Doctor);
        $visit  = $this->openVisit($doctor);
        $cbc    = $this->labTest();
        $this->putJson("/visits/{$visit->id}/orders", ['service_ids' => [$cbc->id]])->assertOk();
        if ($issued !== null) {
            VisitService::create(['company_id' => $this->company->id, 'visit_id' => $visit->id, 'service_id' => $this->service(300)->id, 'name' => 'Consultation', 'quantity' => 1, 'unit_price' => 300, 'sort' => 0]);
        }
        $visit->update(['status' => 'finished']);
        $owner = $this->signIn(UserRole::Owner);
        $bill  = \App\Services\InvoiceBuilder::forVisit($visit->refresh(), $owner);
        $issued ? \App\Services\InvoiceService::issue($bill, $owner) : null;
        $cbc->update(['price' => 200]);

        $this->startAs(UserRole::Nurse, Investigation::query()->firstOrFail());
        $this->assertSame([180.0], \App\Models\InvoiceLine::query()->where('service_id', $cbc->id)->pluck('unit_price')->map(fn ($v) => (float) $v)->all());
    }

    public function test_an_order_from_before_the_price_was_kept_costs_what_it_costs_today(): void
    {
        $doctor = $this->signIn(UserRole::Doctor);
        $visit  = $this->openVisit($doctor);
        $cbc    = $this->labTest();
        $this->putJson("/visits/{$visit->id}/orders", ['service_ids' => [$cbc->id]])->assertOk();
        VisitOrder::query()->update(['price' => null]);
        $cbc->update(['price' => 200]);

        $this->startAs(UserRole::Nurse, Investigation::query()->firstOrFail());
        $this->assertEquals(200, VisitService::query()->sole()->unit_price);
    }
}

/** A request in another clinic, made without going through the signed-in person's clinic. */
final class InvestigationServiceFor
{
    public static function request(\App\Models\Company $company): Investigation
    {
        $service = Service::factory()->create(['company_id' => $company->id, 'category' => 'lab']);
        $patient = \App\Models\Patient::factory()->create(['company_id' => $company->id]);

        return \App\Services\InvestigationService::create(['patient_id' => $patient->id, 'service' => $service]);
    }
}
