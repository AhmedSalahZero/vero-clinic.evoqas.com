<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use App\Support\ImportValues;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * One person who is (or was) treated by the organization. Shared by all its branches.
 * Tenant-scoped like every domain model: a clinic can never see another clinic's patients.
 */
class Patient extends Model
{
    use HasFactory, BelongsToCompany;

    public const PAYERS  = ['cash', 'insurance', 'corporate'];
    public const SOURCES = ['walkin', 'referral', 'facebook', 'google', 'insurance_list'];
    public const BLOOD   = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];

    protected $fillable = [
        'company_id', 'branch_id', 'seq', 'code', 'name', 'name_ar', 'gender', 'date_of_birth', 'phone', 'phone_normal',
        'email', 'national_id', 'source', 'address', 'payer_type', 'insurer_id', 'insurer_name', 'member_number', 'card_expiry',
        'blood_group', 'allergies', 'no_known_allergies', 'chronic_conditions', 'surgeries', 'family_history',
        'emergency_contact', 'emergency_details', 'created_by',
    ];

    protected $casts = [
        'date_of_birth' => 'date',
        'card_expiry'   => 'date',
        'seq'           => 'integer',
        'no_known_allergies' => 'boolean',
    ];

    /** The last 10 digits of a phone number — "+20 10 1234 5678" and "010 1234 5678" are the same person. */
    public static function normalizePhone(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', ImportValues::latin((string) $phone));

        return $digits === '' ? null : substr($digits, -10);
    }

    /** The part of a search that can be a phone, ready for `phone_normal`: no spaces, "+20" or leading zero, Arabic digits too. It needs 6+ digits so a patient number is not mistaken for a phone. */
    public static function phoneInSearch(string $q): ?string
    {
        $all = preg_replace('/\D+/', '', ImportValues::latin($q));

        return strlen($all) >= 6 ? ltrim(substr($all, -10), '0') : null;
    }

    /** Next running number for the organization, as P-10001, P-10002 … Call inside a transaction. */
    public static function nextNumber(int $companyId): array
    {
        // Lock the organization row so two people registering at once cannot get the same number.
        Company::query()->whereKey($companyId)->lockForUpdate()->first();

        $seq = ((int) DB::table('patients')->where('company_id', $companyId)->max('seq')) + 1;

        return [$seq, 'P-'.(10000 + $seq)];
    }

    public function getAgeAttribute(): ?int
    {
        return $this->date_of_birth?->age;
    }

    /**
     * The age as it is said: years from the first birthday, months in the first year, days in the first month.
     *
     * @return array{n: int, unit: string}|null
     */
    public function ageIn(): ?array
    {
        if (! $born = $this->date_of_birth?->startOfDay()) {
            return null;
        }

        foreach (['year' => 'diffInYears', 'month' => 'diffInMonths'] as $unit => $between) {
            if ($n = (int) $born->{$between}(today())) {
                return ['n' => $n, 'unit' => $unit];
            }
        }

        return ['n' => (int) $born->diffInDays(today()), 'unit' => 'day'];
    }

    /** Name in the requested language, falling back to the other one. */
    public function displayName(string $locale = 'en'): string
    {
        return $locale === 'ar' ? ($this->name_ar ?: $this->name ?: '') : ($this->name ?: $this->name_ar ?: '');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** Who pays now, for the name in Arabic; `insurer_name` stays as it was on the day of the link. */
    public function insurer(): BelongsTo
    {
        return $this->belongsTo(Insurer::class);
    }

    /** Every period of "who pays", newest first. The one without an end date is current. */
    public function payers(): HasMany
    {
        return $this->hasMany(PatientPayer::class)->orderByDesc('starts_on')->orderByDesc('id');
    }

    /** Who was paying on a given day (billing uses this for the day of a visit). Null if the patient did not exist yet. */
    public function payerOn(\DateTimeInterface|string $date): ?PatientPayer
    {
        $day = \Illuminate\Support\Carbon::parse($date)->toDateString();

        return $this->payers()->where('starts_on', '<=', $day)
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $day))->first();
    }

    public function visits(): HasMany
    {
        return $this->hasMany(Visit::class)->orderByDesc('visit_date')->orderByDesc('id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(PatientDocument::class)->orderByDesc('id');
    }
}
