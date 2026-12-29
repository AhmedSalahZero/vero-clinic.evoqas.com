<?php

namespace Tests\Security;

use App\Enums\UserRole;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * The same account on two devices, with sessions kept on the server and the real cookies. Somebody who changes a password usually does it
 * because another person may know it. And who is switched off, or has another job now, must not go on with the old session.
 */
#[Group('security')]
class SessionsSecurityTest extends TestCase
{
    use RefreshDatabase;

    private const OLD = 'Old#Pass-9x1';

    private const NEW = 'New#Pass-7x2';

    private Company $clinic;

    private User $person;

    private string $folder;

    /** @var array<string, array<string, string>> the cookies each device holds */
    private array $devices = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = sys_get_temp_dir().'/vero-sessions-'.uniqid();
        mkdir($this->folder);
        config(['session.driver' => 'file', 'session.files' => $this->folder]);
        $this->clinic = $this->makeCompany();
        $this->person = $this->makeUser(UserRole::Accountant, $this->clinic, ['password' => Hash::make(self::OLD)]);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->folder.'/*'));
        rmdir($this->folder);
        parent::tearDown();
    }

    /** One request of one device: nothing is carried over from the request before but that device's own cookies. */
    private function on(string $device, string $method, string $url, array $data = [])
    {
        foreach (['session', 'session.store', StartSession::class, 'auth.driver'] as $kept) {
            $this->app->forgetInstance($kept);
        }
        $this->app['auth']->forgetGuards();
        Facade::clearResolvedInstances();
        Cache::flush();

        $response = $this->call($method, $url, $data, $this->devices[$device] ?? []);
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getExpiresTime() !== 0 && $cookie->getExpiresTime() < time()) {
                unset($this->devices[$device][$cookie->getName()]);
            } else {
                $this->devices[$device][$cookie->getName()] = $cookie->getValue();
            }
        }

        return $response;
    }

    private function signIn(string $device, string $password = self::OLD, bool $remember = false, ?User $who = null): void
    {
        $this->on($device, 'POST', '/login', ['email' => ($who ?? $this->person)->email, 'password' => $password] + ($remember ? ['remember' => true] : []));
    }

    private function isIn(string $device): bool
    {
        return $this->on($device, 'GET', '/dashboard')->getStatusCode() === 200;
    }

    /** The session cookie is gone, as after closing the browser; the "remember me" cookie stays. */
    private function closeBrowser(string $device): void
    {
        $this->devices[$device] = array_filter($this->devices[$device], fn ($name) => str_starts_with($name, 'remember_'), ARRAY_FILTER_USE_KEY);
    }

    private function changePassword(string $device): void
    {
        $this->on($device, 'PUT', '/password', ['current_password' => self::OLD, 'password' => self::NEW, 'password_confirmation' => self::NEW]);
        $this->assertTrue(Hash::check(self::NEW, $this->person->fresh()->password), 'the password was not changed');
    }

    /** "Forgot password", from another device. */
    private function resetPassword(string $device): void
    {
        $this->on($device, 'POST', '/reset-password', ['token' => Password::broker()->createToken($this->person), 'email' => $this->person->email, 'password' => self::NEW, 'password_confirmation' => self::NEW]);
        $this->assertTrue(Hash::check(self::NEW, $this->person->fresh()->password), 'the password was not changed');
    }

    public function test_signing_in_and_out_works_for_each_device(): void
    {
        $this->assertFalse($this->isIn('phone'));
        $this->signIn('phone');
        $this->signIn('laptop');
        $this->assertTrue($this->isIn('phone'));
        $this->assertTrue($this->isIn('laptop'));

        $this->devices['thief'] = $this->devices['phone'];       // a copy of the cookie, taken before signing out
        $this->on('phone', 'POST', '/logout');
        $this->assertFalse($this->isIn('phone'));
        $this->assertFalse($this->isIn('thief'));
        $this->assertTrue($this->isIn('laptop'));
    }

    public function test_the_session_number_changes_at_sign_in(): void
    {
        $this->on('phone', 'GET', '/login');
        $this->devices['attacker'] = $this->devices['phone'];
        $this->signIn('phone');

        $this->assertTrue($this->isIn('phone'));
        $this->assertFalse($this->isIn('attacker'));
    }

    public function test_changing_the_password_signs_out_the_other_device(): void
    {
        $this->signIn('stolen laptop');
        $this->assertTrue($this->isIn('stolen laptop'));
        $this->signIn('phone');
        $this->assertTrue($this->isIn('phone'));

        $this->changePassword('phone');

        $this->assertFalse($this->isIn('stolen laptop'));
        $this->signIn('tablet');
        $this->assertFalse($this->isIn('tablet'), 'the old password still works');
    }

    public function test_the_device_that_changed_the_password_stays_signed_in(): void
    {
        $this->signIn('phone');
        $this->assertTrue($this->isIn('phone'));

        $this->changePassword('phone');

        $this->assertTrue($this->isIn('phone'));
    }

    public function test_a_password_reset_by_email_signs_out_the_other_device(): void
    {
        $this->signIn('stolen laptop');
        $this->assertTrue($this->isIn('stolen laptop'));

        $this->resetPassword('phone');

        $this->assertTrue($this->isIn('phone'));
        $this->assertFalse($this->isIn('stolen laptop'));
    }

    public function test_changing_the_password_ends_remember_me_on_the_other_device(): void
    {
        $this->signIn('stolen laptop', self::OLD, true);
        $this->assertTrue($this->isIn('stolen laptop'));
        $this->closeBrowser('stolen laptop');
        $this->assertTrue($this->isIn('stolen laptop'), 'control: "remember me" works before the change');
        $this->closeBrowser('stolen laptop');

        $this->signIn('phone');
        $this->changePassword('phone');

        $this->assertFalse($this->isIn('stolen laptop'));
    }

    public function test_a_password_typed_by_the_owner_signs_the_person_out(): void
    {
        $owner = $this->makeUser(UserRole::Owner, $this->clinic, ['password' => Hash::make(self::OLD)]);
        $this->signIn('left behind');
        $this->assertTrue($this->isIn('left behind'));
        $this->signIn('office', self::OLD, false, $owner);

        $this->on('office', 'PATCH', "/users/{$this->person->id}", ['name' => 'Same Person', 'role' => 'accountant', 'language' => 'en', 'branch_id' => null, 'password' => self::NEW, 'password_confirmation' => self::NEW]);

        $this->assertTrue(Hash::check(self::NEW, $this->person->fresh()->password), 'the owner could not set the password');
        $this->assertFalse($this->isIn('left behind'));
    }

    public function test_an_owner_who_types_a_new_password_for_themselves_stays_signed_in(): void
    {
        $owner = $this->makeUser(UserRole::Owner, $this->clinic, ['password' => Hash::make(self::OLD)]);
        $this->signIn('office', self::OLD, false, $owner);
        $this->signIn('other office', self::OLD, false, $owner);
        $this->assertTrue($this->isIn('office'));
        $this->assertTrue($this->isIn('other office'));

        $this->on('office', 'PATCH', "/users/{$owner->id}", ['name' => $owner->name, 'role' => 'owner', 'language' => 'en', 'branch_id' => null, 'password' => self::NEW, 'password_confirmation' => self::NEW]);

        $this->assertTrue(Hash::check(self::NEW, $owner->fresh()->password));
        $this->assertFalse($this->isIn('other office'));
        $this->assertTrue($this->isIn('office'));
    }

    public function test_who_is_switched_off_is_out_at_the_next_press(): void
    {
        $this->signIn('phone');
        $this->assertTrue($this->isIn('phone'));

        $this->person->update(['is_active' => false]);

        $this->on('phone', 'POST', '/expense-categories', ['name' => 'Sneaked in', 'account_code' => '5300'])->assertRedirect('/login');
        $this->assertDatabaseMissing('expense_categories', ['name' => 'Sneaked in']);

        $this->person->update(['is_active' => true]);
        $this->assertFalse($this->isIn('phone'), 'switched on again: they have to sign in again');
    }

    public function test_a_suspended_clinic_and_an_ended_subscription_put_everybody_out(): void
    {
        foreach ([['is_active' => false], ['subscription_ends_at' => now()->subDay()->toDateString()]] as $change) {
            $this->clinic->forceFill(['is_active' => true, 'subscription_ends_at' => null])->save();
            $this->signIn('phone');
            $this->assertTrue($this->isIn('phone'));

            $this->clinic->forceFill($change)->save();

            $this->on('phone', 'GET', '/invoices')->assertRedirect('/login');
            $this->assertFalse($this->isIn('phone'));
        }
    }

    public function test_remember_me_does_not_bring_back_who_was_switched_off(): void
    {
        $this->signIn('phone', self::OLD, true);
        $this->closeBrowser('phone');
        $this->assertTrue($this->isIn('phone'));
        $this->closeBrowser('phone');

        $this->person->update(['is_active' => false]);

        $this->assertFalse($this->isIn('phone'));
    }

    public function test_an_open_session_gets_the_rights_of_the_new_job(): void
    {
        $this->signIn('phone');
        $this->on('phone', 'GET', '/statements')->assertOk();
        $this->on('phone', 'GET', '/queue')->assertForbidden();

        $this->person->update(['role' => UserRole::Receptionist->value, 'permissions' => null]);

        $this->on('phone', 'GET', '/statements')->assertForbidden();
        $this->on('phone', 'POST', '/expense-categories', ['name' => 'Sneaked in', 'account_code' => '5300'])->assertForbidden();
        $this->on('phone', 'GET', '/queue')->assertOk();
    }

    public function test_a_screen_taken_away_is_closed_in_the_open_session(): void
    {
        $this->signIn('phone');
        $this->on('phone', 'GET', '/expenses')->assertOk();

        $this->person->update(['permissions' => array_values(array_diff(\App\Support\Navigation::allDefaults()['accountant'], ['expenses']))]);

        $this->on('phone', 'GET', '/expenses')->assertForbidden();
        $this->on('phone', 'GET', '/statements')->assertOk();
    }

    /** The Back button after signing out must not show a patient's file: the page is locked in the browser and signing out throws the key away. */
    public function test_signing_out_locks_the_pages_kept_for_the_back_button(): void
    {
        $this->signIn('phone');
        $page = $this->on('phone', 'GET', '/invoices')->assertOk()->viewData('page');
        $this->assertTrue($page['encryptHistory'] ?? false, 'the page is kept locked');
        $this->assertFalse($page['clearHistory'] ?? false, 'control: the key stays while they work');

        $this->on('phone', 'POST', '/logout');

        $this->assertTrue($this->on('phone', 'GET', '/login')->viewData('page')['clearHistory'] ?? false, 'the key is thrown away');
    }

    /** Put out by a password changed elsewhere: nobody pressed "sign out" here, and the files are still behind the Back button. */
    public function test_a_device_that_is_put_out_loses_the_pages_kept_for_the_back_button(): void
    {
        $this->signIn('phone');
        $this->on('phone', 'GET', '/invoices')->assertOk();
        $this->person->update(['password' => Hash::make(self::NEW)]);

        $this->on('phone', 'GET', '/invoices')->assertRedirect('/login');

        $this->assertTrue($this->on('phone', 'GET', '/login')->viewData('page')['clearHistory'] ?? false, 'the key is thrown away');
    }
}
