<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\View;
use Tests\TestCase;

/** Every e-mail shows the logo, so the picture it points to has to exist in public/. */
class EmailLogoTest extends TestCase
{
    public function test_the_logo_in_emails_is_a_file_that_exists(): void
    {
        config(['mail.asset_url' => 'https://clinic.example']);

        $html = View::make('emails.layout')->render();

        $this->assertSame(1, preg_match('#https://clinic\.example(/images/[^"\']+)#', $html, $m), 'No logo address in the e-mail.');
        $this->assertFileExists(public_path($m[1]));
    }
}
