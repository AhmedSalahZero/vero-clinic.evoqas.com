<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Cash and bank: money moved between the two, the owner's money, and paying over what payroll held back. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('money_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('number', 30);
            $table->unsignedInteger('series_ym');
            $table->unsignedInteger('seq');
            $table->string('kind', 12);                                // to_bank | to_cash | owner_out | owner_in | insurance | salary_tax | deductions
            $table->date('moved_on');
            $table->decimal('amount', 14, 2);
            $table->string('place', 4);                                // cash | bank: where the money came from (owner_in: where it went)
            $table->foreignId('shift_id')->nullable()->constrained('cashier_shifts')->nullOnDelete();   // the drawer the cash was taken from
            $table->string('reference', 100)->nullable();
            $table->string('note')->nullable();
            $table->string('status', 10)->default('posted');           // posted | voided
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'number']);
            $table->unique(['company_id', 'series_ym', 'seq']);
            $table->index(['company_id', 'moved_on']);
        });

        // Who has a stored list of screens does not get a new one by his role.
        $this->lists(fn (array $list) => in_array('expenses', $list, true) && ! in_array('money', $list, true) ? [...$list, 'money'] : $list);
    }

    public function down(): void
    {
        $this->lists(fn (array $list) => array_values(array_diff($list, ['money'])));

        Schema::dropIfExists('money_movements');
    }

    private function lists(callable $change): void
    {
        foreach (DB::table('users')->whereNotNull('permissions')->whereIn('role', ['accountant', 'branch_manager'])->get(['id', 'permissions']) as $u) {
            $list = json_decode((string) $u->permissions, true);
            if (is_array($list) && ($new = $change($list)) !== $list) {
                DB::table('users')->where('id', $u->id)->update(['permissions' => json_encode($new)]);
            }
        }
    }
};
