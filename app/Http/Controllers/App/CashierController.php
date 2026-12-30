<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Alert;
use App\Models\CashierShift;
use App\Models\Payment;
use App\Services\Audit;
use App\Services\ExpenseDrawer;
use App\Services\PaymentService;
use App\Support\ShiftMath;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** The cashier's shift: open it with a float, take payments, count the drawer and close. Any difference is posted and shown to the managers. */
class CashierController extends Controller
{
    private const MANAGERS = ['owner', 'branch_manager', 'accountant'];

    public function index(): Response
    {
        $user    = auth()->user();
        $company = $user->company;
        $shift   = PaymentService::openShiftOf($user);

        $payments = $shift ? Payment::query()->with('patient:id,code,name,name_ar')->where('shift_id', $shift->id)->orderByDesc('id')->get()->map(fn (Payment $p) => [
            'id' => $p->id, 'time' => $p->paid_at->format('H:i'), 'number' => $p->number, 'type' => $p->type, 'method' => $p->method, 'status' => $p->status,
            'amount' => (float) $p->amount, 'patient' => ['id' => $p->patient->id, 'code' => $p->patient->code, 'name' => $p->patient->name, 'name_ar' => $p->patient->name_ar],
        ])->values() : [];

        $explained = ExpenseDrawer::explained($user->company_id);
        $isManager = in_array($user->role, self::MANAGERS, true);

        return Inertia::render('Cashier/Index', [
            'shift' => $shift ? $this->shiftRow($shift) + ['totals' => PaymentService::totals($shift)] : null,
            'payments' => $payments,
            'previous' => CashierShift::query()->inMyBranch()->with('cashier:id,name')->where('status', 'closed')->orderByDesc('closed_at')->limit(8)->get()->map(fn (CashierShift $s) => [
                'id' => $s->id, 'number' => $s->number, 'cashier' => $s->cashier?->name, 'closed_at' => $s->closed_at?->format('Y-m-d H:i'), 'expected' => (float) $s->expected_cash,
                'counted' => (float) $s->counted_cash, 'variance' => (float) $s->variance, 'explained' => min($explained[$s->id] ?? 0, max(0, -(float) $s->variance)),
            ])->values(),
            'others' => $isManager ? CashierShift::query()->inMyBranch()->with('cashier:id,name')->where('status', 'open')->where('cashier_id', '!=', $user->id)->get()->map(fn ($s) => $this->shiftRow($s) + ['totals' => PaymentService::totals($s)])->values() : [],
            'denominations' => ShiftMath::denominations($company->currency),
            'currency' => $company->currency,
            'is_manager' => $isManager,
        ]);
    }

    public function open(Request $request): RedirectResponse
    {
        $d = $request->validate(['opening_float' => ['required', 'numeric', 'min:0', 'max:999999999']]);

        $shift = PaymentService::openShift(auth()->user(), (float) $d['opening_float']);

        Audit::record('shift.opened', "Shift {$shift->number} opened with a float of {$shift->opening_float}", $shift, ['float' => (float) $shift->opening_float]);

        return back()->with('success', __('ui.bl_shift_opened', ['number' => $shift->number]));
    }

    public function close(Request $request, CashierShift $shift): RedirectResponse
    {
        $user = auth()->user();
        abort_unless($shift->cashier_id === $user->id || in_array($user->role, self::MANAGERS, true), 403, __('errors.forbidden'));

        $d = $request->validate([
            'counts'       => ['nullable', 'array', 'max:20'],
            'counts.*.d'   => ['required', 'numeric', 'gt:0', 'max:100000'],   // the note or coin
            'counts.*.n'   => ['required', 'integer', 'min:0', 'max:1000000'],  // how many of it
            'counted_cash' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'notes'        => ['nullable', 'string', 'max:255'],
        ]);

        $counts = collect($d['counts'] ?? [])->filter(fn ($c) => (int) $c['n'] > 0)->mapWithKeys(fn ($c) => [(string) (float) $c['d'] => (int) $c['n']])->all();

        if (! $counts && ! isset($d['counted_cash'])) {
            throw ValidationException::withMessages(['counts' => __('ui.bl_count_needed')]);
        }

        $closed = PaymentService::closeShift($shift, $user, $counts, isset($d['counted_cash']) ? (float) $d['counted_cash'] : null, $d['notes'] ?? null);

        Audit::record('shift.closed', "Shift {$closed->number} closed, difference {$closed->variance}", $closed, [
            'expected' => (float) $closed->expected_cash, 'counted' => (float) $closed->counted_cash, 'variance' => (float) $closed->variance,
        ]);

        return back()->with('success', __('ui.bl_shift_closed_ok', ['number' => $closed->number]));
    }

    /** A manager has seen the alert. */
    public function acknowledge(Alert $alert): RedirectResponse
    {
        abort_unless(in_array(auth()->user()->role, self::MANAGERS, true), 403, __('errors.forbidden'));

        if ($alert->acknowledged_at === null) {
            $alert->update(['acknowledged_by' => auth()->id(), 'acknowledged_at' => now()]);
            Audit::record('alert.acknowledged', 'Acknowledged a cash difference', $alert, ['kind' => $alert->kind]);
        }

        return back()->with('success', __('ui.bl_alert_ack'));
    }

    private function shiftRow(CashierShift $s): array
    {
        return [
            'id' => $s->id, 'number' => $s->number, 'cashier' => $s->cashier?->name, 'cashier_id' => $s->cashier_id, 'opened_at' => $s->opened_at->format('H:i'),
            'opened_date' => $s->opened_at->toDateString(), 'opening_float' => (float) $s->opening_float, 'branch' => $s->branch ? ['name' => $s->branch->name, 'name_ar' => $s->branch->name_ar] : null,
        ];
    }
}
