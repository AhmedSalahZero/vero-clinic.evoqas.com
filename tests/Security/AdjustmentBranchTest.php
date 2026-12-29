<?php

namespace Tests\Security;

use App\Models\AdjustmentEntry;
use App\Models\Branch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\BillsPatients;
use Tests\Concerns\FillsClinic;
use Tests\TestCase;

/** An adjustment entry (Auditor > Closing) takes a branch of this clinic only. */
class AdjustmentBranchTest extends TestCase
{
    use RefreshDatabase, BillsPatients, FillsClinic;

    protected function tearDown(): void
    {
        $this->stopBilling();
        parent::tearDown();
    }

    public function test_the_branch_of_another_clinic_is_refused(): void
    {
        $this->fillClinic();
        [$who, $url, $body] = $this->forms()['closing.store'];
        $rival = $this->makeCompany(['name' => 'Rival']);
        $theirs = Branch::withoutGlobalScopes()->firstOrCreate(['company_id' => $rival->id], ['name' => 'Theirs', 'code' => 'TH', 'is_active' => true]);
        $send = function ($branch) use ($who, $url, $body) {
            Cache::flush();
            $this->actingAs($who->fresh())->call('POST', $url, ['branch_id' => $branch] + $body, [], $this->filesIn($body));
        };

        $send($this->c['branch2']->id);
        $this->assertSame($this->c['branch2']->id, (int) AdjustmentEntry::withoutGlobalScopes()->latest('id')->value('branch_id'), 'control: a branch of this clinic works');

        $send($theirs->id);
        $this->assertDatabaseMissing('adjustment_entries', ['branch_id' => $theirs->id]);
    }
}
