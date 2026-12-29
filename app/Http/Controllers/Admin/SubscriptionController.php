<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\SubscriptionRenewal;
use App\Models\User;
use App\Rules\Day;
use App\Services\SubscriptionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Platform owner: for every organization, how many users it has bought, what
 * one user costs per month, and when its subscription ends — plus a simple
 * monthly total. Renewal is handled by a person (no online payment), so this
 * screen is where a payment, once received, is recorded by entering the new
 * end date.
 */
class SubscriptionController extends Controller
{
    public function index(): Response
    {
        $companies = Company::query()->with('renewals.recorder:id,name')->orderBy('name')->get();

        $activeUsers = User::query()->where('is_active', true)->whereNotNull('company_id')
            ->selectRaw('company_id, count(*) as n')->groupBy('company_id')->pluck('n', 'company_id');

        $rows = $companies->map(fn (Company $c) => [
            'id'             => $c->id,
            'name'           => $c->name,
            'name_ar'        => $c->name_ar,
            'currency'       => $c->currency,
            'users'          => (int) ($activeUsers[$c->id] ?? 0),
            'max_users'      => $c->max_users,
            'price_per_user' => (float) $c->price_per_user,
            'monthly_total'  => $c->monthlyTotal(),
            'ends_at'        => $c->subscription_ends_at?->toDateString(),
            'days_left'      => $c->daysUntilExpiry(),
            'lapsed'         => $c->hasLapsed(),
            'expiring'       => $c->isExpiringSoon(),
            'is_active'      => $c->is_active,
            'history'        => $c->renewals->take(5)->map(fn (SubscriptionRenewal $r) => [
                'kind'           => $r->kind,
                'ends_at'        => $r->ends_at?->toDateString(),
                'max_users'      => $r->max_users,
                'price_per_user' => (float) $r->price_per_user,
                'by'             => $r->recorder?->name,
                'on'             => $r->created_at?->toDateString(),
            ])->values(),
        ]);

        // Money only comes from organizations that are switched on and still inside their dates.
        $paying = $rows->filter(fn ($r) => $r['is_active'] && ! $r['lapsed']);

        return Inertia::render('Platform/Subscriptions', [
            'rows'  => $rows->values(),
            'tiles' => [
                'orgs'     => $rows->count(),
                'active'   => $paying->count(),
                'expiring' => $paying->where('expiring', true)->count(),
                'lapsed'   => $rows->where('lapsed', true)->count(),
                'mrr'      => $paying->sum('monthly_total'),
            ],
            'warn_days' => (int) config('subscription.notify_days_before', 7),
        ]);
    }

    public function update(Request $request, Company $company): RedirectResponse
    {
        $data = $request->validate([
            'max_users'            => ['required', 'integer', 'min:1', 'max:100000'],
            'price_per_user'       => ['required', 'numeric', 'min:0', 'max:9999999'],
            'subscription_ends_at' => ['required', 'date', new Day, 'after_or_equal:today'],
        ]);

        $active = User::query()->where('company_id', $company->id)->where('is_active', true)->count();
        if ((int) $data['max_users'] < $active) {
            return back()->withErrors(['max_users' => __('ui.users_below_active', ['n' => $active])]);
        }

        $kind = SubscriptionService::apply($company, (int) $data['max_users'], $data['price_per_user'], $data['subscription_ends_at'], $request->user());

        return back()->with('success', __($kind === 'renewed' ? 'ui.subscription_renewed' : 'ui.subscription_saved'));
    }
}
