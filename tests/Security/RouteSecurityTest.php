<?php

namespace Tests\Security;

use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Group;
use Tests\Security\Support\SourceScan;
use Tests\TestCase;

/**
 * Reads the route table (every address the app answers) and checks the doors, not the rooms:
 * every address needs sign-in, every clinic address needs a membership + a menu rule, platform addresses need the platform owner,
 * no "click a link to delete" addresses, rate limits on the sensitive public ones, and CSRF protection is not switched off.
 *
 * A new address that is not protected makes this test red and tells you which one.
 */
#[Group('security')]
class RouteSecurityTest extends TestCase
{
    /** Addresses a stranger (not signed in) may open. Reviewed 22 Nov 2026. */
    private const PUBLIC_URIS = ['/', 'up', 'login', 'forgot-password', 'reset-password/{token}', 'reset-password', 'locale', 'verify-email', 'verify-email/resend'];

    /** Signed-in but outside the clinic group on purpose (change own password, sign out, e-mail link). */
    private const SIGNED_IN_ONLY_URIS = ['password', 'logout', 'verify-email/{id}/{hash}'];

    /** Clinic addresses with no `module:` rule in the route file because the rule is checked INSIDE the controller. Reviewed 22 Nov 2026.
     *  (AccessControlSecurityTest and MedicalPrivacySecurityTest prove the inside checks.) */
    private const CHECKED_INSIDE_NAMES = ['dashboard', 'module', 'preferences', 'branch.switch', 'diagnoses.search', 'drugs.search', 'data.index', 'data.download', 'alerts.acknowledge', 'billing.patients', 'auditor.home', 'organization.exit'];

    private const CHECKED_INSIDE_PREFIXES = ['visits.', 'investigations.', 'imports.'];

    /** @return list<array{route:LaravelRoute, mw:list<string>, name:string, uri:string}> */
    private function table(): array
    {
        $rows = [];
        foreach (Route::getRoutes() as $route) {
            $rows[] = [
                'route' => $route,
                'mw' => array_values(array_filter($route->gatherMiddleware(), 'is_string')),
                'name' => (string) $route->getName(),
                'uri' => $route->uri(),
            ];
        }

        return $rows;
    }

    private function say(array $list, string $id, string $sev, string $why, string $fix): string
    {
        return "[{$id} · {$sev}] {$why}\n  HOW TO FIX: {$fix}\n  WHERE:\n    ".implode("\n    ", $list)."\n";
    }

    public function test_every_address_needs_sign_in_unless_it_is_a_reviewed_public_one(): void
    {
        $open = [];
        foreach ($this->table() as $r) {
            if (in_array($r['uri'], self::PUBLIC_URIS, true) || str_starts_with($r['name'], 'storage.')) {
                continue;
            }
            if (! in_array('auth', $r['mw'], true)) {
                $open[] = implode('|', $r['route']->methods()).' /'.$r['uri'];
            }
        }

        $this->assertSame([], $open, "\n".$this->say($open, 'SEC-ROUTE-AUTH', 'CRITICAL', 'These addresses can be opened by a stranger who is not signed in.', "Put them inside the group with the 'auth' rule, or (only if they must be public) add them to PUBLIC_URIS in this test after review."));
    }

    public function test_every_clinic_address_checks_membership_and_the_session(): void
    {
        $bad = [];
        foreach ($this->table() as $r) {
            if (! in_array('auth', $r['mw'], true) || in_array($r['uri'], self::SIGNED_IN_ONLY_URIS, true)) {
                continue;
            }
            foreach (['member', 'auth.session', 'verified'] as $needed) {
                if (! in_array($needed, $r['mw'], true)) {
                    $bad[] = '/'.$r['uri']." is missing '{$needed}'";
                }
            }
        }

        $this->assertSame([], $bad, "\n".$this->say($bad, 'SEC-ROUTE-MEMBER', 'HIGH', "A signed-in address that skips 'member' lets a user without a clinic in; skipping 'auth.session' keeps stolen sessions alive after a password change.", 'Move the address into the main signed-in group of routes/web.php.'));
    }

    public function test_every_clinic_address_has_a_menu_rule_or_is_reviewed_as_checked_inside(): void
    {
        $bad = [];
        foreach ($this->table() as $r) {
            if (! in_array('member', $r['mw'], true)) {
                continue;
            }
            $gated = in_array('admin', $r['mw'], true) || collect($r['mw'])->contains(fn ($m) => str_starts_with($m, 'module:'));
            $reviewed = in_array($r['name'], self::CHECKED_INSIDE_NAMES, true) || collect(self::CHECKED_INSIDE_PREFIXES)->contains(fn ($p) => str_starts_with($r['name'], $p));
            if (! $gated && ! $reviewed) {
                $bad[] = implode('|', $r['route']->methods()).' /'.$r['uri'].'  ('.($r['name'] ?: 'no name').')';
            }
        }

        $this->assertSame([], $bad, "\n".$this->say($bad, 'SEC-ROUTE-GATE', 'HIGH', 'These clinic addresses are open to EVERY signed-in role, because no menu rule guards them.', "Add the module:xxx rule to the route group, or check the permission inside the controller and add the route name to CHECKED_INSIDE_NAMES in this test."));
    }

    public function test_platform_addresses_need_the_platform_owner(): void
    {
        $bad = [];
        $count = 0;
        foreach ($this->table() as $r) {
            if (str_starts_with($r['uri'], 'platform/')) {
                $count++;
                if (! in_array('admin', $r['mw'], true)) {
                    $bad[] = '/'.$r['uri'];
                }
            }
        }

        $this->assertGreaterThan(5, $count, 'The platform routes were not found - the test cannot do its job.');
        $this->assertSame([], $bad, "\n".$this->say($bad, 'SEC-ROUTE-PLATFORM', 'CRITICAL', 'Platform pages (all clinics, subscriptions) are not limited to the platform owner.', "Add the 'admin' rule."));
    }

    public function test_no_address_that_changes_data_can_be_opened_as_a_plain_link(): void
    {
        $words = ['delete', 'destroy', 'remove', 'void', 'cancel', 'reverse', 'approve', 'reject', 'release', 'post', 'pay', 'close', 'reopen', 'toggle', 'clear', 'sell', 'expire', 'resend', 'enter', 'exit', 'logout', 'finish', 'issue'];
        $allowedGet = ['statements/issue'];   // the form that asks which period to issue, it changes nothing
        $bad = [];

        foreach ($this->table() as $r) {
            if (! in_array('GET', $r['route']->methods(), true) || in_array($r['uri'], $allowedGet, true)) {
                continue;
            }
            foreach (explode('/', $r['uri']) as $segment) {
                if (in_array(strtolower($segment), $words, true)) {
                    $bad[] = 'GET /'.$r['uri'];
                }
            }
        }

        $this->assertSame([], $bad, "\n".$this->say($bad, 'SEC-ROUTE-GET', 'HIGH', 'An address that sounds like an action can be triggered by a link in an e-mail or on another website.', 'Make it POST/PATCH/DELETE (a button), never GET.'));
    }

    public function test_the_sensitive_public_addresses_are_rate_limited(): void
    {
        $must = ['password.email', 'password.store', 'verification.verify-code', 'verification.resend'];
        $bad = [];
        foreach ($this->table() as $r) {
            if (in_array($r['name'], $must, true) && ! collect($r['mw'])->contains(fn ($m) => str_starts_with($m, 'throttle:'))) {
                $bad[] = $r['name'];
            }
        }

        $this->assertSame([], $bad, "\n".$this->say($bad, 'SEC-ROUTE-THROTTLE', 'HIGH', 'Without a limit, a robot can try thousands of codes or flood a mailbox.', "Add ->middleware('throttle:5,1')."));
        $this->assertStringContainsString('tooManyAttempts', file_get_contents(SourceScan::root().'/app/Http/Requests/Auth/LoginRequest.php'), 'Sign-in must keep its own lock-out after repeated failures.');
    }

    public function test_csrf_protection_is_not_switched_off(): void
    {
        $bootstrap = file_get_contents(SourceScan::root().'/bootstrap/app.php');

        $this->assertStringNotContainsString('validateCsrfTokens', $bootstrap, '[SEC-CSRF · HIGH] bootstrap/app.php excludes addresses from forgery protection. HOW TO FIX: remove validateCsrfTokens(except: ...).');
        $this->assertFileDoesNotExist(SourceScan::root().'/app/Http/Middleware/VerifyCsrfToken.php', '[SEC-CSRF · HIGH] A custom VerifyCsrfToken exists and may exclude addresses.');
    }

    public function test_there_is_no_public_registration_or_developer_address(): void
    {
        $bad = [];
        foreach ($this->table() as $r) {
            if (preg_match('#^(register|telescope|horizon|_ignition|_debugbar|pulse|nova|docs/api|sanctum)#', $r['uri'])) {
                $bad[] = '/'.$r['uri'];
            }
        }

        $this->assertSame([], $bad, "\n".$this->say($bad, 'SEC-ROUTE-DEV', 'HIGH', 'Sign-up and developer tools must not be reachable on a platform where the owner creates every clinic.', 'Remove the package or the route.'));
    }
}
