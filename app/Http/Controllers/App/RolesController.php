<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Navigation;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Shows who can open what. The matrix is read straight from the same menu
 * rules that decide the side menu, so this screen can never disagree with
 * what people actually see.
 */
class RolesController extends Controller
{
    public function index(): Response
    {
        $features = auth()->user()->company->features ?? [];

        $roles = collect(config('clinic.roles'))
            ->reject(fn ($r, $k) => $k === 'super_admin')
            ->map(fn ($r, $k) => ['value' => $k, 'en' => $r['en'], 'ar' => $r['ar']])
            ->values();

        $groups = collect(config('clinic.navigation'))->map(function ($g) use ($features) {
            $items = collect($g['items'])
                ->reject(fn ($i) => array_diff($i['roles'], ['super_admin']) === [])   // platform-owner-only screens
                ->map(fn ($i) => [
                    'id'    => $i['id'],
                    'en'    => $i['en'],
                    'ar'    => $i['ar'],
                    'roles' => array_values(array_diff($i['roles'], ['super_admin'])),
                    'off'   => Navigation::isOff($i, $features),
                    'feature' => $i['feature'] ?? null,
                ])->values();

            return ['en' => $g['en'], 'ar' => $g['ar'], 'items' => $items];
        })->filter(fn ($g) => $g['items']->isNotEmpty())->values();

        return Inertia::render('Roles/Index', [
            'roles'  => $roles,
            'groups' => $groups,
            'counts' => User::query()->where('company_id', auth()->user()->company_id)->where('is_active', true)
                ->selectRaw('role, count(*) as n')->groupBy('role')->pluck('n', 'role'),
        ]);
    }
}
