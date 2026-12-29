<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Invoice;
use App\Models\Package;
use App\Models\PackageSession;
use App\Models\Patient;
use App\Models\PatientPackage;
use App\Models\User;
use App\Support\Branches;
use App\Support\Numbering;
use App\Support\OneAtATime;
use App\Support\PackageMath;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Prepaid packages.
 *
 *   sell                a draft invoice with the package on it; selling happens when the invoice is issued
 *   createFromInvoice   issuing the invoice makes the patient's package: its value waits as UNEARNED (account 2300)
 *   recordSession       each session given moves its share of the value from unearned to revenue
 *   voidSession         a session recorded by mistake is undone (its entry reversed)
 *   cancel              the sessions not given go back to the patient as credit, with their share of the VAT and the discount
 *   expire              when it has run out of time, what was never used becomes revenue
 *
 * VAT and any discount are booked when the package is sold, not when its sessions are given.
 */
class PackageService
{
    /** Who may undo a session, cancel a package or let it expire. */
    public const MANAGER_ROLES = ['owner', 'branch_manager'];

    /** A draft invoice for a patient with this package on it. */
    public static function sell(User $by, Patient $patient, Package $package, int $quantity = 1): Invoice
    {
        $company = Company::query()->findOrFail($patient->company_id);

        if (! $company->hasFeature('packages') || ! $package->is_active) {
            throw ValidationException::withMessages(['package_id' => __('ui.bl_package_not_for_sale')]);
        }

        return OneAtATime::run($patient->company_id, function () use ($by, $patient, $package, $quantity) {
            $invoice = InvoiceBuilder::blank($patient, today(), $by);
            InvoiceBuilder::replaceLines($invoice, [['package' => $package->load('service'), 'quantity' => max(1, min(20, $quantity))]]);

            return InvoiceService::recalculate($invoice);
        });
    }

    /** The invoice was issued: every package line becomes one package per unit, its value, VAT and discount shared out. */
    public static function createFromInvoice(Invoice $invoice, User $by): void
    {
        foreach ($invoice->lines()->whereNotNull('package_id')->get() as $line) {
            foreach (PackageMath::splitUnits((float) $line->amount, (float) $line->discount, (float) $line->vat, (int) $line->quantity) as $unit) {
                $sold = $invoice->invoice_date;
                $ym   = Numbering::ym($sold->year, $sold->month);
                $seq  = ((int) PatientPackage::withoutGlobalScopes()->where('company_id', $invoice->company_id)->where('series_ym', $ym)->max('seq')) + 1;

                $pp = PatientPackage::withoutGlobalScopes()->create([
                    'company_id' => $invoice->company_id, 'branch_id' => $invoice->branch_id, 'number' => Numbering::format('PK', $sold->year, $sold->month, $seq), 'series_ym' => $ym, 'seq' => $seq,
                    'patient_id' => $invoice->patient_id, 'package_id' => $line->package_id, 'invoice_id' => $invoice->id, 'invoice_line_id' => $line->id, 'service_id' => $line->service_id,
                    'name' => $line->name, 'name_ar' => $line->name_ar, 'category' => $line->package_category ?? 'cons', 'sessions_total' => (int) $line->package_sessions,
                    'value' => $unit['amount'], 'discount' => $unit['discount'], 'vat' => $unit['vat'], 'status' => 'active', 'sold_on' => $sold->toDateString(),
                    'expires_on' => $line->package_validity_days ? $sold->copy()->addDays((int) $line->package_validity_days)->toDateString() : null,
                ]);

                Audit::record('package.created', "Package {$pp->number} sold to {$invoice->patient->code}", $pp, ['invoice' => $invoice->number, 'sessions' => $pp->sessions_total, 'value' => (float) $pp->value]);
            }
        }
    }

    /** The invoice is being set back to draft or cancelled: its packages go with it, unless a session was already given. */
    public static function removeForInvoice(Invoice $invoice): void
    {
        if ($invoice->hasUsedPackages()) {
            throw ValidationException::withMessages(['invoice' => __('ui.bl_package_used')]);
        }

        PatientPackage::withoutGlobalScopes()->where('invoice_id', $invoice->id)->delete();
    }

    // ── sessions ────────────────────────────────────────────────────────

    /** The patient may have paid the rest of a package of another branch here, as an advance: that branch has to use it on its invoice first. */
    public static function creditWaiting(PatientPackage $pp): bool
    {
        return ! Branches::allows($pp->branch_id) && PatientCredit::balance($pp->patient_id) > 0.004;
    }

    /** @param array{performed_on?: ?string, doctor_id?: ?int, notes?: ?string} $d */
    public static function recordSession(PatientPackage $package, User $by, array $d = []): PackageSession
    {
        return OneAtATime::run($package->company_id, function () use ($package, $by, $d) {
            $pp = PatientPackage::query()->with('invoice')->whereKey($package->id)->lockForUpdate()->firstOrFail();
            $company = Company::query()->findOrFail($pp->company_id);

            if ($pp->status !== 'active') {
                throw ValidationException::withMessages(['package' => __('ui.bl_package_not_active')]);
            }
            if ($pp->sessionsLeft() < 1) {
                throw ValidationException::withMessages(['package' => __('ui.bl_package_no_sessions')]);
            }
            if ($pp->isExpired()) {
                throw ValidationException::withMessages(['package' => __('ui.bl_package_expired')]);
            }

            $on = Carbon::parse($d['performed_on'] ?? today())->startOfDay();
            if ($on->lt($pp->sold_on)) {
                throw ValidationException::withMessages(['performed_on' => __('ui.bl_session_before_sale')]);
            }

            // sessions follow payments: a package paid for only in part gives only the sessions the payments cover
            $needPayment = (bool) $company->setting('packages_need_payment');
            $allowed     = $pp->sessionsAllowed($needPayment);
            if ($pp->sessions_used >= $allowed) {
                throw ValidationException::withMessages(['package' => __(self::creditWaiting($pp) ? 'ui.bl_package_unpaid_elsewhere' : 'ui.bl_package_unpaid', ['allowed' => $allowed, 'total' => $pp->sessions_total])]);
            }

            $value = PackageMath::nextSessionValue($pp->sessions_total, (float) $pp->value, $pp->sessions_used, (float) $pp->recognized);
            $n     = ((int) PackageSession::withoutGlobalScopes()->where('patient_package_id', $pp->id)->max('number')) + 1;

            $session = PackageSession::withoutGlobalScopes()->create([
                'company_id' => $pp->company_id, 'patient_package_id' => $pp->id, 'number' => $n, 'performed_on' => $on->toDateString(), 'doctor_id' => $d['doctor_id'] ?? null,
                'value' => $value, 'notes' => $d['notes'] ?? null, 'status' => 'given', 'created_by' => $by->id,
            ]);

            if ($value > 0) {
                $entry = JournalService::post($pp->company_id, $on, "Session {$n} of {$pp->number}", PackageMath::sessionLines($pp->category, $value), $session, $pp->branch_id, $by->id, 'performed_on');
                $session->update(['journal_entry_id' => $entry->id]);
            }

            $used = $pp->sessions_used + 1;
            $pp->update([
                'sessions_used' => $used, 'recognized' => round((float) $pp->recognized + $value, 2),
                'status' => $used >= $pp->sessions_total ? 'completed' : 'active', 'closed_at' => $used >= $pp->sessions_total ? now() : null,
            ]);

            return $session->refresh();
        });
    }

    /** A session recorded by mistake: the entry is reversed and the session is back in the package. */
    public static function voidSession(PackageSession $session, User $by, string $reason): PackageSession
    {
        abort_unless(in_array($by->role, self::MANAGER_ROLES, true), 403, __('errors.forbidden'));

        return OneAtATime::run($session->company_id, function () use ($session, $by, $reason) {
            $session = PackageSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            abort_unless($session->status === 'given', 422, __('ui.bl_session_voided'));
            $pp      = PatientPackage::query()->whereKey($session->patient_package_id)->lockForUpdate()->firstOrFail();

            if (! in_array($pp->status, ['active', 'completed'], true)) {
                throw ValidationException::withMessages(['package' => __('ui.bl_package_closed')]);
            }

            if ($session->journal_entry_id) {
                JournalService::reverse(\App\Models\JournalEntry::withoutGlobalScopes()->findOrFail($session->journal_entry_id), "Session {$session->number} of {$pp->number} voided: {$reason}", $by->id, null, 'session');
            }

            $session->update(['status' => 'voided', 'voided_at' => now(), 'voided_by' => $by->id, 'void_reason' => $reason]);
            $pp->update(['sessions_used' => max(0, $pp->sessions_used - 1), 'recognized' => round(max(0, (float) $pp->recognized - (float) $session->value), 2), 'status' => 'active', 'closed_at' => null]);

            return $session->refresh();
        });
    }

    // ── closing a package ───────────────────────────────────────────────

    /** Cancel a package: what was paid for the sessions not given goes back to the patient as credit. */
    public static function cancel(PatientPackage $package, User $by, string $reason): PatientPackage
    {
        abort_unless(in_array($by->role, self::MANAGER_ROLES, true), 403, __('errors.forbidden'));

        return OneAtATime::run($package->company_id, function () use ($package, $by, $reason) {
            $pp = PatientPackage::query()->whereKey($package->id)->lockForUpdate()->firstOrFail();

            if ($pp->status !== 'active') {
                throw ValidationException::withMessages(['package' => __('ui.bl_package_not_active')]);
            }

            $c     = PackageMath::cancel((float) $pp->value, (float) $pp->discount, (float) $pp->vat, (float) $pp->recognized);
            $lines = PackageMath::cancelLines($c['discount'], $c['vat']);

            if (count($lines) >= 2) {
                JournalService::post($pp->company_id, today(), "Package {$pp->number} cancelled: {$reason}", $lines, $pp, $pp->branch_id, $by->id, 'package');
            }

            $pp->update(['status' => 'cancelled', 'released' => $c['credit'], 'closed_at' => now(), 'closed_by' => $by->id, 'cancel_reason' => $reason]);

            return $pp->refresh();
        });
    }

    /** A package that ran out of time: what was never used becomes revenue. */
    public static function expire(PatientPackage $package, User $by): PatientPackage
    {
        abort_unless(in_array($by->role, self::MANAGER_ROLES, true), 403, __('errors.forbidden'));

        return OneAtATime::run($package->company_id, function () use ($package, $by) {
            $pp = PatientPackage::query()->whereKey($package->id)->lockForUpdate()->firstOrFail();

            if ($pp->status !== 'active') {
                throw ValidationException::withMessages(['package' => __('ui.bl_package_not_active')]);
            }
            if (! $pp->isExpired()) {
                throw ValidationException::withMessages(['package' => __('ui.bl_package_not_expired')]);
            }

            $left = $pp->unearned();
            if ($left > 0.004) {
                JournalService::post($pp->company_id, today(), "Package {$pp->number} expired: the unused value becomes revenue", PackageMath::sessionLines($pp->category, $left), $pp, $pp->branch_id, $by->id, 'package');
            }

            $pp->update(['status' => 'expired', 'recognized' => $pp->value, 'closed_at' => now(), 'closed_by' => $by->id]);

            return $pp->refresh();
        });
    }
}
