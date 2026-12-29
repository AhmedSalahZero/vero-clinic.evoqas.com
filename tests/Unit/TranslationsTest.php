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

    /** A refusal in Arabic names the box in Arabic and is an Arabic sentence: not "The lines.0.quantity field must be between 1 and 99". */
    public function test_a_refused_form_is_answered_in_arabic(): void
    {
        $ar     = require "{$this->lang}/ar/validation.php";
        $rules  = 'accepted|after|after_or_equal|array|before|before_or_equal|between|boolean|confirmed|current_password|date|date_format|distinct|email|exists|extensions|file|gt|image|in|integer|list|max|mimes|mimetypes|min|numeric|present|prohibited|regex|required|required_if|required_unless|required_with|required_without|size|string|unique|url';
        $first  = 'bail|required|nullable|sometimes|present|array|integer|string|boolean|file|email|numeric';
        $fields = $used = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2).'/app/Http')) as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            preg_match_all("/'([a-zA-Z_][\\w.*]*)'\\s*=>\\s*(?:\\[\\s*'(?:{$first})[\\w:',]|'(?:required|nullable)[|'])[^\\n]*/", (string) file_get_contents($file->getPathname()), $found, PREG_SET_ORDER);
            foreach ($found as $f) {
                $fields[$f[1]] = true;
                preg_match_all("/'({$rules})(?=[':|])/", substr($f[0], strpos($f[0], '=>')), $r);
                $used += array_flip($r[1]);
            }
        }

        $this->assertGreaterThan(250, count($fields), 'the forms were read');
        $this->assertGreaterThan(20, count($used));
        $this->assertSame([], array_values(array_diff(array_keys($fields), array_keys($ar['attributes']))), 'boxes without an Arabic name');
        $this->assertSame([], array_values(array_diff(array_keys($used), array_keys($ar))), 'rules without an Arabic sentence');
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
                // a counted sentence says :days once per form, and Arabic has more forms than English
                $names = fn (array $found, string $in) => str_contains($in, '|[') ? array_values(array_unique($found)) : $found;
                [$e, $a] = [$names($e[1], (string) $text), $names($a[1], (string) $ar[$key])];
                sort($e);
                sort($a);
                $this->assertSame($e, $a, "{$name}: '{$key}' placeholders differ");
            }
        }
    }
}
