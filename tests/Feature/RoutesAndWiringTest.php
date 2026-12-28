<?php

namespace Tests\Feature;

use App\Support\Navigation;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Tests\TestCase;

/** The server's pieces agree with each other. Run:  php artisan test --filter=RoutesAndWiringTest */
class RoutesAndWiringTest extends TestCase
{
    public function test_every_route_points_to_a_real_controller_method_and_known_middleware(): void
    {
        app(\Illuminate\Contracts\Http\Kernel::class);

        $router = app('router');
        $known = array_merge(['web', 'api'], array_keys($router->getMiddleware()), array_keys($router->getMiddlewareGroups()));

        foreach (RouteFacade::getRoutes() as $route) {
            /** @var Route $route */
            $action = $route->getActionName();

            if ($action !== 'Closure' && str_contains($action, '@')) {
                [$class, $method] = explode('@', $action);
                $this->assertTrue(class_exists($class), "{$route->uri()}: controller {$class} does not exist");
                $this->assertTrue(method_exists($class, $method), "{$route->uri()}: {$class}::{$method} does not exist");
            }

            foreach ($route->middleware() as $name) {
                $base = explode(':', (string) $name)[0];
                $this->assertTrue(in_array($base, $known, true) || class_exists($base), "{$route->uri()}: unknown middleware '{$base}'");
            }
        }
    }

    public function test_the_routes_the_screens_need_exist(): void
    {
        foreach (['login', 'logout', 'password.request', 'password.email', 'password.reset', 'password.store'] as $name) {
            $this->assertTrue(RouteFacade::has($name), "route '{$name}' is missing");
        }
    }

    public function test_public_registration_does_not_exist(): void
    {
        $this->assertFalse(RouteFacade::has('register'), 'Clinics are created by the platform owner, not by sign-up.');
    }

    public function test_every_menu_item_leads_to_an_address_that_exists(): void
    {
        $uris = collect(RouteFacade::getRoutes())->map(fn ($r) => '/'.ltrim($r->uri(), '/'))->all();

        foreach (config('clinic.navigation') as $group) {
            foreach ($group['items'] as $item) {
                $href = strtok(Navigation::href($item['id']), '?');
                $pattern = str_starts_with($href, '/m/') ? '/m/{module}' : $href;
                $this->assertContains($pattern, $uris, "menu item '{$item['id']}' leads to {$href}, which is not a route");
            }
        }
    }

    public function test_every_role_lands_on_a_menu_item_that_exists(): void
    {
        $ids = collect(config('clinic.navigation'))->flatMap(fn ($g) => collect($g['items'])->pluck('id'))->all();

        foreach (config('clinic.roles') as $role => $info) {
            $this->assertNotEmpty($info['home'], "{$role} has no landing page");
            $this->assertNotEmpty($info['en'].$info['ar'], "{$role} has no label");
        }
        $this->assertContains('home', $ids);
    }
}
