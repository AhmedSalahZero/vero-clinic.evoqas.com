<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of the activity record. Written once, never edited or deleted
 * by the app — there is deliberately no updated_at and no update screen.
 *
 * Not tenant-scoped by a global scope: the screens filter explicitly, so
 * the platform owner can read across clinics and a clinic can never be
 * shown another clinic's lines.
 */
class AuditLog extends Model
{
    public $timestamps = false;

    /** Every kind of event the app records (each has an ev_* translation). */
    public const EVENTS = [
        'user.invited', 'user.updated', 'user.deactivated', 'user.reactivated', 'user.invitation_resent',
        'settings.updated', 'branch.created', 'branch.updated', 'branch.deactivated', 'setup.updated',
        'org.created', 'org.suspended', 'org.reactivated', 'org.entered', 'org.exited', 'org.deleted', 'org.updated',
        'package.created', 'package.sell', 'package.session', 'package.session_voided', 'package.cancelled', 'package.expired', 'package.template_created', 'package.template_updated',
        'opening.posted', 'opening.cleared', 'journal.reversed',
        'expense.recorded', 'expense.voided', 'expense_category.created', 'money.recorded', 'money.voided', 'supplier.created', 'supplier.updated', 'bill.recorded', 'bill.cancelled', 'bill.paid', 'bill.payment_voided', 'statements.issued', 'tax.vat_filed', 'tax.vat_reopened', 'tax.paid', 'tax.payment_voided', 'period.closed', 'period.reopened', 'year.closed', 'year.reopened', 'adjustment.created', 'adjustment.approved', 'adjustment.rejected',
        'claim.created', 'claim.submitted', 'claim.pending', 'claim.responded', 'claim.resubmitted', 'claim.released', 'claim.deleted', 'claim.payment', 'claim.payment_voided', 'claim.writeoff',
        'payment.received', 'payment.advance', 'payment.refunded', 'payment.voided', 'shift.opened', 'shift.closed', 'alert.acknowledged', 'credit_note.issued',
        'invoice.created', 'invoice.issued', 'invoice.reopened', 'invoice.cancelled', 'invoice.discount_approved', 'invoice.deleted', 'invoice.visit_changes',
        'insurer.created', 'insurer.updated', 'contract.created', 'contract.updated',
        'visit.started', 'visit.vitals', 'visit.finished', 'visit.reopened', 'visit.rx_printed',
        'queue.checked_in', 'queue.moved', 'queue.left',
        'appointment.booked', 'appointment.rescheduled', 'appointment.cancelled', 'appointment.noshow', 'appointment.called', 'waiting.added', 'waiting.removed',
        'service.created', 'service.updated', 'doctor.schedule_updated', 'doctor.leave_added', 'doctor.leave_removed',
        'patient.created', 'patient.payer_changed', 'patient.updated', 'patient.viewed', 'patient.document_added', 'patient.document_removed',
        'investigation.requested', 'investigation.started', 'investigation.released', 'investigation.reopened', 'investigation.removed', 'investigation.printed', 'investigation.file_added', 'investigation.file_removed', 'lab.test_saved',
        'employee.created', 'employee.updated', 'employee.left', 'employee.rejoined', 'employee.document_added', 'employee.document_removed',
        'attendance.marked', 'attendance.rules', 'leave.requested', 'leave.approved', 'leave.declined', 'leave.cancelled',
        'payroll.prepared', 'payroll.recalculated', 'payroll.line_changed', 'payroll.posted', 'payroll.cancelled', 'payroll.paid', 'payroll.payment_voided', 'payroll.rules',
        'commission.contract_saved', 'commission.run', 'commission.cancelled', 'commission.paid', 'commission.received', 'commission.payment_voided',
        'asset.registered', 'asset.updated', 'asset.disposed', 'asset.cancelled', 'asset.depreciation_run', 'asset.depreciation_cancelled', 'loan.repaid', 'loan.repayment_voided',
        'import.patients', 'import.services', 'data.exported', 'report.exported',
        'subscription.renewed', 'subscription.changed',
    ];


    protected $fillable = [
        'company_id', 'user_id', 'event', 'description',
        'subject_type', 'subject_id', 'properties', 'ip', 'created_at',
    ];

    protected $casts = [
        'properties' => 'array',
        'created_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
