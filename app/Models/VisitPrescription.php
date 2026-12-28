<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** One drug on a prescription, written by the doctor. */
class VisitPrescription extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'visit_id', 'drug', 'dose', 'frequency', 'duration', 'sort'];
}
