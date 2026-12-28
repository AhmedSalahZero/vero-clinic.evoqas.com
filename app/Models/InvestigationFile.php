<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** An image or document attached to a lab request or a scan (stored privately, never in a public folder). */
class InvestigationFile extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'investigation_id', 'name', 'path', 'mime', 'size', 'uploaded_by'];

    protected $casts = ['size' => 'integer'];
}
