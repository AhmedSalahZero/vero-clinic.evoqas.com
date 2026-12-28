<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** What a doctor diagnosed in one visit — kept exactly as written then, even if the list is tidied later. */
class VisitDiagnosis extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'visit_id', 'diagnosis_id', 'name', 'code', 'sort'];
}
