<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Alert;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Services\DashboardService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function index(Request $request): Response
    {
        $user = auth()->user();

        if ($user->isSuperAdmin()) {
            return Inertia::render('Dashboard', [
                'platform' => [
                    'organizations' => Company::query()->count(),
                    'active'        => Company::query()->where('is_active', true)->count(),
                    'users'         => User::query()->whereNotNull('company_id')->count(),
                    'branches'      => Branch::withoutGlobalScopes()->count(),
                ],
            ]);
        }

        // a cash difference at the end of a shift waits here, in front of the managers, until someone acknowledges it
        $alerts = in_array($user->role, ['owner', 'branch_manager', 'accountant'], true)
            ? Alert::query()->inMyBranch()->whereNull('acknowledged_at')->orderByDesc('id')->limit(10)->get()->map(fn (Alert $a) => [
                'id' => $a->id, 'kind' => $a->kind, 'severity' => $a->severity, 'data' => $a->data, 'at' => $a->created_at->format('Y-m-d H:i'),
            ])->values()
            : [];

        return Inertia::render('Dashboard', ['platform' => null, 'alerts' => $alerts, 'dash' => DashboardService::build($user, (string) $request->query('period', 'month'))]);
    }
}
