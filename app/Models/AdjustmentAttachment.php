<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class AdjustmentAttachment extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'adjustment_entry_id', 'path', 'name', 'size'];
}
