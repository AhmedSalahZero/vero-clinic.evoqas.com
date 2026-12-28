<?php

namespace Tests\Security;

use App\Enums\UserRole;
use App\Support\PasswordRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/** The front door: lock-out, same answers for everybody, single-use reset links, password rules, safe cookies. */
#[Group('security')]
class AuthenticationSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_five_wrong_passwords_lock_the_account_even_for_the_right_password(): void
    {
        $user = $this->makeUser(UserRole::Owner);

        for ($i = 0; $i < 5; $i++) {
            $this->from('/login')->post('/login', ['email' => $user->email, 'password' => 'wrong-'.$i]);
        }

        $this->from('/login')->post('/login', ['email' => $user->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_an_unknown_email_and_a_wrong_password_get_the_same_message(): void
    {
        $user = $this->makeUser(UserRole::Owner);

        $this->from('/login')->post('/login', ['email' => $user->email, 'password' => 'not-the-password']);
        $known = session('errors')->first('email');

        $this->from('/login')->post('/login', ['email' => 'nobody-here@example.test', 'password' => 'not-the-password']);
        $unknown = session('errors')->first('email');

        $this->assertNotEmpty($known);
        $this->assertSame($known, $unknown, '[SEC-ENUM · MEDIUM] The sign-in page answers differently for a real and an unknown e-mail, so a stranger can list the clinic staff.');
    }

    public function test_forgot_password_gives_the_same_answer_for_a_real_and_an_unknown_email(): void
    {
        Notification::fake();
        $user = $this->makeUser(UserRole::Owner);

        $real = $this->from('/forgot-password')->post('/forgot-password', ['email' => $user->email]);
        $real->assertRedirect('/login')->assertSessionHasNoErrors();
        $realStatus = session('status');

        $unknown = $this->from('/forgot-password')->post('/forgot-password', ['email' => 'stranger@example.test']);
        $unknown->assertRedirect('/login')->assertSessionHasNoErrors();

        $this->assertNotEmpty($realStatus);
        $this->assertSame($realStatus, session('status'), '[SEC-ENUM · MEDIUM] "Forgot password" tells a stranger whether an e-mail belongs to an account.');
    }

    public function test_a_reset_link_works_once_only(): void
    {
        $user = $this->makeUser(UserRole::Owner);
        $token = Password::broker()->createToken($user);

        $this->post('/reset-password', ['token' => $token, 'email' => $user->email, 'password' => 'Fresh#Pass99x', 'password_confirmation' => 'Fresh#Pass99x'])
            ->assertSessionHasNoErrors();
        $this->post('/logout');

        $this->post('/reset-password', ['token' => $token, 'email' => $user->email, 'password' => 'Second#Try77y', 'password_confirmation' => 'Second#Try77y'])
            ->assertSessionHasErrors();

        $this->assertTrue(Hash::check('Fresh#Pass99x', $user->fresh()->password), '[SEC-RESET · HIGH] A used reset link changed the password again.');
        $this->assertFalse(Hash::check('Second#Try77y', $user->fresh()->password));
    }

    public function test_a_reset_with_a_made_up_link_is_refused(): void
    {
        $user = $this->makeUser(UserRole::Owner);

        $this->post('/reset-password', ['token' => 'made-up-token', 'email' => $user->email, 'password' => 'Fresh#Pass99x', 'password_confirmation' => 'Fresh#Pass99x'])
            ->assertSessionHasErrors();

        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_the_password_rule_asks_for_ten_characters_a_capital_a_number_and_a_symbol(): void
    {
        $refused = [
            'Abcdef#12'      => 'only 9 characters',
            'abcdefgh#12'    => 'no capital letter',
            'Abcdefgh#hij'   => 'no number',
            'Abcdefgh1234'   => 'no symbol',
            '1234567890#'    => 'no letter',
        ];
        foreach ($refused as $password => $why) {
            $this->assertTrue(
                Validator::make(['password' => $password], ['password' => [PasswordRules::defaults()]])->fails(),
                "[SEC-PASSWORD · MEDIUM] '{$password}' ({$why}) must be refused."
            );
        }

        $this->assertTrue(
            Validator::make(['password' => 'Abcdef#123'], ['password' => [PasswordRules::defaults()]])->passes(),
            'A 10-character password with a capital, a number and a symbol must be accepted.'
        );
    }

    public function test_a_new_user_cannot_be_created_with_a_short_password(): void
    {
        $owner = $this->makeUser(UserRole::Owner);

        $this->actingAs($owner)->post('/users', [
            'name' => 'Short Pass', 'email' => 'short.pass@example.test', 'role' => 'cashier', 'language' => 'en',
            'password' => 'Short#1a', 'password_confirmation' => 'Short#1a',
        ])->assertSessionHasErrors('password');
    }

    public function test_the_session_cookie_is_protected(): void
    {
        $this->assertTrue((bool) config('session.http_only'), '[SEC-COOKIE · HIGH] Scripts in the browser can read the session cookie.');
        $this->assertContains(config('session.same_site'), ['lax', 'strict'], '[SEC-COOKIE · MEDIUM] The session cookie is sent along with requests from other websites.');
        $this->assertLessThanOrEqual(480, (int) config('session.lifetime'), '[SEC-COOKIE · MEDIUM] Sessions stay open for more than 8 hours of inactivity.');
    }

    public function test_signing_out_ends_the_session(): void
    {
        $user = $this->makeUser(UserRole::Cashier);

        $this->actingAs($user)->get('/dashboard')->assertOk();
        $this->post('/logout');

        $this->assertGuest();
        $this->get('/dashboard')->assertRedirect('/login');
    }
}
