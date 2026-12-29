<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\BillsPatients;
use Tests\Concerns\FillsClinic;
use Tests\TestCase;

/**
 * Which boxes of which form the server really refuses. Every form is sent again and again with one box spoiled, and the names of the
 * refused boxes are kept in tests/Fixtures/refusals.json ("typed" are the boxes a person writes in, and why they were refused). tests/js/guards/refusals.spec.js then checks that the page of the form shows the
 * message of each of them: a refusal that the page does not show looks to the person like a button that does nothing.
 *
 *     UPDATE_FIXTURES=1 vendor/bin/phpunit tests/Feature/RefusalsForTheScreensTest.php      # after a change of rules
 */
class RefusalsForTheScreensTest extends TestCase
{
    use RefreshDatabase, BillsPatients, FillsClinic;

    private const FILE = __DIR__.'/../Fixtures/refusals.json';

    protected function tearDown(): void
    {
        $this->stopBilling();
        parent::tearDown();
    }

    public function test_the_saved_list_is_what_the_server_refuses_today(): void
    {
        $this->fillClinic();
        $list = [];
        foreach ($this->forms() as $name => [$who, $url, $body]) {
            $route = Route::getRoutes()->getByName(preg_replace('/^POST | \d+$/', '', $name));
            $refused = $typed = [];
            foreach (Arr::dot($body) + array_filter($body, 'is_array') as $box => $value) {
                foreach ($this->spoiled($value) as $why => $bad) {
                    $data = $body;
                    Arr::set($data, $box, $bad);
                    Cache::flush();
                    $this->flushSession();
                    $who ? $this->actingAs($who->fresh()) : auth()->logout();
                    DB::beginTransaction();
                    $this->call($this->verbOf($name), $url, $data, [], $this->filesIn($data));
                    DB::rollBack();
                    $keys = array_map(fn ($k) => preg_replace('/\.\d+(?=\.|$)/', '.0', $k), session('errors')?->keys() ?? []);
                    array_push($refused, ...$keys);
                    $box = preg_replace('/\.\d+(?=\.|$)/', '.0', (string) $box);
                    if (in_array($box, $keys, true)) {
                        $typed[$box][] = $why;
                    }
                }
            }
            // A box that refuses any other word is not typed but picked from a list, unless it is one of these.
            $typed = array_filter($typed, fn ($why, $box) => ! str_ends_with($box, '_id') && ! in_array('list', $why, true)
                && (! in_array('other', $why, true) || preg_match('/email|phone|password|code/', $box)), ARRAY_FILTER_USE_BOTH);
            $typed = array_map(fn ($why) => array_values(array_unique($why)), $typed);
            ksort($typed);
            $refused = array_values(array_unique($refused));
            sort($refused);
            if ($refused) {
                $list[$name] = ['method' => $this->verbOf($name), 'uri' => '/'.ltrim(($route ?? Route::getRoutes()->getByName('login'))->uri(), '/'), 'boxes' => $refused, 'typed' => (object) $typed];
            }
        }
        ksort($list);

        if (getenv('UPDATE_FIXTURES')) {
            file_put_contents(self::FILE, json_encode($list, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
        }
        $this->assertFileExists(self::FILE);
        $this->assertSame(json_decode(file_get_contents(self::FILE), true), json_decode(json_encode($list), true), 'The rules of a form changed. Run this test with UPDATE_FIXTURES=1, then tests/js/guards/refusals.spec.js.');
    }

    /** @return array<string, mixed> why it will be refused => the value */
    private function spoiled(mixed $value): array
    {
        return match (true) {
            is_array($value) => ['list' => [], 'list ' => 'x'],
            $value instanceof UploadedFile => ['empty' => '', 'not a file' => 'x'],
            is_bool($value) => ['list' => 'x'],
            is_numeric($value) && ! (is_string($value) && preg_match('/^0\d|^\d{6,}/', $value)) => ['empty' => '', 'below zero' => -5, 'too big' => 9999999999999, 'not a number' => 'x'],
            is_string($value) && preg_match('/^\d{4}-\d\d(-\d\d)?$/', $value) === 1 => ['empty' => '', 'not a date' => 'x', 'too old' => '1900-01-01', 'too late' => '2099-01-01'],
            default => ['empty' => '', 'other' => 'Another text', 'too long' => str_repeat('x', 5000)],
        };
    }
}
