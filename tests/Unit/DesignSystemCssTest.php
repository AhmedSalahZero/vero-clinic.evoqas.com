<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Checks the stylesheet files (no database, no browser).
 * Run:  php artisan test --filter=DesignSystemCssTest
 */
class DesignSystemCssTest extends TestCase
{
    private const PARTS = [
        'tokens', 'base', 'login', 'shell', 'controls', 'cards',
        'tables', 'charts', 'dialogs', 'modules', 'responsive', 'print',
    ];

    /** Files where a forced rule is legitimate (reduced motion, printing, the [hidden] attribute). */
    private const MAY_FORCE = ['base', 'print', 'responsive'];

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = dirname(__DIR__, 2);
    }

    private function css(string $part): string
    {
        $file = "{$this->root}/resources/css/vero/{$part}.css";
        $this->assertFileExists($file, "Missing CSS file: {$part}.css");

        return file_get_contents($file);
    }

    private function strip(string $css): string
    {
        return preg_replace('~/\*.*?\*/~s', '', $css);
    }

    public function test_every_file_exists_and_app_css_imports_it(): void
    {
        $app = file_get_contents("{$this->root}/resources/css/app.css");

        foreach (self::PARTS as $part) {
            $this->assertNotSame('', trim($this->css($part)), "{$part}.css is empty");
            $this->assertStringContainsString("./vero/{$part}.css", $app, "app.css does not import {$part}.css");
        }
    }

    public function test_no_stray_css_files_are_left_unimported(): void
    {
        $found = array_map(fn ($f) => basename($f, '.css'), glob("{$this->root}/resources/css/vero/*.css"));
        $this->assertEqualsCanonicalizing(self::PARTS, $found);
    }

    public function test_braces_are_balanced_in_every_file(): void
    {
        foreach (self::PARTS as $part) {
            $css = preg_replace('~url\([^)]*\)~', '', $this->strip($this->css($part)));
            $this->assertSame(substr_count($css, '{'), substr_count($css, '}'), "Unbalanced braces in {$part}.css");
        }
    }

    public function test_forced_rules_are_kept_to_the_files_that_need_them(): void
    {
        foreach (array_diff(self::PARTS, self::MAY_FORCE) as $part) {
            $this->assertStringNotContainsString('!important', $this->strip($this->css($part)), "{$part}.css forces a rule");
        }
    }

    public function test_light_and_dark_colours_are_both_defined(): void
    {
        $tokens = $this->strip($this->css('tokens'));

        $this->assertStringContainsString('[data-theme=dark]', str_replace('"', '', $tokens));
        foreach (['--bg', '--ink', '--line'] as $token) {
            $this->assertGreaterThanOrEqual(2, substr_count($tokens, $token.':'), "{$token} needs a light and a dark value");
        }
    }

    public function test_the_sidebar_collapse_rules_exist(): void
    {
        $shell = $this->strip($this->css('shell'));

        $this->assertStringContainsString('data-side', $shell);
        $this->assertStringContainsString('.side-toggle', $shell);
    }

    public function test_arabic_layout_relies_on_direction_not_hard_left_right(): void
    {
        $all = '';
        foreach (['shell', 'cards', 'tables', 'controls'] as $part) {
            $all .= $this->strip($this->css($part));
        }
        // Logical properties (inset-inline, margin-inline, padding-inline) keep Arabic correct automatically.
        $this->assertGreaterThan(5, preg_match_all('/(inline-start|inline-end|margin-inline|padding-inline|inset-inline)/', $all));
    }

    public function test_left_to_right_values_stand_on_the_same_edge_as_the_rest_in_arabic(): void
    {
        $this->assertStringContainsString(':root[dir="rtl"] .kv dd[dir="ltr"]{text-align:start}', $this->css('cards'));
        $this->assertStringContainsString(':root[dir="rtl"] .cover dd[dir="ltr"]{text-align:end}', $this->css('cards'));
    }
}
