<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Account extends Model
{
    use HasFactory, BelongsToCompany;

    // ── Standard chart of accounts — every company gets these on
    // creation (see JournalService::seedChartOfAccounts()). Referenced
    // by code throughout JournalService rather than by numeric id,
    // since ids differ per company but codes don't. ──────────────
    // Codes the posting engine relies on (same as the clinic chart).
    public const CASH                 = '1000';
    public const BANK                 = '1010';
    public const PATIENT_RECEIVABLES  = '1100';
    public const INSURER_RECEIVABLES  = '1110';
    public const VAT_RECEIVABLE       = '1150';
    public const WITHHOLDING_RECEIVABLE = '1160';
    public const PHARMACY_INVENTORY   = '1200';
    public const CONSUMABLES          = '1210';
    public const SUPPLIERS_PAYABLE    = '2000';
    public const DOCTOR_COMMISSIONS_PAYABLE = '2010';
    public const VAT_PAYABLE          = '2100';
    public const WITHHOLDING_PAYABLE  = '2150';
    public const SALARIES_PAYABLE     = '2200';
    public const PATIENT_CREDITS      = '2300';
    public const OWNERS_CAPITAL       = '3000';
    public const RETAINED_EARNINGS    = '3900';
    public const DISCOUNTS_ALLOWED    = '4090';
    public const PHARMACY_COGS        = '5000';
    public const DOCTOR_COMMISSIONS   = '5100';
    public const SALARIES_EXPENSE     = '5200';
    public const DEPRECIATION_EXPENSE = '5400';
    public const MISC_EXPENSE         = '5900';

    protected $fillable = ['company_id', 'code', 'name', 'name_ar', 'type'];

    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class);
    }

    public function isDebitNormal(): bool
    {
        return in_array($this->type, ['asset', 'expense'], true);
    }
}
