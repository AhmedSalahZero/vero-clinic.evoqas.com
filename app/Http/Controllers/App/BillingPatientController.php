<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Patient;
use App\Support\Navigation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Find a patient to bill: by name, phone or number — for the people at the counter (invoices, cashier, packages), who do not
 * all have the appointments screen. Demographics only.
 */
class BillingPatientController extends Controller
{
    public function search(Request $request): JsonResponse
    {
        $user = auth()->user();
        abort_unless(Navigation::allows($user, 'invoices') || Navigation::allows($user, 'cashier') || Navigation::allows($user, 'packages') || Navigation::allows($user, 'opening'), 403, __('errors.forbidden'));

        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json(['patients' => []]);
        }

        $all    = preg_replace('/\D+/', '', $q);
        $digits = strlen($all) >= 6 ? ltrim(substr($all, -10), '0') : null;

        $found = Patient::query()->where(function ($w) use ($q, $digits) {
            $w->where('name', 'like', "%{$q}%")->orWhere('name_ar', 'like', "%{$q}%")->orWhere('code', 'like', "%{$q}%")->orWhere('phone', 'like', "%{$q}%");
            if ($digits) {
                $w->orWhere('phone_normal', 'like', "%{$digits}%");
            }
        })->orderByDesc('id')->limit(8)->get();

        return response()->json(['patients' => $found->map(fn (Patient $p) => [
            'id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'name_ar' => $p->name_ar, 'phone' => $p->phone, 'payer_type' => $p->payer_type, 'insurer_name' => $p->insurer_name,
        ])->values()]);
    }
}
