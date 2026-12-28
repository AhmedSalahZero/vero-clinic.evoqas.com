<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * English and Arabic server messages must match. Run:  php artisan test --filter=TranslationsTest
 * (The words on the screens are also checked by `npm test`, tests/js/i18n.spec.js.)
 */
class TranslationsTest extends TestCase
{
    private string $lang;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lang = dirname(__DIR__, 2).'/lang';
    }

    private function flatten(array $array, string $prefix = ''): array
    {
        $out = [];
        foreach ($array as $key => $value) {
            is_array($value) ? $out += $this->flatten($value, "{$prefix}{$key}.") : $out["{$prefix}{$key}"] = $value;
        }

        return $out;
    }

    public function test_both_languages_have_the_same_files(): void
    {
        $en = array_map('basename', glob("{$this->lang}/en/*.php"));
        $ar = array_map('basename', glob("{$this->lang}/ar/*.php"));
        sort($en);
        sort($ar);

        $this->assertSame($en, $ar);
    }

    public function test_every_file_has_the_same_keys_and_no_empty_text(): void
    {
        foreach (glob("{$this->lang}/en/*.php") as $file) {
            $name = basename($file);
            $en = $this->flatten(require $file);
            $ar = $this->flatten(require "{$this->lang}/ar/{$name}");

            $this->assertSame([], array_values(array_diff(array_keys($en), array_keys($ar))), "{$name}: missing in Arabic");
            // validation.php: English is deliberately thin (Laravel's own English messages are used),
            // so Arabic may hold more keys there.
            if ($name !== 'validation.php') {
                $this->assertSame([], array_values(array_diff(array_keys($ar), array_keys($en))), "{$name}: missing in English");
            }

            foreach ([$en, $ar] as $set) {
                foreach ($set as $key => $text) {
                    $this->assertNotSame('', trim((string) $text), "{$name}: '{$key}' is empty");
                }
            }
        }
    }

    public function test_placeholders_match_in_both_languages(): void
    {
        foreach (glob("{$this->lang}/en/*.php") as $file) {
            $name = basename($file);
            if ($name === 'validation.php') {
                continue; // Laravel's own wording
            }
            $en = $this->flatten(require $file);
            $ar = $this->flatten(require "{$this->lang}/ar/{$name}");

            foreach ($en as $key => $text) {
                preg_match_all('/:([a-z_]+)/i', (string) $text, $e);
                preg_match_all('/:([a-z_]+)/i', (string) ($ar[$key] ?? ''), $a);
                sort($e[1]);
                sort($a[1]);
                $this->assertSame($e[1], $a[1], "{$name}: '{$key}' placeholders differ");
            }
        }
    }
}
