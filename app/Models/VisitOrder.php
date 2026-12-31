<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** A laboratory or imaging test the doctor asked for (it becomes a real request in Phase 7). */
class VisitOrder extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'visit_id', 'service_id', 'kind', 'name', 'name_ar', 'price'];
}
