<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Company;
use App\Models\User;
use App\Notifications\TrialEndingNotification;
use App\Services\Auth\EmailVerificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * The four emails of the app, as they really leave it: the invitation, the password reset, the sign-in code and "your subscription ends".
 * Each one in both languages, in its designed part and in its plain text part. Then the daily command that sends the last one.
 */
class EmailsTest extends TestCase
{
    use RefreshDatabase;

    private Company $clinic;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-02 07:00:00');
        config(['mail.default' => 'array', 'mail.asset_url' => 'https://clinic.example', 'auth_verification.enabled' => true]);
        $this->clinic = $this->makeCompany(['name' => 'Nile Clinics', 'name_ar' => 'عيادات النيل', 'subscription_ends_at' => '2026-11-07']);
        $this->owner = $this->makeUser(UserRole::Owner, $this->clinic, ['name' => 'Karim', 'email' => 'karim@nile.test']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public static function languages(): array
    {
        return ['English' => ['en'], 'Arabic' => ['ar']];
    }

    // ── what is written, and to whom ────────────────────────────────────

    #[DataProvider('languages')]
    public function test_the_invitation(string $language): void
    {
        $this->actingAs($this->owner)->post('/users', ['name' => 'Salma', 'email' => 'salma@nile.test', 'role' => 'receptionist', 'language' => $language, 'branch_id' => null])->assertSessionHasNoErrors()->assertSessionHas('success');

        $mail = $this->onlyMail();
        $clinic = $language === 'ar' ? 'عيادات النيل' : 'Nile Clinics';
        $this->assertWritten($mail, 'salma@nile.test', $language, __('emails.invitation.subject', ['clinic' => $clinic], $language), 'invitation', ['Salma', $clinic, config('clinic.roles.receptionist.'.$language)]);

        // the link opens the page where the person chooses a password, and that password works
        auth()->logout();
        $this->chooseAPasswordWith($mail, 'salma@nile.test');
    }

    #[DataProvider('languages')]
    public function test_the_password_reset(string $language): void
    {
        $this->owner->update(['language' => $language]);
        $this->makeUser(UserRole::Cashier, $this->clinic, ['email' => 'other@nile.test']);

        $this->post('/forgot-password', ['email' => 'karim@nile.test'])->assertSessionHasNoErrors();

        $mail = $this->onlyMail();
        $this->assertWritten($mail, 'karim@nile.test', $language, __('emails.reset_password.subject', [], $language), 'reset_password', ['Karim']);
        $this->chooseAPasswordWith($mail, 'karim@nile.test');
    }

    public function test_nobody_is_written_to_when_the_address_has_no_account(): void
    {
        $this->post('/forgot-password', ['email' => 'stranger@example.test'])->assertSessionHasNoErrors();

        $this->assertCount(0, $this->mails());
    }

    #[DataProvider('languages')]
    public function test_the_sign_in_code(string $language): void
    {
        $new = $this->makeUser(UserRole::Nurse, $this->clinic, ['name' => 'Nadia', 'email' => 'nadia@nile.test', 'language' => $language, 'email_verified_at' => null]);
        app(EmailVerificationService::class)->issueAndSend($new);

        $mail = $this->onlyMail();
        $this->assertSame(1, preg_match('/\b\d{6}\b/', (string) $mail->getTextBody(), $code), 'no code of six digits in the plain text');
        $this->assertWritten($mail, 'nadia@nile.test', $language, __('emails.verify_code.subject', [], $language), 'verify_code', ['Nadia', $code[0]]);
        $this->assertStringContainsString('dir="ltr"', $mail->getHtmlBody(), 'the code is a number: it reads from the left in Arabic too');

        $wrong = $code[0] === '000000' ? '111111' : '000000';
        $this->post('/verify-email', ['email' => 'nadia@nile.test', 'code' => $wrong])->assertSessionHasErrors('code');
        $this->post('/verify-email', ['email' => 'nadia@nile.test', 'code' => $code[0]])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($new);
        $this->assertNotNull($new->fresh()->email_verified_at);
    }

    #[DataProvider('languages')]
    public function test_the_end_of_the_subscription(string $language): void
    {
        $this->owner->update(['language' => $language]);

        $this->artisan('subscriptions:notify-expiring')->assertSuccessful();

        $this->assertWritten($this->onlyMail(), 'karim@nile.test', $language, trans_choice('emails.subscription_ending.subject', 5, ['days' => 5], $language), 'subscription_ending', ['Karim', '2026-11-07']);
    }

    /** The part that a watch, a screen reader or a plain mail program reads. */
    #[DataProvider('languages')]
    public function test_the_plain_text_of_the_subscription_email(string $language): void
    {
        $this->owner->update(['language' => $language]);

        $this->artisan('subscriptions:notify-expiring')->assertSuccessful();

        $text = (string) $this->onlyMail()->getTextBody();
        $this->assertDoesNotMatchRegularExpression('/\bemails\.[a-z_]+/', $text, 'it shows keys of the language file');
        $this->assertStringContainsString(__('emails.subscription_ending.heading', [], $language), $text);
        $this->assertStringContainsString('2026-11-07', $text);
    }

    public function test_the_arabic_subscription_email_calls_the_clinic_by_its_arabic_name(): void
    {
        $this->owner->update(['language' => 'ar']);

        $this->artisan('subscriptions:notify-expiring')->assertSuccessful();

        $this->assertStringContainsString('عيادات النيل', $this->onlyMail()->getHtmlBody());
    }

    #[DataProvider('languages')]
    public function test_the_subscription_email_reads_well_when_one_day_or_none_is_left(string $language): void
    {
        $wrong = $language === 'ar' ? ['خلال 0 أيام', 'خلال 1 أيام'] : ['in 0 days', 'in 1 days'];
        foreach (['2026-11-02', '2026-11-03'] as $i => $end) {
            $this->clinic->forceFill(['subscription_ends_at' => $end])->save();
            $mail = (new TrialEndingNotification($this->clinic, $i))->toMail($this->owner->forceFill(['language' => $language]));
            $this->assertStringNotContainsString($wrong[$i], $mail->subject);
        }
    }

    // ── the daily command ───────────────────────────────────────────────

    public function test_the_reminder_is_scheduled_every_morning(): void
    {
        $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'subscriptions:notify-expiring'));

        $this->assertNotNull($event);
        $this->assertSame('0 7 * * *', $event->expression);
    }

    public function test_the_first_and_the_last_day_of_the_warning_week(): void
    {
        foreach (['yesterday' => ['2026-11-01', 0], 'today' => ['2026-11-02', 1], 'in 7 days' => ['2026-11-09', 1], 'in 8 days' => ['2026-11-10', 0]] as $when => [$end, $mails]) {
            Notification::fake();
            $this->clinic->fresh()->forceFill(['subscription_ends_at' => $end, 'expiry_notified_at' => null])->save();
            $this->artisan('subscriptions:notify-expiring')->assertSuccessful();
            Notification::assertSentToTimes($this->owner, TrialEndingNotification::class, $mails);
            $this->assertSame($mails === 1, $this->clinic->fresh()->expiry_notified_at !== null, "ends {$when}");
        }

        Notification::fake();
        $this->clinic->fresh()->forceFill(['subscription_ends_at' => null, 'expiry_notified_at' => null])->save();
        $this->artisan('subscriptions:notify-expiring')->assertSuccessful();
        Notification::assertNothingSent();
    }

    public function test_only_the_active_owners_of_that_clinic_are_written_to(): void
    {
        Notification::fake();
        $second = $this->makeUser(UserRole::Owner, $this->clinic);
        $left = $this->makeUser(UserRole::Owner, $this->clinic, ['is_active' => false]);
        $notVerified = $this->makeUser(UserRole::Owner, $this->clinic, ['email_verified_at' => null]);
        $staff = array_map(fn ($role) => $this->makeUser($role, $this->clinic), array_filter(UserRole::cases(), fn ($r) => ! in_array($r, [UserRole::Owner, UserRole::SuperAdmin], true)));
        $elsewhere = $this->makeUser(UserRole::Owner, $this->makeCompany(['subscription_ends_at' => '2027-12-31']));
        $suspended = $this->makeUser(UserRole::Owner, $this->makeCompany(['subscription_ends_at' => '2026-11-05', 'is_active' => false]));

        $this->artisan('subscriptions:notify-expiring')->assertSuccessful();

        Notification::assertSentTo([$this->owner, $second], TrialEndingNotification::class);
        Notification::assertNotSentTo([$left, $notVerified, $elsewhere, $suspended, $this->makeUser(UserRole::SuperAdmin), ...$staff], TrialEndingNotification::class);
        Notification::assertSentTimes(TrialEndingNotification::class, 2);
    }

    /** The command runs at 07:00 every day: the mails of a clinic whose last day is 9 November leave on the 2nd, 5th and 8th. */
    public function test_it_is_sent_again_after_three_days_and_not_every_morning(): void
    {
        $this->clinic->forceFill(['subscription_ends_at' => '2026-11-09'])->save();
        $sent = [];
        for ($day = 0; $day < 10; $day++) {
            Notification::fake();
            Carbon::setTestNow(Carbon::parse('2026-11-02 07:00:00')->addDays($day));
            $this->artisan('subscriptions:notify-expiring')->assertSuccessful();
            Notification::sent($this->owner, TrialEndingNotification::class)->isNotEmpty() && $sent[] = now()->day;
        }

        $this->assertSame([2, 5, 8], $sent);
    }

    public function test_running_it_twice_the_same_morning_sends_once(): void
    {
        Notification::fake();
        $this->artisan('subscriptions:notify-expiring')->assertSuccessful();
        $this->artisan('subscriptions:notify-expiring')->assertSuccessful();

        Notification::assertSentTimes(TrialEndingNotification::class, 1);
    }

    public function test_a_mail_that_could_not_be_sent_is_tried_again_the_next_morning(): void
    {
        config(['queue.default' => 'database']);                    // as on the server: a mail put in the queue would count as sent
        $this->app->bind(\Illuminate\Notifications\Channels\MailChannel::class, fn () => new class
        {
            public function send(): void
            {
                throw new \RuntimeException('the mail server is down');
            }
        });

        $this->artisan('subscriptions:notify-expiring')->assertSuccessful();

        $this->assertTrue($this->clinic->fresh()->expiry_notified_at === null, 'nobody was told, but the clinic is marked as told for three days');
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** @return list<Email> */
    private function mails(): array
    {
        return collect(app('mailer')->getSymfonyTransport()->messages())->map(fn ($m) => $m->getOriginalMessage())->values()->all();
    }

    private function onlyMail(): Email
    {
        $mails = $this->mails();
        $this->assertCount(1, $mails);

        return $mails[0];
    }

    /** @param list<string> $facts what both parts of the mail have to say */
    private function assertWritten(Email $mail, string $to, string $language, string $subject, string $texts, array $facts): void
    {
        $this->assertSame([$to], array_map(fn ($a) => $a->getAddress(), $mail->getTo()));
        $this->assertSame([], [...$mail->getCc(), ...$mail->getBcc()]);
        $this->assertSame($subject, $mail->getSubject());

        $html = (string) $mail->getHtmlBody();
        $this->assertStringContainsString('<html lang="'.$language.'" dir="'.($language === 'ar' ? 'rtl' : 'ltr').'">', $html, 'the designed part of the mail has no frame: no direction, logo or colours');
        $this->assertStringContainsString('https://clinic.example/images/', $html);

        foreach (['the designed part' => html_entity_decode(strip_tags($html), ENT_QUOTES), 'the plain text' => html_entity_decode((string) $mail->getTextBody(), ENT_QUOTES)] as $part => $text) {
            $text = trim(preg_replace('/\s+/u', ' ', $text));
            foreach ([...$facts, __("emails.{$texts}.heading", ['clinic' => $facts[1] ?? ''], $language), __("emails.{$texts}.closing", [], $language)] as $fact) {
                $this->assertStringContainsString($fact, $text, "{$part} ({$language})");
            }
            $this->assertDoesNotMatchRegularExpression('/\bemails\.[a-z_]+/', $text, "{$part} ({$language}) shows a key of the language file");
            $this->assertDoesNotMatchRegularExpression('/(^|\s):[a-z]+\b/', $text, "{$part} ({$language}) has an empty place");
            if ($language === 'ar') {
                $sentences = preg_replace('~https?://\S+|Vero Clinics|Karim|Salma|Nadia|Nile Clinics|'.preg_quote((string) config('app.name'), '~').'~', '', $text);
                $this->assertDoesNotMatchRegularExpression('/[A-Za-z]{3,}/', preg_replace('/@media.*?}\s*}/s', '', $sentences), "{$part}: English words in the Arabic mail");
            }
        }
    }

    /** Opens the link of the mail as a person does, chooses a password, and signs in with it. */
    private function chooseAPasswordWith(Email $mail, string $email): void
    {
        $this->assertSame(1, preg_match('~href="(https?://[^"]+/reset-password/[^"]+)"~', (string) $mail->getHtmlBody(), $m), 'no link in the mail');
        $link = html_entity_decode($m[1]);
        $this->assertStringContainsString($link, html_entity_decode((string) $mail->getTextBody()), 'the plain text has another link');
        $this->assertStringStartsWith(rtrim((string) config('app.url'), '/').'/', $link);

        $page = $this->get($link)->assertOk()->viewData('page');
        $this->assertSame('Auth/ResetPassword', $page['component']);
        $this->assertSame($email, $page['props']['email']);

        Cache::flush();
        $this->post('/reset-password', ['token' => $page['props']['token'], 'email' => $page['props']['email'], 'password' => 'Fresh#Pass99x', 'password_confirmation' => 'Fresh#Pass99x'])->assertSessionHasNoErrors()->assertRedirect('/dashboard');
        $this->assertTrue(Hash::check('Fresh#Pass99x', User::query()->where('email', $email)->firstOrFail()->password));
        $this->get('/dashboard')->assertOk();
    }
}
