<?php

namespace Tests\Security;

use PHPUnit\Framework\Attributes\Group;
use Tests\Security\Support\SourceScan;
use Tests\TestCase;

/** Reads the settings files: safe defaults, nothing private committed, no developer tools shipped to the live server. */
#[Group('security')]
class ConfigurationSecurityTest extends TestCase
{
    private function read(string $relative): string
    {
        $path = SourceScan::root().'/'.$relative;
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    public function test_debug_is_off_unless_someone_turns_it_on(): void
    {
        $this->assertMatchesRegularExpression("/'debug'\s*=>\s*\(bool\)\s*env\('APP_DEBUG',\s*false\)/", $this->read('config/app.php'), '[SEC-CONFIG-DEBUG · HIGH] The default for APP_DEBUG must be false: a live server that forgets the setting would print internal details on every error.');
    }

    public function test_the_session_cookie_is_secure_on_the_live_server(): void
    {
        $this->assertMatchesRegularExpression("/'secure'\s*=>\s*env\('SESSION_SECURE_COOKIE'/", $this->read('config/session.php'));
        $this->assertStringContainsString("=== 'production'", $this->read('config/session.php'), '[SEC-CONFIG-COOKIE · HIGH] On a production server the cookie must default to https-only.');
        $this->assertStringContainsString("forceScheme('https')", $this->read('app/Providers/AppServiceProvider.php'), '[SEC-CONFIG-HTTPS · HIGH] Production must force https links.');
    }

    public function test_the_private_settings_file_is_never_shared(): void
    {
        $ignore = $this->read('.gitignore');

        $this->assertMatchesRegularExpression('/^\/?\.env$/m', $ignore, '[SEC-CONFIG-ENV · CRITICAL] .env (passwords, keys) is not in .gitignore.');
        $this->assertMatchesRegularExpression('/^APP_KEY=\s*$/m', $this->read('.env.example'), '[SEC-CONFIG-ENV · CRITICAL] .env.example contains a real application key.');
        $this->assertDoesNotMatchRegularExpression('/^(DB_PASSWORD|MAIL_PASSWORD|AWS_SECRET_ACCESS_KEY)=\S+/m', $this->read('.env.example'), '[SEC-CONFIG-ENV · CRITICAL] .env.example contains a real password.');
        $this->assertFileDoesNotExist(SourceScan::root().'/.env.production');
    }

    public function test_no_developer_tool_is_installed_for_the_live_server(): void
    {
        $composer = json_decode($this->read('composer.json'), true);
        $live = array_keys($composer['require'] ?? []);

        foreach (['laravel/telescope', 'barryvdh/laravel-debugbar', 'spatie/laravel-ignition', 'itsgoingd/clockwork'] as $tool) {
            $this->assertNotContains($tool, $live, "[SEC-CONFIG-DEVTOOL · MEDIUM] {$tool} is in 'require'. Developer tools belong in 'require-dev' so a live install (composer install --no-dev) leaves them out.");
        }
    }

    public function test_the_demo_clinic_with_its_known_passwords_is_never_seeded_on_a_live_server(): void
    {
        $seeder = $this->read('database/seeders/DatabaseSeeder.php');

        $this->assertMatchesRegularExpression("/environment\('local',\s*'testing'\)/", $seeder, '[SEC-CONFIG-DEMO · CRITICAL] The demo users (all with the same password) must only be created on a local or test machine.');
    }

    public function test_passwords_are_stored_hashed_with_a_slow_hash(): void
    {
        $this->assertMatchesRegularExpression("/'password'\s*=>\s*'hashed'/", $this->read('app/Models/User.php'), '[SEC-CONFIG-HASH · HIGH] The password column must be cast to hashed.');
        $this->assertMatchesRegularExpression('/BCRYPT_ROUNDS=(1[0-9]|[2-9][0-9])/', $this->read('.env.example'), '[SEC-CONFIG-HASH · MEDIUM] The example setting must use at least 10 bcrypt rounds.');
    }

    public function test_the_service_worker_does_not_keep_signed_in_pages(): void
    {
        $vite = $this->read('vite.config.js');

        $this->assertStringContainsString('VitePWA', $vite);
        $this->assertDoesNotMatchRegularExpression('/urlPattern:[^\n]*(dashboard|patients|invoices|\.\*)/i', $vite, '[SEC-CONFIG-SW · HIGH] The offline cache must never store signed-in pages (one clinic\'s books could be shown to the next person on the same device).');
    }
}
