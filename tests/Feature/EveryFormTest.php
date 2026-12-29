<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BillsPatients;
use Tests\Concerns\FillsClinic;
use Tests\TestCase;

/** The list of correct requests the screens and the security tests start from (tests/Concerns/FillsClinic.php) is complete and really correct. */
class EveryFormTest extends TestCase
{
    use RefreshDatabase, BillsPatients, FillsClinic;

    /** These answer with a message on purpose: the code is not the real one, and nobody has "entered" the clinic. */
    private const REFUSED = ['verification.verify-code', 'verification.resend', 'organization.exit'];

    protected function tearDown(): void
    {
        $this->stopBilling();
        parent::tearDown();
    }

    public function test_every_address_that_writes_has_a_correct_request_in_the_list_and_the_app_accepts_it(): void
    {
        $this->fillClinic();
        $forms = $this->forms();
        $named = array_unique(array_map(fn ($f) => $f === 'POST login' ? $f : explode(' ', $f)[0], array_keys($forms)));
        $this->assertSame([], array_values(array_diff(array_keys($this->writeRoutes()), $named)), 'A new address that writes: add a correct request for it to FillsClinic::forms().');
        $this->assertSame([], array_values(array_diff($named, array_keys($this->writeRoutes()))), 'These addresses are gone: take them out of FillsClinic::forms().');

        $refused = [];
        foreach ($forms as $name => [$who, $url, $body]) {
            $verb = $this->verbOf($name);
            Cache::flush();
            $this->flushSession();
            $who ? $this->actingAs($who->fresh()) : auth()->logout();
            DB::beginTransaction();
            $r = $this->call($verb, $url, $body, [], $this->filesIn($body));
            $errors = session('errors')?->getMessages() ?? [];
            $flash = session('error');
            DB::rollBack();
            if (($r->getStatusCode() >= 400 || $errors || $flash) && ! in_array($name, self::REFUSED, true)) {
                $refused[$name] = $r->getStatusCode().' '.json_encode([$errors, $flash], JSON_UNESCAPED_UNICODE).' '.($r->exception?->getMessage() ?? '');
            }
        }
        $this->assertSame([], $refused);
    }
}
