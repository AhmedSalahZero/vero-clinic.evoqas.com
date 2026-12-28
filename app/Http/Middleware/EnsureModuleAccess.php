<?php

namespace App\Http\Middleware;

use App\Support\Navigation;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * One rule for "may this person open this screen": the same role + clinic
 * switch check that builds the side menu. Used as `module:users` so a
 * screen can never be reachable by address when it is hidden from the menu.
 */
class EnsureModuleAccess
{
    public function handle(Request $request, Closure $next, string $module): Response
    {
        $user = $request->user();

        abort_unless($user && Navigation::allows($user, $module), 403, __('errors.forbidden'));

        return $next($request);
    }
}
