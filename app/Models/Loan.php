<?php

namespace App\Models;

use App\Support\Concerns\BelongsToBranch;
use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/** A bank loan that paid for an asset: who lent, how much, and the schedule of repayments. */
class Loan extends Model
{
    use BelongsToCompany, BelongsToBranch;

    protected $fillable = ['company_id', 'branch_id', 'seq', 'code', 'lender', 'principal', 'start_date', 'status', 'asset_id', 'notes', 'created_by'];

    protected $casts = ['principal' => 'float', 'start_date' => 'date', 'seq' => 'integer'];

    /** Next running number for the organization: LN-0001 … Call inside a transaction. */
    public static function nextNumber(int $companyId): array
    {
        Company::query()->whereKey($companyId)->lockForUpdate()->first();

        $seq = ((int) DB::table('loans')->where('company_id', $companyId)->max('seq')) + 1;

        return [$seq, 'LN-'.str_pad((string) $seq, 4, '0', STR_PAD_LEFT)];
    }

    public function installments(): HasMany
    {
        return $this->hasMany(LoanInstallment::class)->orderBy('sequence');
    }

    /** What is still owed on the loan: the principal of the repayments not yet paid. */
    public function outstanding(): float
    {
        return round((float) $this->installments()->where('status', 'due')->sum('principal'), 2);
    }
}
