<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** One value of a lab request: its name, unit and normal range as they were that day, the value typed, and the mark (low / high / normal). */
class InvestigationResult extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'investigation_id', 'field_id', 'name', 'name_ar', 'unit', 'ref_low', 'ref_high', 'value', 'flag', 'sort'];

    protected $casts = ['ref_low' => 'float', 'ref_high' => 'float', 'sort' => 'integer'];
}
