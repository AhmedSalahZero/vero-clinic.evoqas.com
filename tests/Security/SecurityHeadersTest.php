<?php

namespace Tests\Security;

use App\Enums\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/** Every page carries the browser protection headers; https pages also tell the browser to always use https. */
#[Group('security')]
class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_sign_in_page_has_the_protection_headers(): void
    {
        $r = $this->get('/login');

        $r->assertOk();
        $r->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $r->assertHeader('X-Content-Type-Options', 'nosniff');
        $r->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $this->assertStringContainsString('camera=()', (string) $r->headers->get('Permissions-Policy'));
    }

    public function test_a_signed_in_page_has_them_too(): void
    {
        $r = $this->actingAs($this->makeUser(UserRole::Owner))->get('/dashboard');

        $r->assertOk();
        $r->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $r->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_an_error_page_has_them_too(): void
    {
        $this->get('/this-address-does-not-exist')->assertNotFound()->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_https_pages_tell_the_browser_to_stay_on_https(): void
    {
        $this->get('https://localhost/login')->assertHeader('Strict-Transport-Security');
    }

    public function test_plain_http_pages_do_not_send_the_https_rule(): void
    {
        $this->get('http://localhost/login')->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_signed_in_pages_are_never_stored_by_the_browser_or_a_proxy(): void
    {
        $r = $this->actingAs($this->makeUser(UserRole::Owner))->get('/dashboard');

        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
    }
}
