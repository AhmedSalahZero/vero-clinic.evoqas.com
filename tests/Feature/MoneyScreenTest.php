<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\JournalEntry;
use App\Models\MoneyMovement;
use App\Models\User;
use App\Services\JournalService;
use App\Support\JournalSources;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BillsPatients;
use Tests\TestCase;

/**
 * The "Cash and bank" screen through its addresses: what it sends, what it refuses, and who may use it. The entries are worked out in MoneyMovementsTest.
 * On 1 October the first branch holds 30,000 in cash and the clinic 50,000 in the bank. Payroll held back 2,975, 400 and 150.
 */
class MoneyScreenTest extends TestCase
{
    use RefreshDatabase, BillsPatients;

    private User $owner;

    private int $main;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBilling();
        $this->main = Branch::query()->where('company_id', $this->company->id)->value('id');
        $this->entry(['1000' => 30000, '3000' => -30000]);
        $this->entry(['1010' => 50000, '3000' => -50000]);
        $this->entry(['5200' => 1650, '5210' => 1875, '2210' => -2975, '2220' => -400, '2230' => -150]);
        $this->owner = $this->signIn(UserRole::Owner);
    }

    protected function tearDown(): void
    {
        $this->stopBilling();
        parent::tearDown();
    }

    private function entry(array $lines, ?int $branch = null): void
    {
        JournalService::post($this->company->id, '2026-10-01', 'Stage', array_map(fn ($code, $v) => ['account' => (string) $code, 'debit' => max(0, $v), 'credit' => max(0, -$v)], array_keys($lines), $lines), null, $branch ?? $this->main);
    }

    private function dokki(float $cash = 5000): int
    {
        $id = Branch::factory()->create(['company_id' => $this->company->id, 'name' => 'Dokki', 'code' => 'DOK'])->id;
        $this->entry(['1000' => $cash, '3000' => -$cash], $id);

        return $id;
    }

    private function send(array $over = [])
    {
        Cache::flush();

        return $this->post('/money', $over + ['kind' => 'to_bank', 'amount' => 1000, 'moved_on' => '2026-11-02', 'place' => 'cash', 'branch_id' => $this->main]);
    }

    private function saved(array $over = []): MoneyMovement
    {
        $this->send($over)->assertSessionHasNoErrors()->assertRedirect('/money');

        return MoneyMovement::withoutGlobalScopes()->latest('id')->firstOrFail();
    }

    private function cancel(MoneyMovement $m, array $over = [])
    {
        Cache::flush();

        return $this->post("/money/{$m->id}/void", $over + ['reason' => 'Mistake']);
    }

    public static function kinds(): array
    {
        return [
            'cash to the bank'  => ['to_bank', null, [['1000', 0.0, 100.0], ['1010', 100.0, 0.0]]],
            'bank to cash'      => ['to_cash', null, [['1000', 100.0, 0.0], ['1010', 0.0, 100.0]]],
            'the owner takes'   => ['owner_out', 'cash', [['1000', 0.0, 100.0], ['3200', 100.0, 0.0]]],
            'the owner puts in' => ['owner_in', 'bank', [['1010', 100.0, 0.0], ['3100', 0.0, 100.0]]],
            'insurance'         => ['insurance', 'bank', [['1010', 0.0, 100.0], ['2210', 100.0, 0.0]]],
            'tax on salaries'   => ['salary_tax', 'bank', [['1010', 0.0, 100.0], ['2220', 100.0, 0.0]]],
            'other deductions'  => ['deductions', 'cash', [['1000', 0.0, 100.0], ['2230', 100.0, 0.0]]],
        ];
    }

    #[DataProvider('kinds')]
    public function test_every_kind_is_recorded_listed_and_cancelled_from_the_screen(string $kind, ?string $place, array $lines): void
    {
        $m = $this->saved(['kind' => $kind, 'place' => $place, 'amount' => 100, 'reference' => 'TR-9', 'note' => 'By hand']);
        $this->assertSame($lines, $this->linesOf($m->journal_entry_id));
        $this->assertSame($this->main, $m->branch_id);

        $this->get('/money')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Money/Index')->has('movements.data', 1)
            ->where('movements.data.0.number', $m->number)->where('movements.data.0.kind', $kind)->where('movements.data.0.amount', fn ($v) => (float) $v === 100.0)
            ->where('movements.data.0.reference', 'TR-9')->where('movements.data.0.note', 'By hand')->where('movements.data.0.by', $this->owner->name)->where('movements.data.0.status', 'posted'));

        $this->cancel($m)->assertSessionHasNoErrors()->assertRedirect('/money');
        $this->assertSame('voided', $m->refresh()->status);
        $this->assertSame(array_map(fn ($l) => [$l[0], $l[2], $l[1]], $lines), $this->linesOf(JournalEntry::query()->where('reverses_id', $m->journal_entry_id)->value('id')));
    }

    public function test_the_tiles_show_the_cash_the_bank_and_what_is_still_owed(): void
    {
        $this->get('/money')->assertInertia(fn (Assert $p) => $p->where('balances', ['cash' => 30000, 'bank' => 50000])->where('owed', ['insurance' => 2975, 'salary_tax' => 400, 'deductions' => 150])->where('all_branches', false));

        $dokki = $this->dokki();
        $this->saved(['kind' => 'insurance', 'place' => 'bank', 'amount' => 975]);
        $this->get('/money')->assertInertia(fn (Assert $p) => $p->where('balances', ['cash' => 35000, 'bank' => 49025])->where('owed.insurance', 2000)->where('all_branches', true)->has('branch_list', 2));
        $this->withSession(['branch_id' => $dokki])->get('/money')->assertInertia(fn (Assert $p) => $p->where('balances.cash', 5000)->where('all_branches', false));
    }

    public static function wrong(): array
    {
        return [
            'nothing'               => [['amount' => 0], 'amount'],
            'less than nothing'     => [['amount' => -5], 'amount'],
            'letters'               => [['amount' => 'abc'], 'amount'],
            'no amount'             => [['amount' => null], 'amount'],
            'more than the cash'    => [['amount' => 30000.01], 'amount'],
            'an unknown kind'       => [['kind' => 'gift'], 'kind'],
            'no kind'               => [['kind' => null], 'kind'],
            'no place'              => [['kind' => 'owner_out', 'place' => null], 'place'],
            'a place that is none'  => [['kind' => 'owner_out', 'place' => 'wallet'], 'place'],
            'tomorrow'              => [['moved_on' => '2026-11-03'], 'moved_on'],
            'no date'               => [['moved_on' => ''], 'moved_on'],
            'a branch of nobody'    => [['branch_id' => 999999], 'branch_id'],
            'a long reference'      => [['reference' => 'REFERENCE_101'], 'reference'],
        ];
    }

    #[DataProvider('wrong')]
    public function test_a_wrong_field_is_refused_under_that_field_and_nothing_is_saved(array $over, string $field): void
    {
        if (($over['reference'] ?? null) === 'REFERENCE_101') {
            $over['reference'] = str_repeat('9', 101);
        }
        $this->send($over)->assertSessionHasErrors($field);
        $this->assertSame(0, MoneyMovement::query()->count());
        $this->assertEqualsWithDelta(30000, $this->ledger('1000'), 0.001);
    }

    public function test_nothing_is_dated_before_the_opening_day_and_the_day_itself_is_accepted(): void
    {
        $other = $this->makeCompany();
        $branch = Branch::factory()->create(['company_id' => $other->id])->id;
        $this->actingAs($this->makeUser(UserRole::Owner, $other));
        $this->post('/opening-balances', ['as_of' => '2026-10-15', 'cash' => [['branch_id' => $branch, 'amount' => 5000]]])->assertSessionHasNoErrors();

        $in = ['kind' => 'owner_in', 'place' => 'bank', 'branch_id' => $branch];
        $this->send($in + ['moved_on' => '2026-10-14'])->assertSessionHasErrors(['moved_on' => __('ui.mv_before_start', ['date' => '2026-10-15'])]);
        $this->assertSame(0, MoneyMovement::query()->count());
        $this->send($in + ['moved_on' => '2026-10-15'])->assertSessionHasNoErrors();
        $this->assertSame(1, MoneyMovement::query()->count());
    }

    public function test_pressing_twice_records_one_movement(): void
    {
        Cache::flush();
        $body = ['kind' => 'to_bank', 'amount' => 1000, 'moved_on' => '2026-11-02', 'branch_id' => $this->main];
        $this->post('/money', $body);
        $this->post('/money', $body);

        $this->assertSame(1, MoneyMovement::query()->count());
        $this->assertEqualsWithDelta(29000, $this->ledger('1000'), 0.001);
    }

    public function test_cancelling_needs_a_reason_and_happens_once(): void
    {
        $m = $this->saved();
        $this->cancel($m, ['reason' => ''])->assertSessionHasErrors('reason');
        $this->cancel($m, ['reason' => 'ab'])->assertSessionHasErrors('reason');
        $this->assertSame('posted', $m->refresh()->status);

        $this->cancel($m)->assertSessionHasNoErrors();
        $this->cancel($m)->assertSessionHasErrors('reason');
        $this->assertEqualsWithDelta(30000, $this->ledger('1000'), 0.001);
    }

    public function test_the_page_says_what_every_place_holds_and_the_safe_is_not_a_limit(): void
    {
        $cashier = $this->makeUser(UserRole::Cashier, $this->company);
        $this->actingAs($cashier);
        $shift = $this->openShift(10000);
        $this->actingAs($this->owner);

        $this->get('/money')->assertInertia(fn (Assert $p) => $p->where("safes.{$this->main}", 20000)->where('drawers.0.left', 10000)->where('drawers.0.id', fn ($v) => (string) $v === (string) $shift->id));
        $this->send(['amount' => 9500])->assertSessionHasErrors(['drawer' => __('ui.px_drawer_needed')]);
        $this->assertSame(0, MoneyMovement::query()->count());

        $this->saved(['amount' => 20500, 'drawer' => 'safe']);                                           // the page warns, the clinic decides
        $this->assertEqualsWithDelta(9500, $this->ledger('1000'), 0.001);
    }

    public function test_a_movement_cancelled_after_its_shift_closed_asks_what_happened_to_the_money(): void
    {
        $cashier = $this->makeUser(UserRole::Cashier, $this->company);
        $this->actingAs($cashier);
        $shift = $this->openShift(10000);
        $this->actingAs($this->owner);
        $m = $this->saved(['amount' => 4000, 'drawer' => (string) $shift->id]);
        Cache::flush();
        $this->actingAs($cashier)->post("/cashier/shifts/{$shift->id}/close", ['counted_cash' => 6000])->assertSessionHasNoErrors();
        $this->actingAs($this->owner);

        $this->get('/money')->assertInertia(fn (Assert $p) => $p->where('movements.data.0.drawer_closed', true)->where('movements.data.0.shift', $shift->number));
        $this->cancel($m)->assertSessionHasErrors('money');
        $this->cancel($m, ['money' => 'lost'])->assertSessionHasErrors('money');
        $this->cancel($m, ['money' => 'returned'])->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(30000, $this->ledger('1000'), 0.001);
    }

    // ── who ─────────────────────────────────────────────────────────────

    public function test_who_opens_the_screen(): void
    {
        foreach ([[UserRole::Accountant, 200], [UserRole::BranchManager, 200], [UserRole::Doctor, 403], [UserRole::Auditor, 403], [UserRole::Cashier, 403], [UserRole::Receptionist, 403]] as [$role, $status]) {
            $this->signIn($role);
            $this->get('/money')->assertStatus($status);
            if ($status === 403) {
                $this->send()->assertForbidden();
            }
        }
        $this->assertSame(0, MoneyMovement::query()->count());
    }

    public function test_a_branch_manager_sees_and_moves_only_between_the_cash_of_the_branch_and_the_bank(): void
    {
        $dokki = $this->dokki();
        $owners = $this->saved(['kind' => 'owner_out', 'place' => 'cash', 'amount' => 300]);
        $elsewhere = $this->saved(['branch_id' => $dokki, 'amount' => 200]);
        $entry = JournalEntry::query()->whereKey($owners->journal_entry_id)->get();
        $this->assertSame('/money', JournalSources::describe($entry)[$owners->journal_entry_id]['url']);

        $this->actingAs($this->makeUser(UserRole::BranchManager, $this->company, ['branch_id' => $this->main]));
        $this->send(['kind' => 'owner_out'])->assertForbidden();
        $this->send(['branch_id' => $dokki])->assertSessionHasErrors('branch_id');
        $this->cancel($owners)->assertForbidden();
        $this->cancel($elsewhere)->assertNotFound();
        $mine = $this->saved(['amount' => 500]);

        $this->get('/money')->assertInertia(fn (Assert $p) => $p->where('kinds', ['to_bank', 'to_cash'])->where('owed', [])->has('branch_list', 1)->has('movements.data', 1)->where('movements.data.0.number', $mine->number)->where('balances.cash', 29200));
        $this->get('/money?kind=owner_out')->assertInertia(fn (Assert $p) => $p->has('movements.data', 1)->where('filters.kind', ''));
        $this->assertSame([$mine->number], $this->excel('/money?export=xlsx'));
        $this->assertNull(JournalSources::describe($entry)[$owners->journal_entry_id]['url'], 'no link to what his list hides');
    }

    /** @return array<int, string> the numbers in the file, in its order */
    private function excel(string $url): array
    {
        $file = tempnam(sys_get_temp_dir(), 'mv');
        file_put_contents($file, $this->get($url)->assertOk()->getContent());
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($file) === true, "{$url} did not answer with an Excel file");
        $text = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $text .= $zip->getFromIndex($i);
        }
        unlink($file);
        preg_match_all('/MV-\d{4}-\d{2}-\d{5}/', $text, $found);

        return $found[0];
    }

    public function test_the_list_is_filtered_and_the_file_follows_it(): void
    {
        $a = $this->saved(['amount' => 100, 'moved_on' => '2026-10-20', 'reference' => 'SLIP-7']);
        $b = $this->saved(['kind' => 'to_cash', 'amount' => 200]);
        $c = $this->saved(['kind' => 'owner_in', 'place' => 'bank', 'amount' => 300]);
        $this->cancel($c)->assertSessionHasNoErrors();

        foreach (['' => [$c, $b, $a], 'kind=to_cash' => [$b], 'q=SLIP' => [$a], "q={$b->number}" => [$b], 'from=2026-11-01' => [$c, $b], 'to=2026-10-31' => [$a], 'status=voided' => [$c]] as $query => $want) {
            $numbers = array_column($want, 'number');
            $this->get("/money?{$query}")->assertInertia(fn (Assert $p) => $p->where('movements.data', fn ($d) => collect($d)->pluck('number')->all() === $numbers));
            $this->assertSame($numbers, $this->excel("/money?{$query}&export=xlsx"), $query);
        }
        $this->get('/money?export=xlsx&lang=ar')->assertOk();
    }

    public function test_another_clinic_sees_nothing_and_cannot_cancel(): void
    {
        $m = $this->saved();
        $this->actingAs($this->makeUser(UserRole::Owner, $this->makeCompany()));

        $this->get('/money')->assertInertia(fn (Assert $p) => $p->has('movements.data', 0)->where('balances.bank', 0));
        $this->cancel($m)->assertNotFound();
        $this->assertSame('posted', MoneyMovement::withoutGlobalScopes()->findOrFail($m->id)->status);
    }

    public function test_recording_and_cancelling_are_written_in_the_audit_log(): void
    {
        $m = $this->saved();
        $this->cancel($m);

        $this->assertSame([1, 1], [AuditLog::query()->where('event', 'money.recorded')->count(), AuditLog::query()->where('event', 'money.voided')->count()]);
    }
}
