<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use App\Support\Schedule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/** How a doctor appears on the calendar: colour, slot length and the weekly working hours. */
class DoctorProfile extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'user_id', 'specialty', 'specialty_ar', 'color', 'slot_minutes', 'schedule'];

    protected $casts = ['schedule' => 'array', 'slot_minutes' => 'integer'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function leaves(): HasMany
    {
        return $this->hasMany(DoctorLeave::class, 'user_id', 'user_id')->orderByDesc('starts_on');
    }

    /** The working-week entry for the weekday of a date. */
    public function dayFor(Carbon|string $date): array
    {
        $weekday = Carbon::parse($date)->dayOfWeek;

        return collect(Schedule::normalize($this->schedule))->firstWhere('day', $weekday);
    }

    public function isOnLeave(Carbon|string $date): bool
    {
        $day = Carbon::parse($date)->toDateString();

        if ($this->relationLoaded('leaves')) {
            return $this->leaves->contains(fn (DoctorLeave $l) => $l->starts_on->toDateString() <= $day && $l->ends_on->toDateString() >= $day);
        }

        return DoctorLeave::query()->where('user_id', $this->user_id)->where('starts_on', '<=', $day)->where('ends_on', '>=', $day)->exists();
    }

    /** Bookable start times on a date: none on a day off or on leave. */
    public function slotsOn(Carbon|string $date): array
    {
        if ($this->isOnLeave($date)) {
            return [];
        }

        return Schedule::slots($this->dayFor($date), (int) $this->slot_minutes);
    }

    public function worksOn(Carbon|string $date): bool
    {
        return $this->slotsOn($date) !== [];
    }
}
