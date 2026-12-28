<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** One value a lab test reports (for example "Hemoglobin", unit g/dL, normal 12 – 16). Written by the clinic itself, never pre-loaded. */
class ServiceResultField extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'service_id', 'name', 'name_ar', 'unit', 'ref_low', 'ref_high', 'sort'];

    protected $casts = ['ref_low' => 'float', 'ref_high' => 'float', 'sort' => 'integer'];
}
