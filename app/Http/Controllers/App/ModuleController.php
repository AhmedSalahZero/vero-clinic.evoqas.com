<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Support\Navigation;
use Inertia\Inertia;
use Illuminate\Http\RedirectResponse;
use Inertia\Response;

/**
 * Every clinic module has its menu entry from day one. Until its build
 * phase it opens a placeholder — but role and feature checks are already
 * real, so a receptionist can never reach the ledger by typing the URL.
 */
class ModuleController extends Controller
{
    public function show(string $module): Response|RedirectResponse
    {
        $user = auth()->user();

        abort_unless(Navigation::allows($user, $module), 403, __('errors.forbidden'));

        // A screen that has been built lives at its own address.
        if (Navigation::isBuilt($module)) {
            return redirect(Navigation::href($module));
        }

        $item = collect(Navigation::for($user))->flatMap(fn ($g) => $g['items'])->firstWhere('id', $module);

        return Inertia::render('Module', [
            'module' => $item,
            'phase'  => Navigation::phase($module),
        ]);
    }
}
