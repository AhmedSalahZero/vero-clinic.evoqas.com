<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * An entry in the organization's own list of diagnoses. Nothing is pre-loaded: the doctors write
 * diagnoses as they work and the list grows, so the next doctor can pick instead of retyping.
 */
class Diagnosis extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'name', 'key', 'code', 'uses', 'created_by'];

    /** "  Essential   Hypertension " and "essential hypertension" are the same diagnosis. */
    public static function keyFor(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name)));
    }

    /** The name as it will be stored: single spaces, trimmed, otherwise exactly as the doctor wrote it. */
    public static function clean(string $name): string
    {
        return trim(preg_replace('/\s+/u', ' ', $name));
    }
}
