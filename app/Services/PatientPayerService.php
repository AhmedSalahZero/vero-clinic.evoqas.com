<?php

namespace App\Services;

use App\Models\Patient;
use App\Models\PatientPayer;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The one place that changes who pays for a patient — registration and "Change payer" both use it.
 *
 *   change    a new period starts on the given day; the old one ends the day before
 *   corrected the same day (or a stated correction): the current period is fixed in place
 *   unchanged nothing differs, so nothing is written
 */
class PatientPayerService
{
    public const FIELDS = ['payer_type', 'insurer_id', 'insurer_name', 'member_number', 'card_expiry'];

    /** Only what belongs to the chosen payer is kept: self-pay has no insurer, member number or card. */
    public static function clean(array $payer): array
    {
        $type = $payer['payer_type'] ?? 'cash';

        if ($type === 'cash') {
            return ['payer_type' => 'cash', 'insurer_id' => null, 'insurer_name' => null, 'member_number' => null, 'card_expiry' => null];
        }

        return [
            'payer_type'    => $type,
            'insurer_id'    => $payer['insurer_id'] ?? null,
            'insurer_name'  => $payer['insurer_name'] ?? null,
            'member_number' => $payer['member_number'] ?? null,
            'card_expiry'   => $payer['card_expiry'] ?? null,
        ];
    }

    /** The very first period, at registration. */
    public static function open(Patient $patient, array $payer, ?User $by): PatientPayer
    {
        $clean = self::clean($payer);

        return PatientPayer::create($clean + [
            'company_id' => $patient->company_id, 'patient_id' => $patient->id,
            'starts_on' => ($patient->created_at ?? now())->toDateString(), 'changed_by' => $by?->id,
        ]);
    }

    /** @return string 'changed' | 'corrected' | 'unchanged' */
    public static function change(Patient $patient, array $payer, Carbon $startsOn, ?User $by, ?string $note = null, bool $correction = false): string
    {
        $new = self::clean($payer);
        $startsOn = $startsOn->copy()->startOfDay();

        return DB::transaction(function () use ($patient, $new, $startsOn, $by, $note, $correction) {
            $current = PatientPayer::query()->where('patient_id', $patient->id)->whereNull('ends_on')->lockForUpdate()->first();

            if ($current) {
                if ($startsOn->lt($current->starts_on)) {
                    throw ValidationException::withMessages([
                        'starts_on' => __('ui.pt_payer_date_before', ['date' => $current->starts_on->toDateString()]),
                    ]);
                }

                $same = collect(self::FIELDS)->every(fn ($f) => ($current->{$f} instanceof Carbon ? $current->{$f}->toDateString() : $current->{$f}) == ($new[$f] instanceof Carbon ? $new[$f]->toDateString() : $new[$f]));
                if ($same) {
                    return 'unchanged';
                }

                if ($correction || $startsOn->equalTo($current->starts_on)) {
                    $current->update($new + ['note' => $note ?? $current->note, 'changed_by' => $by?->id]);
                    $result = 'corrected';
                } else {
                    $current->update(['ends_on' => $startsOn->copy()->subDay()->toDateString()]);
                    PatientPayer::create($new + [
                        'company_id' => $patient->company_id, 'patient_id' => $patient->id,
                        'starts_on' => $startsOn->toDateString(), 'note' => $note, 'changed_by' => $by?->id,
                    ]);
                    $result = 'changed';
                }
            } else {
                PatientPayer::create($new + [
                    'company_id' => $patient->company_id, 'patient_id' => $patient->id,
                    'starts_on' => $startsOn->toDateString(), 'note' => $note, 'changed_by' => $by?->id,
                ]);
                $result = 'changed';
            }

            // The patient row keeps a copy of the current period for lists and filters.
            $patient->forceFill($new)->save();

            return $result;
        });
    }
}
