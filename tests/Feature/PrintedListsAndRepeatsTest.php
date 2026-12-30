<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\JournalEntry;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Services\PayablesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BillsPatients;
use Tests\TestCase;

/** Printing a list brings all its rows, within the same branch; and a refused form is not taken for one that was saved. */
class PrintedListsAndRepeatsTest extends TestCase
{
    use RefreshDatabase, BillsPatients;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBilling();
        PayablesService::ensureCategories($this->company->id);
    }

    protected function tearDown(): void
    {
        $this->stopBilling();
        parent::tearDown();
    }

    private function branch(): int
    {
        return Branch::query()->where('company_id', $this->company->id)->orderBy('id')->value('id');
    }

    private function rows(string $url, string $list): int
    {
        return count($this->get($url)->assertOk()->viewData('page')['props'][$list]['data']);
    }

    public function test_a_printed_list_has_every_row_of_the_filter_and_not_only_one_page(): void
    {
        $this->signIn(UserRole::Owner);
        $supplier = Supplier::create(['company_id' => $this->company->id, 'name' => 'MediSupply', 'is_active' => true]);
        $category = ExpenseCategory::query()->where('company_id', $this->company->id)->value('id');
        foreach (range(1, 31) as $i) {
            $all = ['company_id' => $this->company->id, 'branch_id' => $this->branch(), 'net' => 10, 'series_ym' => 202611, 'seq' => $i];
            Expense::query()->forceCreate($all + ['number' => "E-{$i}", 'expense_date' => '2026-11-02', 'category_id' => $category, 'description' => $i <= 28 ? 'Rent' : 'Water', 'vat' => 0, 'total' => 10, 'paid_from' => 'cash', 'status' => 'posted']);
            SupplierBill::query()->forceCreate($all + ['number' => "B-{$i}", 'supplier_id' => $supplier->id, 'bill_date' => '2026-11-02', 'vat' => 0, 'wht' => 0, 'payable' => 10, 'paid_amount' => 0, 'status' => 'posted']);
            JournalEntry::query()->forceCreate(['company_id' => $this->company->id, 'branch_id' => $this->branch(), 'number' => "J-{$i}", 'date' => '2026-11-02', 'memo' => 'Test']);
        }

        $this->assertSame([25, 31, 28], [$this->rows('/expenses', 'expenses'), $this->rows('/expenses?print=1&page=1', 'expenses'), $this->rows('/expenses?q=Rent&print=1&page=1', 'expenses')]);
        $this->assertSame([25, 31], [$this->rows('/bills', 'bills'), $this->rows('/bills?print=1&page=1', 'bills')]);
        $this->assertSame([30, 31], [$this->rows('/auditor/journal?from=2026-11-01&to=2026-11-30', 'entries'), $this->rows('/auditor/journal?from=2026-11-01&to=2026-11-30&print=1&page=1', 'entries')]);
    }

    public function test_the_excel_file_of_the_suppliers_tab_holds_the_suppliers(): void
    {
        $this->signIn(UserRole::Owner);
        $supplier = Supplier::create(['company_id' => $this->company->id, 'name' => 'MediSupply', 'phone' => '0100200300', 'is_active' => true]);
        SupplierBill::query()->forceCreate(['company_id' => $this->company->id, 'branch_id' => $this->branch(), 'net' => 750, 'series_ym' => 202611, 'seq' => 1, 'number' => 'B-1', 'supplier_id' => $supplier->id, 'bill_date' => '2026-11-02', 'vat' => 0, 'wht' => 0, 'payable' => 750, 'paid_amount' => 0, 'status' => 'posted']);
        $sheet = function (string $url): string {
            $file = tempnam(sys_get_temp_dir(), 'x');
            file_put_contents($file, $this->get($url)->assertOk()->getContent());
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($file));
            $text = implode('', array_map(fn (int $i) => $zip->getFromIndex($i), range(0, $zip->numFiles - 1)));
            unlink($file);

            return $text;
        };

        $suppliers = $sheet('/bills?tab=suppliers&export=xlsx');
        $this->assertStringContainsString('0100200300', $suppliers);
        $this->assertStringContainsString('750', $suppliers);
        $this->assertStringNotContainsString('B-1', $suppliers);
        $this->assertStringContainsString('B-1', $sheet('/bills?tab=bills&export=xlsx'));
    }

    public function test_the_same_form_pressed_again_after_a_refusal_gets_the_reason_again(): void
    {
        $this->signIn(UserRole::Owner);
        $form = ['expense_date' => '2026-11-02', 'category_id' => ExpenseCategory::query()->where('company_id', $this->company->id)->value('id'), 'description' => '', 'net' => 10, 'vat' => false, 'paid_from' => 'cash'];

        foreach ([1, 2] as $press) {
            $this->from('/expenses')->post('/expenses', $form)->assertSessionHasErrors('description')->assertSessionMissing('error');
        }
        $this->from('/expenses')->postJson('/expenses', $form)->assertStatus(422);
        $this->from('/expenses')->postJson('/expenses', $form)->assertStatus(422);
    }

    public function test_the_same_form_pressed_again_after_it_was_saved_is_still_stopped(): void
    {
        $this->signIn(UserRole::Owner);
        $form = ['name' => 'Cotton House'];

        $this->from('/bills')->post('/suppliers', $form)->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->from('/bills')->post('/suppliers', $form)->assertSessionHas('error', __('errors.duplicate_submission'));
        $this->from('/bills')->post('/suppliers', $form)->assertSessionHas('error', __('errors.duplicate_submission'));
        $this->assertSame(1, Supplier::query()->where('name', 'Cotton House')->count());
    }
}
