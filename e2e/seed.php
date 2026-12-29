<?php

/** Records for the journeys, on top of the demo clinic: the same set in Maadi and in Heliopolis, and the cases of a patient who uses both. */

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\FixedAsset;
use App\Models\Investigation;
use App\Models\InvestigationResult;
use App\Models\Patient;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FillsBranches;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (! preg_match('/^vero_clinic_(journey|\w+_test)$/', DB::getDatabaseName())) {
    exit("This writes test records: run it with e2e/reset.sh only.\n");
}

(new class
{
    use FillsBranches;

    private Company $company;

    private function makeUser(UserRole $role, Company $company, array $over): User
    {
        return User::factory()->create(['company_id' => $company->id, 'role' => $role->value, 'password' => getenv('JOURNEY_PASSWORD'), 'email_verified_at' => now()] + $over);
    }

    private function patient(array $over = []): Patient
    {
        return Patient::factory()->create(['company_id' => $this->company->id] + $over);
    }

    public function run(): void
    {
        $this->company = Company::where('name', 'Vero Clinic Group')->firstOrFail();
        $branch = fn (string $code) => Branch::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', $code)->firstOrFail();
        [$this->maadi, $this->helio] = [$branch('MAADI'), $branch('HELI')];
        $this->company->forceFill(['settings' => array_merge((array) $this->company->settings, ['packages_need_payment' => true])])->save();
        User::query()->whereNotNull('company_id')->update(['password' => bcrypt(getenv('JOURNEY_PASSWORD'))]);

        $here = $this->fillBranch($this->maadi);
        $there = $this->fillBranch($this->helio);
        $this->pinned(UserRole::BranchManager, $this->helio, ['name' => 'Manager Heliopolis', 'email' => 'branch-helio@veroclinics.test', 'permissions' => collect(\App\Support\Navigation::allDefaults())->flatten()->unique()->values()->all()]);
        $this->pinned(UserRole::BranchManager, $this->maadi, ['name' => 'Manager Everything', 'email' => 'branch-all@veroclinics.test', 'permissions' => collect(\App\Support\Navigation::allDefaults())->flatten()->unique()->values()->all()]);
        User::where('email', 'cashier@veroclinics.test')->update(['permissions' => json_encode(['patients', 'invoices', 'packages', 'cashier'])]);   // what the owner does on the users screen after the release

        // a patient of Heliopolis who comes to Maadi: an invoice with 200 of 300 left, a cancelled one, a half-paid package
        $hany = $this->patient(['branch_id' => $this->helio->id, 'name' => 'Hany Fawzy', 'name_ar' => 'هاني فوزي', 'payer_type' => 'cash']);
        $this->invoiceIn($this->helio, $hany, 300, ['number' => 'INV-HELIO-1', 'paid_amount' => 100, 'invoice_date' => today()]);
        $this->invoiceIn($this->helio, $hany, 300, ['number' => 'INV-HELIO-2', 'status' => 'cancelled', 'invoice_date' => today()]);
        $sold = $this->invoiceIn($this->helio, $hany, 1800, ['number' => 'INV-HELIO-PK', 'paid_amount' => 900, 'invoice_date' => today()]);
        $this->packageIn($this->helio, $hany, $sold, ['number' => 'PK-HELIO-1', 'name' => 'Laser sessions', 'name_ar' => 'جلسات ليزر', 'sessions_used' => 3, 'sold_on' => today()]);

        $doctor = $there[User::class];
        $visit = $this->row(Visit::class, ['branch_id' => $this->helio->id, 'patient_id' => $hany->id, 'doctor_id' => $doctor->id, 'visit_date' => today(), 'status' => 'open', 'chief_complaint' => 'Back pain for two weeks']);
        $test = $this->row(Investigation::class, ['branch_id' => $this->helio->id, 'visit_id' => $visit->id, 'patient_id' => $hany->id, 'service_id' => $there[\App\Models\Service::class]->id, 'kind' => 'lab', 'name' => 'CBC', 'name_ar' => 'صورة دم', 'requested_at' => now(), 'status' => 'requested', 'number' => 'LB-HELIO-1']);

        // an asset the branches share
        $this->row(FixedAsset::class, ['branch_id' => null, 'name' => 'Shared generator', 'name_ar' => 'مولد مشترك', 'purchase_date' => '2026-10-01', 'cost' => 5000, 'life_months' => 60, 'start_month' => '2026-10']);

        // the owner booked the Heliopolis doctor in Maadi: one today, one missed
        foreach ([['15:00', 'booked'], ['09:00', 'noshow']] as [$time, $status]) {
            Appointment::factory()->create(['company_id' => $this->company->id, 'branch_id' => $this->maadi->id, 'patient_id' => $hany->id, 'doctor_id' => $doctor->id, 'status' => $status, 'starts_at' => today()->toDateString()." {$time}", 'ends_at' => today()->toDateString().' '.substr($time, 0, 3).'20']);
        }

        // a doctor who moved from Heliopolis to Maadi: a booking, somebody waiting for him and a finished visit are still there
        $nadia = $this->patient(['branch_id' => $this->helio->id, 'name' => 'Nadia Samir', 'name_ar' => 'نادية سمير', 'payer_type' => 'cash']);
        $moved = $this->pinned(UserRole::Doctor, $this->maadi, ['name' => 'Dr. Moved', 'email' => 'doctor-moved@veroclinics.test']);
        Appointment::factory()->create(['company_id' => $this->company->id, 'branch_id' => $this->helio->id, 'patient_id' => $nadia->id, 'doctor_id' => $moved->id, 'status' => 'booked', 'starts_at' => today()->toDateString().' 16:00', 'ends_at' => today()->toDateString().' 16:20']);
        // and a booking in Maadi, which cannot be checked in while she waits in Heliopolis
        Appointment::factory()->create(['company_id' => $this->company->id, 'branch_id' => $this->maadi->id, 'patient_id' => $nadia->id, 'doctor_id' => $here[User::class]->id, 'status' => 'booked', 'starts_at' => today()->toDateString().' 16:30', 'ends_at' => today()->toDateString().' 16:50']);
        $this->row(\App\Models\QueueEntry::class, ['branch_id' => $this->helio->id, 'patient_id' => $nadia->id, 'doctor_id' => $moved->id, 'queue_date' => today(), 'status' => 'waiting', 'arrived_at' => now()]);
        $done = $this->row(Visit::class, ['branch_id' => $this->helio->id, 'patient_id' => $nadia->id, 'doctor_id' => $moved->id, 'visit_date' => today()->subDays(5), 'status' => 'finished', 'finished_at' => now()->subDays(5), 'chief_complaint' => 'Knee pain']);

        // a cashier who moved and left a shift open, and an asset Heliopolis paid for that moved
        $this->shiftIn($this->helio, $this->pinned(UserRole::Cashier, $this->maadi, ['name' => 'Cashier Moved', 'email' => 'cashier-moved@veroclinics.test']), ['opened_at' => now()->subDays(2)]);
        $paid = \App\Services\JournalService::post($this->company->id, today()->toDateString(), 'Bought a bed', [['account' => '3000', 'debit' => 1200, 'credit' => 0], ['account' => '1000', 'debit' => 0, 'credit' => 1200]], null, $this->helio->id);
        $bed = $this->row(FixedAsset::class, ['branch_id' => $this->maadi->id, 'name' => 'Moved bed', 'purchase_date' => today(), 'cost' => 1200, 'life_months' => 60, 'start_month' => today()->addMonth()->format('Y-m'), 'purchase_entry_id' => $paid->id]);
        $own = $this->row(FixedAsset::class, ['branch_id' => $this->maadi->id, 'name' => 'Own bed', 'purchase_date' => today(), 'cost' => 1200, 'life_months' => 60, 'start_month' => today()->addMonth()->format('Y-m')]);
        echo json_encode(['maadi_id' => $this->maadi->id, 'done' => $done->id, 'bed' => $bed->id, 'own' => $own->id, 'patient' => $hany->id, 'visit' => $visit->id, 'test' => $test->id, 'doctor' => $doctor->id,
            'helio' => collect($there)->map(fn ($r) => $r->id)->mapWithKeys(fn ($id, $c) => [class_basename($c) => $id])]), "\n";
    }
})->run();
