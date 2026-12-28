<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Claim;
use App\Models\CreditNote;
use App\Models\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BillsPatients;
use Tests\TestCase;

/**
 * Phase 5, step 4 — correcting an INSURED invoice with a credit note: what is left of it is split again between the patient and the
 * insurer (co-pay 20%, to the whole pound), each owes less by the difference, and the withholding tax follows the insurer's new share.
 * Allowed only while the invoice is in no claim.
 */
class InsuredCorrectionsTest extends TestCase
{
    use RefreshDatabase, BillsPatients;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBilling();
        $this->contract = $this->insurer();
    }

    protected function tearDown(): void
    {
        $this->stopBilling();
        parent::tearDown();
    }

    private \App\Models\InsurerContract $contract;

    private function credit(Invoice $invoice, array $lines, array $extra = [])
    {
        Cache::flush();

        return $this->post("/invoices/{$invoice->id}/credit-notes", array_merge([
            'lines' => collect($lines)->map(fn ($l) => ['invoice_line_id' => $l[0], 'quantity' => $l[1]])->all(), 'reason' => 'Not performed',
        ], $extra));
    }

    /** A laser (1,000 + 14% VAT) and a consultation (500): covered 1,640, patient 328, insurer 1,312, tax 12. */
    private function twoLines(): Invoice
    {
        return $this->insuredInvoice($this->contract, [[$this->service(1000, 'derm', true), 1], [$this->service(500), 1]]);
    }

    public function test_a_line_taken_back_from_an_insured_invoice_is_shared_between_the_patient_and_the_insurer(): void
    {
        $this->signIn(UserRole::BranchManager);
        $invoice = $this->twoLines();
        $this->assertEquals(328, $invoice->patient_share);
        $this->assertEquals(1312, $invoice->insurer_share);
        $this->assertEquals(12, $invoice->wht_amount);

        $this->credit($invoice, [[$invoice->lines()->orderBy('id')->get()[1]->id, 1]])->assertSessionHasNoErrors();      // the 500 consultation

        $note = CreditNote::firstOrFail();
        $this->assertEquals(500, $note->total);
        $this->assertEquals(100, $note->patient_total);
        $this->assertEquals(400, $note->insurer_total);
        $this->assertEquals([['1100', 0.0, 100.0], ['1110', 0.0, 400.0], ['4010', 500.0, 0.0]], $this->linesOf($note->journal_entry_id));

        $invoice->refresh();
        $this->assertEquals(100, $invoice->credited_amount);
        $this->assertEquals(400, $invoice->insurer_credited_amount);
        $this->assertSame(228.0, $invoice->due(), 'the patient: 328 less 100');
        $this->assertSame(912.0, $invoice->insurerDue(), 'the insurer: 1,312 less 400');
        $this->assertEquals(8, $invoice->wht_amount, 'the tax follows: 1% of 800');
        $this->assertSame(228.0, $this->ledger('1100'));
        $this->assertSame(912.0, $this->ledger('1110'));
    }

    public function test_the_part_the_patient_alone_pays_comes_off_his_share_only(): void
    {
        $this->signIn(UserRole::BranchManager);
        $consult = $this->service(500);
        $cream = $this->service(200, 'derm');
        $contract = $this->insurer('Allianz');
        \App\Models\ContractService::create(['company_id' => $this->company->id, 'contract_id' => $contract->id, 'service_id' => $cream->id, 'price' => null, 'covered' => false, 'needs_approval' => false]);
        $invoice = $this->insuredInvoice($contract, [[$consult, 1], [$cream, 1]]);
        $this->assertEquals(300, $invoice->patient_share);
        $this->assertEquals(400, $invoice->insurer_share);

        $this->credit($invoice, [[$invoice->lines()->orderBy('id')->get()[1]->id, 1]])->assertSessionHasNoErrors();      // the cream

        $note = CreditNote::firstOrFail();
        $this->assertEquals(200, $note->patient_total);
        $this->assertEquals(0, $note->insurer_total);
        $this->assertEquals([['1100', 0.0, 200.0], ['4040', 200.0, 0.0]], $this->linesOf($note->journal_entry_id));
        $this->assertSame(400.0, $invoice->fresh()->insurerDue());
    }

    public function test_the_whole_pound_rounding_is_applied_again_to_what_is_left(): void
    {
        $this->signIn(UserRole::BranchManager);
        $invoice = $this->insuredInvoice($this->contract, [[$this->service(333), 1], [$this->service(200), 1]]);
        $this->assertEquals(107, $invoice->patient_share, '20% of 533 is 106.6');
        $this->assertEquals(426, $invoice->insurer_share);

        $this->credit($invoice, [[$invoice->lines()->orderBy('id')->get()[1]->id, 1]])->assertSessionHasNoErrors();      // the 200

        $note = CreditNote::firstOrFail();
        $this->assertEquals(40, $note->patient_total, '107 less 67');
        $this->assertEquals(160, $note->insurer_total, '426 less 266');
        $this->assertSame(67.0, $invoice->fresh()->due());
        $this->assertSame(266.0, $invoice->fresh()->insurerDue());
        $this->assertEquals(2.66, $invoice->fresh()->wht_amount);
    }

    public function test_a_patient_who_already_paid_more_than_he_now_owes_is_refunded_or_credited(): void
    {
        $this->signIn(UserRole::BranchManager);
        $this->openShift();
        $invoice = $this->twoLines();
        $this->pay($invoice, ['method' => 'cash', 'amount' => 328])->assertSessionHasNoErrors();                          // he paid all of his share

        $line = $invoice->lines()->orderBy('id')->get()[1]->id;
        $this->credit($invoice, [[$line, 1]])->assertSessionHasErrors('settlement');                                       // 100 of it is now his: how to settle?
        $this->credit($invoice, [[$line, 1]], ['settlement' => 'credit'])->assertSessionHasNoErrors();

        $this->assertEquals(100, CreditNote::firstOrFail()->refund_amount);
        $this->assertSame('paid', $invoice->fresh()->payStatus());
        $this->assertSame(100.0, \App\Services\PatientCredit::balance($invoice->patient_id));
    }

    public function test_an_insured_invoice_in_a_claim_cannot_be_corrected_until_it_is_taken_out(): void
    {
        $this->signIn(UserRole::Owner);
        $invoice = $this->twoLines();
        $this->post_("/claims", ['insurer_id' => $this->contract->insurer_id, 'invoice_ids' => [$invoice->id]]);
        $claim = Claim::firstOrFail();
        $line = $invoice->lines()->orderBy('id')->get()[1]->id;

        $this->credit($invoice, [[$line, 1]])->assertSessionHasErrors('lines');
        $this->assertSame(0, CreditNote::count());
        $this->get("/invoices/{$invoice->id}")->assertInertia(fn (Assert $p) => $p->where('billing.can_credit_note', false));

        // sent, rejected, taken out: now it can be corrected and claimed again for what is right
        $this->post_("/claims/{$claim->id}/submit");
        $ids = $claim->lines()->pluck('id')->all();
        $this->post_("/claims/{$claim->id}/respond", ['answers' => [['claim_invoice_id' => $ids[0], 'approved' => 0, 'reason' => 'The consultation is not covered']]]);
        $this->post_("/claims/{$claim->id}/release", ['claim_invoice_id' => $ids[0]])->assertSessionHasNoErrors();

        $this->credit($invoice, [[$line, 1]])->assertSessionHasNoErrors();
        $again = $this->post_('/claims', ['insurer_id' => $this->contract->insurer_id, 'invoice_ids' => [$invoice->id]]);
        $again->assertSessionHasNoErrors();
        $second = Claim::orderByDesc('id')->firstOrFail();
        $this->assertEquals(912, $second->claimed_amount, 'the corrected amount');

        // and the insurer's payment takes the tax on the corrected share: exactly 8
        $this->post_("/claims/{$second->id}/submit");
        $this->post_("/claims/{$second->id}/respond", ['answers' => [['claim_invoice_id' => $second->lines()->first()->id, 'approved' => 912]]]);
        $this->post_("/claims/{$second->id}/pay", ['method' => 'transfer'])->assertSessionHasNoErrors();
        $this->assertEquals(8, \App\Models\ClaimPayment::firstOrFail()->withheld);
        $this->assertSame(0.0, $this->ledger('1110'));
    }

    public function test_every_line_of_an_insured_invoice_can_be_taken_back(): void
    {
        $this->signIn(UserRole::BranchManager);
        $invoice = $this->twoLines();
        $lines = $invoice->lines()->orderBy('id')->get();

        $this->credit($invoice, [[$lines[0]->id, 1], [$lines[1]->id, 1]])->assertSessionHasNoErrors();

        $note = CreditNote::firstOrFail();
        $this->assertEquals(1640, $note->total);
        $this->assertEquals(328, $note->patient_total);
        $this->assertEquals(1312, $note->insurer_total);
        $invoice->refresh();
        $this->assertSame(0.0, $invoice->due());
        $this->assertSame(0.0, $invoice->insurerDue());
        $this->assertEquals(0, $invoice->wht_amount);
        $this->assertSame(0.0, $this->ledger('1100'));
        $this->assertSame(0.0, $this->ledger('1110'));
        $this->assertSame(0.0, $this->ledger('2100'), 'the VAT is back to nothing too');
    }

    public function test_the_credit_note_page_shows_the_insurers_part(): void
    {
        $this->signIn(UserRole::BranchManager);
        $invoice = $this->twoLines();
        $this->credit($invoice, [[$invoice->lines()->orderBy('id')->get()[1]->id, 1]]);

        $this->get('/credit-notes/'.CreditNote::firstOrFail()->id)->assertInertia(fn (Assert $p) => $p->where('note.total', 500)->where('note.patient_total', 100)->where('note.insurer_total', 400));
    }

    private function post_(string $url, array $body = [])
    {
        Cache::flush();

        return $this->post($url, $body);
    }
}
