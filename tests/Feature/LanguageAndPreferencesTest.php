<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class LanguageAndPreferencesTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_can_switch_language_on_the_login_page(): void
    {
        $this->post('/locale', ['locale' => 'ar'])->assertRedirect();

        $this->get('/login')->assertInertia(fn (Assert $p) => $p->where('locale', 'ar')->where('dir', 'rtl'));
    }

    public function test_signed_in_user_language_is_saved_and_applied(): void
    {
        $user = $this->makeUser(UserRole::Owner);

        $this->actingAs($user)->post('/preferences', ['language' => 'ar'])->assertRedirect();
        $this->assertSame('ar', $user->fresh()->language);

        $this->get('/dashboard')->assertInertia(fn (Assert $p) => $p
            ->where('locale', 'ar')
            ->where('dir', 'rtl')
            ->where('ui.dashboard', 'لوحة التحكم'));
    }

    public function test_theme_is_saved(): void
    {
        $user = $this->makeUser(UserRole::Doctor);

        $this->actingAs($user)->post('/preferences', ['theme' => 'dark'])->assertRedirect();
        $this->assertSame('dark', $user->fresh()->theme);
    }

    public function test_invalid_preferences_are_rejected(): void
    {
        $this->actingAs($this->makeUser(UserRole::Doctor))
            ->post('/preferences', ['language' => 'fr'])->assertSessionHasErrors('language');
    }

    public function test_menu_labels_exist_in_both_languages(): void
    {
        foreach (config('clinic.navigation') as $group) {
            $this->assertNotEmpty($group['en']);
            $this->assertNotEmpty($group['ar']);
            foreach ($group['items'] as $item) {
                $this->assertNotEmpty($item['en'], $item['id']);
                $this->assertNotEmpty($item['ar'], $item['id']);
            }
        }
    }

    public function test_screen_text_has_the_same_keys_in_english_and_arabic(): void
    {
        $en = array_keys(require base_path('lang/en/ui.php'));
        $ar = array_keys(require base_path('lang/ar/ui.php'));

        $this->assertSame([], array_values(array_diff($en, $ar)), 'Missing in Arabic');
        $this->assertSame([], array_values(array_diff($ar, $en)), 'Missing in English');
    }

    public function test_every_clinic_module_has_a_label_on_screen(): void
    {
        $ui = require base_path('lang/en/ui.php');

        foreach (array_keys(config('clinic.features')) as $key) {
            $this->assertArrayHasKey("feat_{$key}", $ui);
        }
    }

    /** The names start with "ال" already, and Laravel puts the word "today" of a rule in the sentence as it is. */
    public function test_an_arabic_refusal_has_no_double_article_and_no_english_word(): void
    {
        app()->setLocale('ar');
        $days = [];
        foreach (\Illuminate\Support\Facades\File::allFiles(app_path('Http')) as $file) {
            preg_match_all("/'([a-z_]+)'\s*=>\s*\[[^\]]*'(?:after|before)_or_equal:today'/", $file->getContents(), $found);
            array_push($days, ...$found[1]);
        }
        $days = array_unique($days);
        $this->assertGreaterThan(7, count($days), 'control: the dates were found');

        $refused = \Illuminate\Support\Facades\Validator::make(
            ['branch_id' => 9, 'role' => 'x'] + array_fill_keys($days, '2090-01-01'),
            ['branch_id' => 'in:1', 'role' => 'in:a'] + array_fill_keys($days, 'before_or_equal:today'),
        )->errors()->all();
        $this->assertCount(2 + count($days), $refused);
        foreach ($refused as $sentence) {
            $this->assertDoesNotMatchRegularExpression('/[a-z]|الـ?ال/u', $sentence);
        }
    }

    public function test_the_language_stays_after_signing_out(): void
    {
        $user = $this->makeUser(UserRole::Owner, null, ['language' => 'ar']);

        $this->actingAs($user)->post('/logout')->assertRedirect('/');
        app()->setLocale('en');                                     // a new request starts from the default again
        $this->get('/login')->assertInertia(fn (Assert $p) => $p->where('locale', 'ar')->where('dir', 'rtl'));
    }

    public function test_somebody_signed_out_in_the_middle_of_work_keeps_the_language_and_reads_why(): void
    {
        $user = $this->makeUser(UserRole::Receptionist, null, ['language' => 'ar']);
        $this->actingAs($user)->get('/dashboard')->assertOk();
        $user->update(['is_active' => false]);

        $this->get('/dashboard')->assertRedirect('/login');
        app()->setLocale('en');
        $this->get('/login')->assertInertia(fn (Assert $p) => $p->where('locale', 'ar')
            ->where('errors.email', trans('errors.account_suspended', [], 'ar')));
    }
}
