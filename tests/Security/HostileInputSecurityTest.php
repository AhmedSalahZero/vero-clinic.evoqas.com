<?php

namespace Tests\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\BillsPatients;
use Tests\Concerns\FillsClinic;
use Tests\TestCase;

/**
 * Strange values in every box of every form. The forms come from FillsClinic::forms(), and EveryFormTest fails when an address that writes
 * is missing there, so a new form is tried by itself. One box at a time, the rest of the form stays correct, and nothing is kept.
 *
 *   · the app never breaks (no page 500);
 *   · a value that means nothing (a list, "NaN", 31 February, the year 20261) is refused, not turned into something else and saved;
 *   · a text is saved as it was typed, and is made harmless when it is shown (SourceCodeSecurityTest looks for v-html).
 */
#[Group('security')]
class HostileInputSecurityTest extends TestCase
{
    use RefreshDatabase, BillsPatients, FillsClinic;

    private const TYPED = 'سارة 🦷 <script>alert(1)</script> "x" & \'y\'';

    /** Boxes where a strange value may pass, and why it does no harm. */
    private const HARMLESS = [
        'POST login remember'             => 'anything but "on" means no',
        'appointments.store waiting_id'   => 'only looks for a waiting patient to take off the list',
        'claims.remove invoice_id'        => 'takes nothing out of the claim when the invoice is not in it',
        'lab.tests.save fields.0.ref_low' => 'a normal range may start below zero (base excess)',
        'investigations.save supplier_id'    => 'not used while the test is done in the clinic, and checked when it is sent outside',
        'investigations.release supplier_id' => 'the same',
        'doctors.run doctor_id'          => 'only narrows the list of doctors: nothing is made for a number nobody has',
        'assets.update source'           => 'not used when an asset is edited: it keeps its source',
    ];

    /** Texts that the app leaves out on purpose in the form that is tried here. */
    private const LEFT_OUT = [
        'investigations.save findings', 'investigations.save impression',    // a lab test has values, a scan has findings
        'investigations.release findings', 'investigations.release impression',
        'investigations.save external_ref', 'investigations.release external_ref',    // done in the clinic
        'invoices.update lines.0.approval_number',                           // the service of this line needs no approval
        'assets.update source',
    ];

    /** @var array{broken: list<string>, taken: list<string>, changed: list<string>, tries: int}|null */
    private static ?array $seen = null;

    protected function tearDown(): void
    {
        $this->stopBilling();
        parent::tearDown();
    }

    public static function tearDownAfterClass(): void
    {
        self::$seen = null;
        parent::tearDownAfterClass();
    }

    public function test_no_strange_value_breaks_the_app(): void
    {
        $this->assertSame([], $this->seen()['broken']);
    }

    public function test_a_value_that_means_nothing_is_refused(): void
    {
        $this->assertSame([], $this->seen()['taken']);
    }

    public function test_a_text_is_saved_as_it_was_typed(): void
    {
        $this->assertSame([], $this->seen()['changed']);
    }

    /** What a screen says about its own boxes ("was", "touched") is typed by nobody, but anybody can send it. */
    public function test_strange_values_in_what_a_screen_says_it_changed_break_nothing(): void
    {
        $this->fillClinic();
        $forms = $this->forms();
        $said = ['patients.update' => 'was', 'visits.update' => 'was', 'visits.vitals' => 'was', 'investigations.save' => 'was', 'investigations.release' => 'was',
            'visits.prescriptions' => 'touched', 'visits.services' => 'touched', 'visits.orders' => 'touched', 'invoices.update' => 'touched'];
        $broken = [];
        $tries = 0;
        foreach ($said as $name => $word) {
            [$who, $url, $body] = $forms[$name];
            $names = $word === 'was' ? array_keys($body) : [];
            $strange = ['a word' => 'word', 'a number' => 7, 'nothing' => null, 'an empty list' => [], 'words' => ['x', self::TYPED, "a\0b", "\xB1\x31#1"], 'lists' => [['y' => ['z']], ['w']], 'nothing in it' => [null],
                'a list in each box' => array_fill_keys($names, ['x' => ['y']]), 'a long text in each box' => array_fill_keys($names, str_repeat('x', 70000)), 'nothing in each box' => array_fill_keys($names, null), 'many' => array_fill(0, 3000, 'x')];
            foreach ($strange as $what => $bad) {
                Cache::flush();
                $this->flushSession();
                $this->actingAs($who->fresh());
                $level = DB::transactionLevel();
                DB::beginTransaction();
                $r = $this->call($this->verbOf($name), $url, [$word => $bad] + $body);
                DB::rollBack($level);
                $tries++;
                if ($r->getStatusCode() >= 500) {
                    $broken[] = "{$name} {$word}: {$what} — ".mb_substr((string) $r->exception?->getMessage(), 0, 140);
                }
            }
        }
        $this->assertSame(99, $tries);
        $this->assertSame([], $broken);
    }

    /** The date box of a browser takes "26" as the year 0026 and lets a person type 20261. */
    public function test_a_mistyped_year_never_reaches_the_books(): void
    {
        $this->fillClinic();
        [$who, $url, $body] = $this->forms()['invoices.update'];
        $id = (int) basename($url);
        $wrong = [];
        foreach (['2026-10-30' => '2026-10-30', '0026-10-30' => null, '20261-10-30' => null, '2026-10-30 -2000 years' => null] as $typed => $expected) {
            DB::beginTransaction();
            Cache::flush();
            $this->actingAs($who->fresh())->call('PUT', $url, ['invoice_date' => $typed] + $body);
            $kept = (string) DB::table('invoices')->where('id', $id)->value('invoice_date');
            Cache::flush();
            $this->post("/invoices/{$id}/issue");
            $posted = DB::table('journal_entries')->where('source_type', \App\Models\Invoice::class)->where('source_id', $id)->value('date');
            DB::rollBack();
            if ($expected !== null) {
                $this->assertSame([$expected, $expected], [$kept, (string) $posted], 'control: a correct date is kept and posted');
            } elseif ($posted !== null && substr((string) $posted, 0, 4) !== '2026') {
                $wrong[] = "{$typed} was posted on {$posted}";
            }
        }
        $this->assertSame([], $wrong);
    }

    private function seen(): array
    {
        if (self::$seen !== null) {
            return self::$seen;
        }
        $this->fillClinic();
        $out = ['broken' => [], 'taken' => [], 'changed' => [], 'tries' => 0];
        $saved = [];
        Event::listen('eloquent.saved: *', function ($event, $models) use (&$saved) {
            $saved[] = json_encode(array_map(fn ($v) => is_string($v) && json_validate($v) ? json_decode($v, true) : $v, $models[0]->getAttributes()), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        });

        foreach ($this->forms() as $name => [$who, $url, $body]) {
            foreach (Arr::dot($body) + array_filter($body, 'is_array') as $box => $value) {
                if (preg_match('/\.[1-9]\d*(\.|$)/', $box)) {
                    continue;                                                            // the second row of a list has the same rules as the first
                }
                foreach ($this->strange((string) $box, $value) as $what => $bad) {
                    $data = $body;
                    Arr::set($data, $box, $bad);
                    Cache::flush();
                    $this->flushSession();
                    $who ? $this->actingAs($who->fresh()) : auth()->logout();
                    $saved = [];
                    $level = DB::transactionLevel();
                    DB::beginTransaction();
                    $r = $this->call($this->verbOf($name), $url, $data, [], $this->filesIn($data));
                    DB::rollBack($level);
                    $out['tries']++;

                    $accepted = $r->getStatusCode() < 400 && ! session('errors')?->any() && ! session('error');
                    if ($r->getStatusCode() >= 500) {
                        $out['broken'][] = "{$name} {$box}: {$what} — ".mb_substr((string) $r->exception?->getMessage(), 0, 140);
                    } elseif ($what === 'typed') {
                        if ($accepted && $saved !== [] && ! in_array("{$name} {$box}", self::LEFT_OUT, true) && ! str_contains(implode($saved), trim(json_encode(self::TYPED, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), '"'))) {
                            $out['changed'][] = "{$name} {$box}";
                        }
                    } elseif ($accepted && $what !== 'null byte' && ! isset(self::HARMLESS["{$name} {$box}"])) {
                        $out['taken'][] = "{$name} {$box}: {$what}";
                    }
                }
            }
        }
        $this->assertGreaterThan(2000, $out['tries']);

        return self::$seen = $out;
    }

    /** @return array<string, mixed> what is tried in a box, by the kind of value that belongs there */
    private function strange(string $box, mixed $value): array
    {
        if (is_array($value)) {
            return ['a word for a list' => 'word'];
        }
        $last = (string) collect(explode('.', $box))->last();
        $list = ['a list' => ['x' => ['y']]];

        return $list + match (true) {
            $value instanceof UploadedFile => ['a text for a file' => 'paper.pdf'],
            is_bool($value) => ['a word' => 'maybe', 'the number 7' => 7],
            is_string($value) && preg_match('/^\d{4}-\d\d$/', $value) === 1 => ['month 13' => '2026-13', 'a word' => 'someday'],
            is_string($value) && preg_match('/^\d{4}-\d\d-\d\d$/', $value) === 1 => ['31 February' => '2026-02-31', 'the year 20261' => '20261-10-02', 'the year 26' => '0026-10-02', 'a word' => 'someday'],
            str_ends_with($last, '_id') && $last !== 'national_id' => ['below zero' => -5, 'nobody has it' => 987654321, 'a word' => $value.'abc'],   // MySQL reads "7abc" as 7
            is_int($value) || is_float($value) => ['below zero' => -5, 'too big' => 99999999999999999999, 'more than any number' => '1e999', 'NaN' => 'NaN', 'a number and a word' => '12abc'],
            default => ['too long' => str_repeat('x', 70000), 'typed' => self::TYPED, 'null byte' => "a\0b"],
        };
    }
}
