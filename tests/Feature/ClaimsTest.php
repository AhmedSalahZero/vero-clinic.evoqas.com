<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AccountingPeriod;
use App\Models\Claim;
use App\Models\ClaimInvoice;
use App\Models\ClaimPayment;
use App\Models\Company;
use App\Models\Insurer;
use App\Models\InsurerContract;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BillsPatients;
use Tests\TestCase;

/**
 * Phase 5, step 4 — insurance claims: batches, the insurer's answer, payments with withholding tax, write-offs, release and
 * resubmission, and the aging of what insurers owe. "Now" is Monday 2 Nov 2026. Copay 20%: a laser of 1,000 + 14% VAT is 1,140, the
 * insurer owes 912 and 1% withholding tax is 8; a consultation of 500 leaves the insurer 400 and the tax 4.
 */
class ClaimsTest extends TestCase
{
    use RefreshDatabase, BillsPatients;

    private InsurerContract $contract;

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

    // ── helpers ────────────────────────────────────────────────────────

    /** An issued insured invoice: a laser (insurer owes 912, tax 8) or a consultation (insurer owes 400, tax 4). */
    private function laser(array $extra = [], ?InsurerContract $c = null): Invoice
    {
        return $this->insuredInvoice($c ?? $this->contract, [[$this->service(1000, 'derm', true), 1]], $extra);
    }

    private function consult(?InsurerContract $c = null): Invoice
    {
        return $this->insuredInvoice($c ?? $this->contract, [[$this->service(500), 1]]);
    }

    private function post_(string $url, array $body = [])
    {
        Cache::flush();

        return $this->post($url, $body);
    }

    /** @param array<int, Invoice> $invoices */
    private function claim(array $invoices, ?InsurerContract $c = null, array $extra = []): Claim
    {
        $this->post_('/claims', array_merge(['insurer_id' => ($c ?? $this->contract)->insurer_id, 'invoice_ids' => collect($invoices)->pluck('id')->all()], $extra))->assertSessionHasNoErrors();

        return Claim::query()->latest('id')->firstOrFail();
    }

    private function send(Claim $claim, array $body = []): Claim
    {
        $this->post_("/claims/{$claim->id}/submit", $body)->assertSessionHasNoErrors();

        return $claim->refresh();
    }

    /** The insurer's answer: one [approved, reason] for each invoice of the claim, in order. */
    private function answer(Claim $claim, array $answers)
    {
        $ids = $claim->lines()->orderBy('sort')->pluck('id')->all();

        return $this->post_("/claims/{$claim->id}/respond", ['answers' => collect($answers)->map(fn ($a, $i) => ['claim_invoice_id' => $ids[$i], 'approved' => $a[0], 'reason' => $a[1] ?? null])->all()]);
    }

    /** A claim sent and answered with everything approved. */
    private function approvedClaim(array $invoices): Claim
    {
        $claim = $this->send($this->claim($invoices));
        $this->answer($claim, collect($invoices)->map(fn ($i) => [$i->insurerDue()])->all())->assertSessionHasNoErrors();

        return $claim->refresh();
    }

    private function insurerPays(Claim $claim, array $body = [])
    {
        return $this->post_("/claims/{$claim->id}/pay", array_merge(['method' => 'transfer'], $body));
    }

    private function lineIds(Claim $claim): array
    {
        return $claim->lines()->orderBy('sort')->pluck('id')->all();
    }

    private function insurerOwes(): float
    {
        return round(Invoice::query()->get()->sum(fn (Invoice $i) => $i->insurerDue()), 2);
    }

    // ── who ────────────────────────────────────────────────────────────

    public function test_the_claims_screen_is_for_the_admin_the_manager_the_receptionist_and_the_accountant(): void
    {
        foreach ([UserRole::Owner, UserRole::BranchManager, UserRole::Receptionist, UserRole::Accountant] as $role) {
            $this->signIn($role);
            $this->get('/claims')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Claims/Index'));
        }
        foreach ([UserRole::Cashier, UserRole::Doctor, UserRole::Nurse] as $role) {
            $this->signIn($role);
            $this->get('/claims')->assertForbidden();
        }
    }

    public function test_it_needs_the_insurance_module(): void
    {
        $company = $this->makeCompany(['features' => ['insurance' => false]]);
        $this->actingAs($this->makeUser(UserRole::Owner, $company))->get('/claims')->assertForbidden();
    }

    // ── putting a claim together ───────────────────────────────────────

    public function test_only_issued_insured_invoices_that_are_still_owed_can_be_claimed(): void
    {
        $this->signIn(UserRole::Owner);
        $a = $this->laser();
        $other = $this->insurer('Allianz');
        $this->laser([], $other);                                                                                  // another insurer's
        $this->issuedInvoice([[$this->service(300), 1]]);                                                          // self-pay
        $this->post('/invoices', ['patient_id' => $this->insuredPatient($this->contract)->id]);                    // a draft, not issued
        $cancelled = $this->consult();
        $this->post_("/invoices/{$cancelled->id}/cancel", ['reason' => 'Mistake']);

        $r = $this->getJson("/claims/claimable?insurer_id={$this->contract->insurer_id}")->assertOk();

        $this->assertSame([$a->id], collect($r->json('invoices'))->pluck('id')->all());
        $this->assertEquals(912, $r->json('invoices.0.due'));
        $this->assertSame($a->number, $r->json('invoices.0.number'));

        $theirs = Insurer::factory()->create(['company_id' => Company::factory()->create()->id]);
        $this->getJson("/claims/claimable?insurer_id={$theirs->id}")->assertStatus(422);
    }

    public function test_a_claim_batch_starts_as_a_draft_with_what_each_invoice_still_owes(): void
    {
        $this->signIn(UserRole::Owner);
        $a = $this->laser();
        $b = $this->consult();

        $this->post_('/claims', ['insurer_id' => $this->contract->insurer_id, 'invoice_ids' => [$a->id, $b->id], 'reference' => 'BATCH-9', 'notes' => 'October'])
            ->assertSessionHasNoErrors()->assertRedirect('/claims/'.(Claim::firstOrFail()->id));

        $claim = Claim::firstOrFail();
        $this->assertSame('CL-2026-11-00001', $claim->number);
        $this->assertSame('draft', $claim->status);
        $this->assertSame('BATCH-9', $claim->reference);
        $this->assertEquals(1312, $claim->claimed_amount);
        $this->assertEquals([912.0, 400.0], $claim->lines()->orderBy('sort')->get()->map(fn ($l) => (float) $l->claimed)->all());
        $this->assertSame('open', $claim->lines()->first()->state);
        $this->assertNull($claim->lines()->first()->approved);
        $this->assertDatabaseHas('audit_logs', ['event' => 'claim.created', 'subject_id' => $claim->id]);

        $this->getJson("/claims/claimable?insurer_id={$this->contract->insurer_id}")->assertJson(['invoices' => []]);       // nothing left to claim
    }

    public function test_invoices_that_cannot_go_in_a_claim_are_refused_and_nothing_is_made(): void
    {
        $this->signIn(UserRole::Owner);
        $a = $this->laser();
        $this->claim([$a]);
        $other = $this->insurer('Allianz');
        $foreign = $this->laser([], $other);
        $selfPay = $this->issuedInvoice([[$this->service(300), 1]]);
        $this->post('/invoices', ['patient_id' => $this->insuredPatient($this->contract)->id]);
        $draft = Invoice::query()->latest('id')->firstOrFail();
        $ok = $this->consult();
        $before = Claim::count();

        $iid = $this->contract->insurer_id;
        $this->post_('/claims', ['insurer_id' => $iid, 'invoice_ids' => [$a->id]])->assertSessionHasErrors('invoices');                // already in a claim
        $this->post_('/claims', ['insurer_id' => $iid, 'invoice_ids' => [$foreign->id]])->assertSessionHasErrors('invoices');           // another insurer's
        $this->post_('/claims', ['insurer_id' => $iid, 'invoice_ids' => [$selfPay->id]])->assertSessionHasErrors('invoices');
        $this->post_('/claims', ['insurer_id' => $iid, 'invoice_ids' => [$draft->id]])->assertSessionHasErrors('invoices');
        $this->post_('/claims', ['insurer_id' => $iid, 'invoice_ids' => [999999]])->assertSessionHasErrors('invoices');
        $this->post_('/claims', ['insurer_id' => $iid, 'invoice_ids' => [$ok->id, $foreign->id]])->assertSessionHasErrors('invoices');   // one bad invoice spoils the batch
        $this->post_('/claims', ['insurer_id' => $iid, 'invoice_ids' => []])->assertSessionHasErrors('invoice_ids');
        $this->post_('/claims', ['insurer_id' => 999999, 'invoice_ids' => [$ok->id]])->assertSessionHasErrors('insurer_id');
        $theirs = Insurer::factory()->create(['company_id' => Company::factory()->create()->id]);
        $this->post_('/claims', ['insurer_id' => $theirs->id, 'invoice_ids' => [$ok->id]])->assertSessionHasErrors('insurer_id');

        $this->assertSame($before, Claim::count());
    }

    public function test_a_draft_can_be_changed_and_deleted_but_not_after_it_is_sent(): void
    {
        $this->signIn(UserRole::Owner);
        $a = $this->laser();
        $b = $this->consult();
        $claim = $this->claim([$a]);

        $this->post_("/claims/{$claim->id}/add", ['invoice_ids' => [$b->id]])->assertSessionHasNoErrors();
        $this->assertSame(2, $claim->lines()->count());
        $this->assertEquals(1312, $claim->fresh()->claimed_amount);
        $this->post_("/claims/{$claim->id}/add", ['invoice_ids' => [$b->id]])->assertSessionHasErrors('invoices');       // it is in already

        $this->post_("/claims/{$claim->id}/remove", ['invoice_id' => $a->id])->assertSessionHasNoErrors();
        $this->assertSame(1, $claim->lines()->count());
        $this->assertEquals(400, $claim->fresh()->claimed_amount);
        $this->assertFalse($a->fresh()->inClaim(), 'taken out of the draft it is free again');

        $this->delete("/claims/{$claim->id}")->assertRedirect('/claims');
        $this->assertNull(Claim::find($claim->id));
        $this->assertDatabaseHas('audit_logs', ['event' => 'claim.deleted']);

        $sent = $this->send($this->claim([$a]));
        $this->post_("/claims/{$sent->id}/add", ['invoice_ids' => [$b->id]])->assertStatus(422);
        $this->post_("/claims/{$sent->id}/remove", ['invoice_id' => $a->id])->assertStatus(422);
        Cache::flush();
        $this->delete("/claims/{$sent->id}")->assertStatus(422);
    }

    public function test_sending_a_claim_locks_its_invoices(): void
    {
        $this->signIn(UserRole::Owner);
        $a = $this->laser();
        $claim = $this->claim([$a]);

        $this->send($claim, ['reference' => 'INS-4411']);

        $claim->refresh();
        $this->assertSame('submitted', $claim->status);
        $this->assertSame('2026-11-02', $claim->submitted_on->toDateString());
        $this->assertSame('INS-4411', $claim->reference);
        $this->assertNotNull($claim->submitted_by);
        $this->assertDatabaseHas('audit_logs', ['event' => 'claim.submitted', 'subject_id' => $claim->id]);

        $this->assertTrue($a->fresh()->inClaim());
        $this->post_("/invoices/{$a->id}/draft")->assertStatus(422);                                                      // cannot be edited
        $this->post_("/invoices/{$a->id}/cancel", ['reason' => 'x'])->assertStatus(422);                                  // or cancelled
        $this->post_("/invoices/{$a->id}/credit-notes", ['lines' => [['invoice_line_id' => $a->lines()->first()->id, 'quantity' => 1]], 'reason' => 'x'])->assertSessionHasErrors('lines');
        $this->post_("/claims/{$claim->id}/submit")->assertStatus(422);                                                   // and sent once
    }

    public function test_a_claim_with_nothing_in_it_or_a_future_date_is_not_sent(): void
    {
        $this->signIn(UserRole::Owner);
        $a = $this->laser();
        $claim = $this->claim([$a]);

        $this->post_("/claims/{$claim->id}/submit", ['submitted_on' => '2026-12-01'])->assertSessionHasErrors('submitted_on');
        $this->post_("/claims/{$claim->id}/remove", ['invoice_id' => $a->id]);
        $this->post_("/claims/{$claim->id}/submit")->assertSessionHasErrors('invoices');
        $this->assertSame('draft', $claim->fresh()->status);
    }

    public function test_a_sent_claim_can_be_marked_as_under_review_once(): void
    {
        $this->signIn(UserRole::Owner);
        $claim = $this->send($this->claim([$this->laser()]));

        $this->post_("/claims/{$claim->id}/pending")->assertSessionHasNoErrors();
        $this->assertSame('pending', $claim->fresh()->status);
        $this->post_("/claims/{$claim->id}/pending")->assertSessionHasErrors('claim');

        $this->answer($claim, [[912]])->assertSessionHasNoErrors();                                                        // an answer can follow
        $this->assertSame('approved', $claim->fresh()->status);
    }

    // ── the insurer's answer ───────────────────────────────────────────

    public function test_the_insurers_answer_approves_some_and_rejects_the_rest_with_a_reason(): void
    {
        $this->signIn(UserRole::Owner);
        $a = $this->laser();
        $b = $this->consult();
        $claim = $this->send($this->claim([$a, $b]));

        $this->answer($claim, [[912], [0, 'Service not covered']])->assertSessionHasNoErrors();

        $claim->refresh();
        $this->assertSame('approved', $claim->status, 'something is awaiting payment');
        $this->assertEquals(912, $claim->approved_amount);
        $this->assertSame('2026-11-02', $claim->responded_on->toDateString());
        [$one, $two] = $claim->lines()->orderBy('sort')->get();
        $this->assertEquals(912, $one->approved);
        $this->assertNull($one->reason);
        $this->assertEquals(0, $two->approved);
        $this->assertSame('Service not covered', $two->reason);
        $this->assertDatabaseHas('audit_logs', ['event' => 'claim.responded', 'subject_id' => $claim->id]);

        $this->get("/claims/{$claim->id}")->assertInertia(fn (Assert $p) => $p->where('claim.payable', 912)->where('claim.rejected_left', 400)->where('lines.1.can_release', true)->where('lines.0.can_release', false));
        $this->answer($claim, [[912], [400]])->assertSessionHasErrors('claim');                                            // answered once
    }

    public function test_a_claim_the_insurer_rejects_entirely_is_rejected(): void
    {
        $this->signIn(UserRole::Owner);
        $claim = $this->send($this->claim([$this->laser(), $this->consult()]));

        $this->answer($claim, [[0, 'No approval'], [0, 'No approval']])->assertSessionHasNoErrors();

        $this->assertSame('rejected', $claim->fresh()->status);
        $this->assertEquals(0, $claim->fresh()->approved_amount);
    }

    public function test_the_answer_must_be_complete_sensible_and_explained(): void
    {
        $this->signIn(UserRole::Owner);
        $draft = $this->claim([$this->laser()]);
        $this->answer($draft, [[912]])->assertSessionHasErrors('claim');                                                   // not sent yet

        $claim = $this->send($this->claim([$this->laser(), $this->consult()]));
        $ids = $this->lineIds($claim);

        $this->post_("/claims/{$claim->id}/respond", ['answers' => [['claim_invoice_id' => $ids[0], 'approved' => 912]]])->assertSessionHasErrors('answers');                     // one invoice is missing
        $this->answer($claim, [[1000], [400]])->assertSessionHasErrors('answers');                                         // more than claimed
        $this->answer($claim, [[500], [400]])->assertSessionHasErrors('answers');                                          // less, without a reason
        $this->answer($claim, [[-5, 'x'], [400]])->assertSessionHasErrors('answers.0.approved');
        $this->assertSame('submitted', $claim->fresh()->status);
        $this->assertNull($claim->lines()->first()->approved, 'nothing was saved half way');
    }

    // ── the insurer pays ───────────────────────────────────────────────

    public function test_the_insurers_payment_posts_the_bank_the_withholding_tax_and_clears_its_receivable(): void
    {
        $this->signIn(UserRole::Owner);
        $a = $this->laser();
        $this->assertEquals(8, $a->wht_amount);
        $claim = $this->approvedClaim([$a]);

        $this->insurerPays($claim, ['reference' => 'TRX-1'])->assertSessionHasNoErrors();

        $p = ClaimPayment::firstOrFail();
        $this->assertSame('IP-2026-11-00001', $p->number);
        $this->assertSame('posted', $p->status);
        $this->assertSame('transfer', $p->method);
        $this->assertSame('TRX-1', $p->reference);
        $this->assertSame('2026-11-02', $p->received_on->toDateString());
        $this->assertEquals(912, $p->gross);
        $this->assertEquals(8, $p->withheld);
        $this->assertEquals(904, $p->net);
        $this->assertEquals([['1010', 904.0, 0.0], ['1110', 0.0, 912.0], ['1160', 8.0, 0.0]], $this->linesOf($p->journal_entry_id));

        $claim->refresh();
        $this->assertSame('settled', $claim->status);
        $this->assertEquals(912, $claim->paid_amount);
        $this->assertEquals(8, $claim->withheld_amount);
        $this->assertNotNull($claim->closed_at);
        $a->refresh();
        $this->assertEquals(912, $a->insurer_paid_amount);
        $this->assertSame(0.0, $a->insurerDue());
        $this->assertSame(904.0, $this->ledger('1010'));
        $this->assertSame(8.0, $this->ledger('1160'), 'the tax is a receivable from the tax authority');
        $this->assertSame(0.0, $this->ledger('1110'));
        $this->assertDatabaseHas('audit_logs', ['event' => 'claim.payment', 'subject_id' => $p->id]);
    }

    public function test_the_insurer_may_pay_in_parts_and_the_tax_adds_up_exactly(): void
    {
        $this->signIn(UserRole::Owner);
        $claim = $this->approvedClaim([$this->laser()]);

        $this->insurerPays($claim, ['gross' => 500])->assertSessionHasNoErrors();
        $first = ClaimPayment::firstOrFail();
        $this->assertEquals(4.39, $first->withheld);
        $this->assertEquals(495.61, $first->net);
        $this->assertSame('approved', $claim->fresh()->status, 'still waiting for the rest');
        $this->get("/claims/{$claim->id}")->assertInertia(fn (Assert $p) => $p->where('claim.payable', 412)->where('pay_default.gross', 412)->where('pay_default.withheld', 3.61));

        $this->insurerPays($claim, ['gross' => 412])->assertSessionHasNoErrors();
        $second = ClaimPayment::orderByDesc('id')->firstOrFail();
        $this->assertSame('IP-2026-11-00002', $second->number);
        $this->assertEquals(3.61, $second->withheld);
        $this->assertEquals(408.39, $second->net);

        $claim->refresh();
        $this->assertSame('settled', $claim->status);
        $this->assertEquals(8, $claim->withheld_amount, '4.39 + 3.61');
        $this->assertSame(8.0, $this->ledger('1160'));
        $this->assertSame(0.0, $this->ledger('1110'));
    }

    public function test_a_payment_goes_to_the_first_invoice_first(): void
    {
        $this->signIn(UserRole::Owner);
        $a = $this->laser();
        $b = $this->consult();
        $claim = $this->approvedClaim([$a, $b]);

        $this->insurerPays($claim, ['gross' => 1000])->assertSessionHasNoErrors();

        [$one, $two] = $claim->lines()->orderBy('sort')->get();
        $this->assertEquals(912, $one->paid);
        $this->assertEquals(8, $one->withheld);
        $this->assertEquals(88, $two->paid);
        $this->assertEquals(0.88, $two->withheld, '4 × 88 / 400');
        $this->assertSame('approved', $claim->fresh()->status);
        $this->assertEquals(312, Invoice::find($b->id)->insurerDue());
    }

    public function test_the_withholding_tax_can_be_given_by_the_insurers_statement(): void
    {
        $this->signIn(UserRole::Owner);
        $claim = $this->approvedClaim([$this->laser()]);

        $this->insurerPays($claim, ['withheld' => 9])->assertSessionHasNoErrors();

        $p = ClaimPayment::firstOrFail();
        $this->assertEquals(9, $p->withheld);
        $this->assertEquals(903, $p->net);
        $this->assertEquals([['1010', 903.0, 0.0], ['1110', 0.0, 912.0], ['1160', 9.0, 0.0]], $this->linesOf($p->journal_entry_id));
        $this->assertEquals(9, $claim->lines()->first()->withheld);
    }

    public function test_the_rate_on_the_invoice_decides_the_tax(): void
    {
        $this->signIn(UserRole::Owner);
        $a = $this->laser(['wht_rate' => 5]);
        $this->assertEquals(40, $a->wht_amount, '5% of 800');
        $claim = $this->approvedClaim([$a]);

        $this->insurerPays($claim)->assertSessionHasNoErrors();

        $this->assertEquals(40, ClaimPayment::firstOrFail()->withheld);
        $this->assertEquals(872, ClaimPayment::firstOrFail()->net);
    }

    public function test_a_payment_that_is_not_right_is_refused_and_nothing_moves(): void
    {
        $this->signIn(UserRole::Owner);
        $a = $this->laser();
        $b = $this->consult();
        $sent = $this->send($this->claim([$a]));
        $this->insurerPays($sent)->assertSessionHasErrors('gross');                                                        // not answered yet: nothing is awaiting payment

        $claim = $this->approvedClaim([$b]);
        $this->insurerPays($claim, ['gross' => 5000])->assertSessionHasErrors('gross');                                    // more than approved
        $this->insurerPays($claim, ['gross' => 0])->assertSessionHasErrors('gross');
        $this->insurerPays($claim, ['method' => 'cash'])->assertSessionHasErrors('method');
        $this->insurerPays($claim, ['withheld' => 5000])->assertSessionHasErrors('withheld');                              // more than was paid
        $this->insurerPays($claim, ['withheld' => -1])->assertSessionHasErrors('withheld');
        $this->insurerPays($claim, ['received_on' => '2026-12-01'])->assertSessionHasErrors('received_on');                // not in the future

        $this->assertSame(0, ClaimPayment::count());
        $this->assertEquals(0, $claim->lines()->first()->paid);
        $this->assertSame('approved', $claim->fresh()->status);
    }

    public function test_a_payment_into_a_closed_month_is_refused(): void
    {
        $this->signIn(UserRole::Owner);
        $claim = $this->approvedClaim([$this->laser()]);
        $claim->forceFill(['submitted_on' => '2026-10-15'])->save();
        AccountingPeriod::create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 10, 'status' => 'closed']);

        $this->insurerPays($claim, ['received_on' => '2026-10-20'])->assertSessionHasErrors('received_on');
        $this->assertSame(0, ClaimPayment::count());

        $this->insurerPays($claim, ['received_on' => '2026-11-01'])->assertSessionHasNoErrors();                          // an open month is fine, even a day back
        $this->assertSame('2026-11-01', ClaimPayment::firstOrFail()->received_on->toDateString());
    }

    public function test_only_the_admin_the_manager_and_the_accountant_record_money(): void
    {
        $this->signIn(UserRole::Owner);
        $claim = $this->approvedClaim([$this->laser()]);

        $this->signIn(UserRole::Receptionist);
        $this->insurerPays($claim)->assertForbidden();
        $this->post_("/claims/{$claim->id}/writeoff", ['claim_invoice_id' => $this->lineIds($claim)[0], 'amount' => 10, 'reason' => 'x'])->assertForbidden();
        $this->get("/claims/{$claim->id}")->assertInertia(fn (Assert $p) => $p->where('can.pay', false)->where('can.writeoff', false)->where('can.void', false));

        $this->signIn(UserRole::Accountant);
        $this->insurerPays($claim)->assertSessionHasNoErrors();
        $this->get("/claims/{$claim->id}")->assertInertia(fn (Assert $p) => $p->where('can.writeoff', true)->where('can.void', true));
    }

    public function test_a_payment_recorded_by_mistake_is_voided_and_the_invoices_owe_again(): void
    {
        $this->signIn(UserRole::Owner);
        $a = $this->laser();
        $claim = $this->approvedClaim([$a]);
        $this->insurerPays($claim);
        $p = ClaimPayment::firstOrFail();

        $this->post_("/claim-payments/{$p->id}/void", [])->assertSessionHasErrors('reason');
        $this->post_("/claim-payments/{$p->id}/void", ['reason' => 'Wrong claim'])->assertSessionHasNoErrors();

        $p->refresh();
        $this->assertSame('voided', $p->status);
        $this->assertSame('Wrong claim', $p->void_reason);
        $this->assertTrue(\App\Models\JournalEntry::withoutGlobalScopes()->findOrFail($p->journal_entry_id)->isReversed());
        $claim->refresh();
        $this->assertSame('approved', $claim->status, 'awaiting payment again');
        $this->assertEquals(0, $claim->paid_amount);
        $this->assertEquals(0, $claim->withheld_amount);
        $this->assertNull($claim->closed_at);
        $this->assertEquals(912.0, $a->fresh()->insurerDue());
        $this->assertSame(0.0, $this->ledger('1010'));
        $this->assertSame(0.0, $this->ledger('1160'));
        $this->assertSame(912.0, $this->ledger('1110'));
        $this->assertDatabaseHas('audit_logs', ['event' => 'claim.payment_voided', 'subject_id' => $p->id]);

        $this->post_("/claim-payments/{$p->id}/void", ['reason' => 'Again'])->assertStatus(422);
        $this->insurerPays($claim)->assertSessionHasNoErrors();
        $this->assertSame('IP-2026-11-00002', ClaimPayment::orderByDesc('id')->firstOrFail()->number);
        $this->assertSame('settled', $claim->fresh()->status);

        $this->signIn(UserRole::Receptionist);
        $this->post_('/claim-payments/'.ClaimPayment::orderByDesc('id')->firstOrFail()->id.'/void', ['reason' => 'x'])->assertForbidden();
    }

    // ── giving up on money ─────────────────────────────────────────────

    public function test_a_rejected_amount_is_written_off_as_a_claim_rejection_loss(): void
    {
        $this->signIn(UserRole::Accountant);
        $b = $this->consult();
        $claim = $this->send($this->claim([$b]));
        $this->answer($claim, [[0, 'Not covered']]);
        $this->assertSame('rejected', $claim->fresh()->status);
        $line = $claim->lines()->firstOrFail();

        $this->post_("/claims/{$claim->id}/writeoff", ['claim_invoice_id' => $line->id, 'amount' => 400, 'reason' => 'Insurer will not pay'])->assertSessionHasNoErrors();

        $w = \App\Models\ClaimWriteoff::firstOrFail();
        $this->assertEquals(400, $w->amount);
        $this->assertSame('Insurer will not pay', $w->reason);
        $this->assertEquals([['1110', 0.0, 400.0], ['5920', 400.0, 0.0]], $this->linesOf($w->journal_entry_id));
        $this->assertNotNull($b->branch_id);
        $this->assertSame($b->branch_id, \App\Models\JournalEntry::findOrFail($w->journal_entry_id)->branch_id, 'the loss is of the branch of the invoice');
        $claim->refresh();
        $this->assertSame('settled', $claim->status);
        $this->assertEquals(400, $claim->written_off_amount);
        $this->assertEquals(400, $b->fresh()->insurer_written_off_amount);
        $this->assertSame(0.0, $b->fresh()->insurerDue());
        $this->assertSame(400.0, $this->ledger('5920'));
        $this->assertSame(0.0, $this->ledger('1110'));
        $this->assertDatabaseHas('audit_logs', ['event' => 'claim.writeoff', 'subject_id' => $w->id]);
    }

    public function test_a_short_payment_is_written_off_and_settles_the_claim(): void
    {
        $this->signIn(UserRole::Owner);
        $claim = $this->approvedClaim([$this->laser()]);
        $this->insurerPays($claim, ['gross' => 900])->assertSessionHasNoErrors();
        $this->assertEquals(7.89, ClaimPayment::firstOrFail()->withheld);
        $this->assertSame('approved', $claim->fresh()->status);

        $this->post_("/claims/{$claim->id}/writeoff", ['claim_invoice_id' => $this->lineIds($claim)[0], 'amount' => 12, 'reason' => 'Short paid'])->assertSessionHasNoErrors();

        $this->assertSame('settled', $claim->fresh()->status);
        $this->assertSame(0.0, $this->ledger('1110'));
        $this->assertSame(12.0, $this->ledger('5920'));
    }

    public function test_part_of_a_rejection_can_be_written_off_and_the_claim_stays_rejected(): void
    {
        $this->signIn(UserRole::Owner);
        $claim = $this->send($this->claim([$this->consult()]));
        $this->answer($claim, [[0, 'x']]);

        $this->post_("/claims/{$claim->id}/writeoff", ['claim_invoice_id' => $this->lineIds($claim)[0], 'amount' => 150, 'reason' => 'Part'])->assertSessionHasNoErrors();

        $this->assertSame('rejected', $claim->fresh()->status);
        $this->get("/claims/{$claim->id}")->assertInertia(fn (Assert $p) => $p->where('claim.rejected_left', 250)->where('lines.0.outstanding', 250));
    }

    public function test_the_write_off_rules(): void
    {
        $this->signIn(UserRole::Owner);
        $draft = $this->claim([$this->consult()]);
        $this->post_("/claims/{$draft->id}/writeoff", ['claim_invoice_id' => $this->lineIds($draft)[0], 'amount' => 10, 'reason' => 'x'])->assertSessionHasErrors('claim');       // not sent

        $claim = $this->send($this->claim([$this->consult()]));
        $line = $this->lineIds($claim)[0];
        $this->post_("/claims/{$claim->id}/writeoff", ['claim_invoice_id' => $line, 'amount' => 401, 'reason' => 'x'])->assertSessionHasErrors('amount');            // more than is owed
        $this->post_("/claims/{$claim->id}/writeoff", ['claim_invoice_id' => $line, 'amount' => 0, 'reason' => 'x'])->assertSessionHasErrors('amount');
        $this->post_("/claims/{$claim->id}/writeoff", ['claim_invoice_id' => $line, 'amount' => 10, 'reason' => ''])->assertSessionHasErrors('reason');
        $this->post_("/claims/{$claim->id}/writeoff", ['claim_invoice_id' => 999999, 'amount' => 10, 'reason' => 'x'])->assertSessionHasErrors('claim_invoice_id');
        $this->assertSame(0, \App\Models\ClaimWriteoff::count());
    }

    // ── fixing and sending again ───────────────────────────────────────

    public function test_a_rejected_invoice_is_taken_out_corrected_and_claimed_again(): void
    {
        $this->signIn(UserRole::Owner);
        $a = $this->laser();
        $claim = $this->send($this->claim([$a]));
        $this->answer($claim, [[0, 'Missing approval number']]);
        $line = $this->lineIds($claim)[0];

        $this->post_("/claims/{$claim->id}/release", ['claim_invoice_id' => $line])->assertSessionHasNoErrors();

        $this->assertSame('returned', ClaimInvoice::find($line)->state);
        $this->assertSame('cancelled', $claim->fresh()->status, 'no invoice is left in it');
        $this->assertFalse($a->fresh()->inClaim());
        $this->assertDatabaseHas('audit_logs', ['event' => 'claim.released', 'subject_id' => $claim->id]);

        // it can be corrected again: set back to draft, edited, issued
        $this->post_("/invoices/{$a->id}/draft")->assertSessionHasNoErrors();
        $this->post_("/invoices/{$a->id}/issue")->assertSessionHasNoErrors();
        $again = $this->claim([$a->fresh()]);
        $this->assertSame('CL-2026-11-00002', $again->number);
        $this->assertEquals(912, $again->claimed_amount);
    }

    public function test_only_an_invoice_that_was_rejected_completely_can_be_taken_out(): void
    {
        $this->signIn(UserRole::Owner);
        $draft = $this->claim([$this->consult()]);
        $this->post_("/claims/{$draft->id}/release", ['claim_invoice_id' => $this->lineIds($draft)[0]])->assertSessionHasErrors('claim');       // not answered

        $partly = $this->send($this->claim([$this->consult()]));
        $this->answer($partly, [[300, 'Part only']]);
        $this->post_("/claims/{$partly->id}/release", ['claim_invoice_id' => $this->lineIds($partly)[0]])->assertSessionHasErrors('claim_invoice_id');

        $ok = $this->approvedClaim([$this->consult()]);
        $this->post_("/claims/{$ok->id}/release", ['claim_invoice_id' => $this->lineIds($ok)[0]])->assertSessionHasErrors('claim_invoice_id');
    }

    public function test_the_rejected_invoices_can_be_sent_again_in_the_same_claim(): void
    {
        $this->signIn(UserRole::Owner);
        $claim = $this->send($this->claim([$this->laser(), $this->consult()]));
        $this->answer($claim, [[0, 'No approval'], [0, 'No approval']]);

        $this->post_("/claims/{$claim->id}/resubmit")->assertSessionHasNoErrors();

        $claim->refresh();
        $this->assertSame('submitted', $claim->status);
        $this->assertNull($claim->responded_on);
        $this->assertSame([null, null], $claim->lines()->orderBy('sort')->get()->map(fn ($l) => $l->approved === null ? null : (float) $l->approved)->all());
        $this->assertDatabaseHas('audit_logs', ['event' => 'claim.resubmitted', 'subject_id' => $claim->id]);

        $this->answer($claim, [[912], [400]])->assertSessionHasNoErrors();
        $this->assertSame('approved', $claim->fresh()->status);

        $this->post_("/claims/{$claim->id}/resubmit")->assertSessionHasErrors('claim');                                    // only a rejected claim
    }

    public function test_one_paid_and_one_rejected_ends_settled_once_the_rejected_one_is_taken_out(): void
    {
        $this->signIn(UserRole::Owner);
        $a = $this->laser();
        $b = $this->consult();
        $claim = $this->send($this->claim([$a, $b]));
        $this->answer($claim, [[912], [0, 'Not covered']]);
        $this->insurerPays($claim)->assertSessionHasNoErrors();

        $this->assertSame('rejected', $claim->fresh()->status, 'the paid one is done; the rejected one is still open');

        $this->post_("/claims/{$claim->id}/release", ['claim_invoice_id' => $this->lineIds($claim)[1]])->assertSessionHasNoErrors();
        $this->assertSame('settled', $claim->fresh()->status);
        $this->assertTrue($a->fresh()->inClaim(), 'a paid invoice stays locked');
        $this->assertFalse($b->fresh()->inClaim());
    }

    // ── the screens ────────────────────────────────────────────────────

    public function test_the_list_adds_up_filters_and_searches(): void
    {
        $this->signIn(UserRole::Owner);
        [$i1, $i2, $i3, $i4] = [$this->consult(), $this->consult(), $this->consult(), $this->consult()];

        $x = $this->send($this->claim([$i1], null, ['reference' => 'REF-77']));
        $y = $this->send($this->claim([$i2]));
        $this->answer($y, [[400]]);
        $z = $this->send($this->claim([$i3]));
        $this->answer($z, [[0, 'Not covered']]);
        $w = $this->send($this->claim([$i4]), ['submitted_on' => '2026-10-23']);
        $this->answer($w, [[400]]);
        $this->insurerPays($w)->assertSessionHasNoErrors();

        $this->get('/claims')->assertInertia(fn (Assert $p) => $p->where('counts.all', 4)->where('counts.submitted', 1)->where('counts.approved', 1)->where('counts.rejected', 1)->where('counts.settled', 1)
            ->where('tiles.sent', 400)->where('tiles.approved', 400)->where('tiles.rejected', 400)->where('tiles.rejected_count', 1)->where('tiles.collected', 396)->where('tiles.avg_days', 10)->has('insurers', 1)->where('insurers.0.claimable', 0));
        $this->get('/claims?status=approved')->assertInertia(fn (Assert $p) => $p->has('claims.data', 1)->where('claims.data.0.id', $y->id)->where('claims.data.0.payable', 400));
        $this->get('/claims?status=rejected')->assertInertia(fn (Assert $p) => $p->has('claims.data', 1)->where('claims.data.0.note', 'Not covered')->where('claims.data.0.rejected_left', 400));
        $this->get('/claims?q=REF-77')->assertInertia(fn (Assert $p) => $p->has('claims.data', 1)->where('claims.data.0.id', $x->id));
        $this->get('/claims?q=MedNet')->assertInertia(fn (Assert $p) => $p->has('claims.data', 4));
        $this->get('/claims?q='.$w->number)->assertInertia(fn (Assert $p) => $p->has('claims.data', 1)->where('claims.data.0.status', 'settled')->where('claims.data.0.paid', 400));
    }

    public function test_the_claim_page_carries_its_lines_payments_entries_and_what_may_be_done(): void
    {
        $this->signIn(UserRole::Owner);
        $a = $this->laser();
        $claim = $this->approvedClaim([$a]);
        $this->insurerPays($claim, ['gross' => 500]);

        $this->get("/claims/{$claim->id}")->assertOk()->assertInertia(fn (Assert $p) => $p->component('Claims/Show')
            ->where('claim.number', $claim->number)->where('claim.status', 'approved')->where('claim.paid', 500)->where('claim.payable', 412)->where('claim.insurer.name', 'MedNet')
            ->has('lines', 1)->where('lines.0.invoice.number', $a->number)->where('lines.0.paid', 500)->where('lines.0.outstanding', 412)
            ->has('payments', 1)->where('payments.0.number', 'IP-2026-11-00001')->has('entries', 1)->where('entries.0.lines.0.code', '1010')
            ->where('can.pay', true)->where('can.respond', false)->where('can.submit', false)->where('can.edit', false)->where('can.resubmit', false)->where('methods', ['transfer', 'cheque']));
    }

    public function test_the_invoice_page_shows_the_insurers_side(): void
    {
        $this->signIn(UserRole::Owner);
        $a = $this->laser();

        $this->get("/invoices/{$a->id}")->assertInertia(fn (Assert $p) => $p->where('billing.insurer.share', 912)->where('billing.insurer.due', 912)->where('billing.insurer.claim', null)
            ->where('billing.insurer.wht_amount', 8)->where('billing.can_credit_note', true));

        $claim = $this->approvedClaim([$a]);
        $this->insurerPays($claim, ['gross' => 500]);

        $this->get("/invoices/{$a->id}")->assertInertia(fn (Assert $p) => $p->where('billing.insurer.paid', 500)->where('billing.insurer.due', 412)->where('billing.insurer.claim.number', $claim->number)
            ->where('billing.insurer.claim.status', 'approved')->where('billing.can_credit_note', false));
        $this->get('/invoices')->assertInertia(fn (Assert $p) => $p->where('invoices.data.0.insurer_due', 412)->where('tiles.insurers', 412));

        $this->get('/invoices/'.$this->issuedInvoice([[$this->service(100), 1]])->id)->assertInertia(fn (Assert $p) => $p->where('billing.insurer', null));
    }

    // ── aging ──────────────────────────────────────────────────────────

    public function test_the_aging_groups_what_each_insurer_owes_by_how_late_it_is(): void
    {
        $this->signIn(UserRole::Owner);
        $other = $this->insurer('Allianz');

        Carbon::setTestNow('2026-07-04 10:00:00');
        $old = $this->laser();                                           // 912, due 3 Aug: 91 days late
        Carbon::setTestNow('2026-09-02 10:00:00');
        $this->consult();                                                // 400, due 2 Oct: 31 days late
        Carbon::setTestNow('2026-10-02 10:00:00');
        $this->consult($other);                                          // Allianz 400, due 1 Nov: 1 day late
        Carbon::setTestNow('2026-10-03 10:00:00');
        $this->consult();                                                // 400, due today: not late
        Carbon::setTestNow('2026-11-02 10:00:00');
        $this->consult();                                                // 400, due 2 Dec: not due

        $this->get('/claims?tab=aging')->assertOk()->assertInertia(fn (Assert $p) => $p->where('tab', 'aging')->where('aging.as_of', '2026-11-02')
            ->where('aging.buckets', ['current', 'd1_30', 'd31_60', 'd61_90', 'over_90'])
            ->where('aging.rows.0.insurer.name', 'MedNet')->where('aging.rows.0.total', 2112)->where('aging.rows.0.buckets.over_90', 912)->where('aging.rows.0.buckets.d31_60', 400)->where('aging.rows.0.buckets.current', 800)
            ->where('aging.rows.1.insurer.name', 'Allianz')->where('aging.rows.1.total', 400)->where('aging.rows.1.buckets.d1_30', 400)
            ->where('aging.totals.current', 800)->where('aging.totals.d1_30', 400)->where('aging.totals.d31_60', 400)->where('aging.totals.d61_90', 0)->where('aging.totals.over_90', 912)
            ->where('aging.total', 2512)->where('aging.ledger', 2512)->where('aging.difference', 0)->where('aging.unclaimed', 2512));

        $this->claim([$old]);
        $this->get('/claims?tab=aging')->assertInertia(fn (Assert $p) => $p->where('aging.unclaimed', 1600)->where('aging.total', 2512));
        $this->get('/claims')->assertInertia(fn (Assert $p) => $p->where('aging', null));                              // the other tab does not work it out
    }

    public function test_what_is_paid_or_written_off_leaves_the_aging(): void
    {
        $this->signIn(UserRole::Owner);
        $a = $this->consult();
        $b = $this->consult();
        $claim = $this->approvedClaim([$a]);
        $this->insurerPays($claim);

        $this->get('/claims?tab=aging')->assertInertia(fn (Assert $p) => $p->where('aging.total', 400)->where('aging.ledger', 400)->where('aging.difference', 0)->where('aging.rows.0.buckets.current', 400));
    }

    public function test_the_insurers_receivable_in_the_books_always_agrees_with_what_the_invoices_say(): void
    {
        $this->signIn(UserRole::Owner);
        $a = $this->laser();
        $b = $this->consult();
        $c = $this->consult();

        $claim = $this->send($this->claim([$a, $b]));
        $this->answer($claim, [[912], [300, 'Part only']]);
        $this->insurerPays($claim, ['gross' => 500]);                                                                   // 500 of the 912
        $this->post_("/claims/{$claim->id}/writeoff", ['claim_invoice_id' => $this->lineIds($claim)[1], 'amount' => 100, 'reason' => 'Rejected part']);
        $this->post_("/invoices/{$c->id}/credit-notes", ['lines' => [['invoice_line_id' => $c->lines()->first()->id, 'quantity' => 1]], 'reason' => 'Not performed'])->assertSessionHasNoErrors();

        $this->assertSame(712.0, $this->insurerOwes(), '412 + 300 + 0');
        $this->assertSame(712.0, $this->ledger('1110'), 'the books say the same');
        $this->assertSame(328.0, $this->ledger('1100'), 'the patients: 228 + 100 + 0');
    }

    // ── isolation and deletion ─────────────────────────────────────────

    public function test_another_organizations_claims_do_not_exist_for_me(): void
    {
        $other = Company::factory()->create();
        $insurer = Insurer::factory()->create(['company_id' => $other->id]);
        $claim = Claim::create(['company_id' => $other->id, 'number' => 'CL-2026-11-00001', 'series_ym' => 202611, 'seq' => 1, 'insurer_id' => $insurer->id, 'status' => 'approved']);
        $payment = ClaimPayment::create(['company_id' => $other->id, 'claim_id' => $claim->id, 'number' => 'IP-2026-11-00001', 'series_ym' => 202611, 'seq' => 1, 'method' => 'transfer', 'received_on' => '2026-11-02', 'gross' => 1, 'net' => 1]);

        $this->signIn(UserRole::Owner);
        $this->get('/claims')->assertInertia(fn (Assert $p) => $p->has('claims.data', 0));
        $this->get("/claims/{$claim->id}")->assertNotFound();
        $this->post_("/claims/{$claim->id}/submit")->assertNotFound();
        $this->post_("/claims/{$claim->id}/pay", ['method' => 'transfer'])->assertNotFound();
        $this->post_("/claim-payments/{$payment->id}/void", ['reason' => 'x'])->assertNotFound();
    }

    public function test_deleting_an_organization_removes_its_claims(): void
    {
        $this->company->update(['name' => 'Doomed']);
        $this->signIn(UserRole::Owner);
        $claim = $this->approvedClaim([$this->laser()]);
        $this->insurerPays($claim, ['gross' => 900])->assertSessionHasNoErrors();
        $this->post_("/claims/{$claim->id}/writeoff", ['claim_invoice_id' => $this->lineIds($claim)[0], 'amount' => 12, 'reason' => 'Short paid'])->assertSessionHasNoErrors();
        $this->assertSame(1, \App\Models\ClaimWriteoff::count());

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->delete("/platform/organizations/{$this->company->id}", ['confirm_name' => 'Doomed'])->assertSessionHasNoErrors();

        foreach (['claims', 'claim_invoices', 'claim_payments', 'claim_payment_lines', 'claim_writeoffs'] as $table) {
            $this->assertSame(0, DB::table($table)->where('company_id', $this->company->id)->count(), $table);
        }
    }

    public function test_a_payment_cannot_be_dated_before_the_claim_was_sent(): void
    {
        $this->signIn(UserRole::Owner);
        $claim = $this->approvedClaim([$this->laser()]);
        $claim->forceFill(['submitted_on' => '2026-10-28'])->save();

        $this->insurerPays($claim, ['received_on' => '2026-10-10', 'gross' => 100])->assertSessionHasErrors(['received_on' => __('ui.bl_claim_paid_before_sent', ['date' => '2026-10-28'])]);
        $this->assertSame(0, ClaimPayment::count());

        $this->insurerPays($claim, ['received_on' => '2026-10-28', 'gross' => 100])->assertSessionHasNoErrors();        // the same day is fine
        $this->assertSame('2026-10-28', ClaimPayment::firstOrFail()->received_on->toDateString());
    }
}
