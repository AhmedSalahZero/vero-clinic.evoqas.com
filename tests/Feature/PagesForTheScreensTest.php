<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use App\Support\Navigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\BillsPatients;
use Tests\Concerns\FillsClinic;
use Tests\TestCase;

/**
 * What the server really sends to every page of a filled clinic, kept in tests/Fixtures/pages for the screen guards (tests/js/guards).
 * The pages are read from the routes: a new page makes this test fail until its file is written, and so does a page component that no file opens.
 * The values may differ between runs. The names of the fields may not: a field added, renamed or removed on the server fails here.
 *
 * To write the files again, look at the difference, then run the guards:
 *   UPDATE_FIXTURES=1 XDEBUG_MODE=off vendor/bin/phpunit -c phpunit.local.xml tests/Feature/PagesForTheScreensTest.php
 */
class PagesForTheScreensTest extends TestCase
{
    use RefreshDatabase, BillsPatients, FillsClinic;

    private const FOLDER = __DIR__.'/../Fixtures/pages';

    /** Addresses that are not a page: files, lists for a search box, links that only redirect. */
    private const NOT_PAGES = [
        'home', 'auditor.home', 'verification.verify', 'storage.local', 'GET up',
        'appointments.availability', 'appointments.patients', 'billing.patients', 'claims.claimable', 'diagnoses.search', 'drugs.search', 'lab.patients', 'radiology.patients', 'patients.duplicates',
        'auditlog.export', 'platform.activity.export', 'closing.file', 'bills.receipt', 'expenses.receipt', 'data.download', 'employees.documents.download', 'patients.documents.download',
        'investigations.files.download', 'imports.template', 'statements.excel', 'tax.excel',
    ];

    /** The same page with another tab or choice shows other data: route name => [short name => address part]. */
    private const ALSO = [
        'aging.index' => ['insurers' => 'tab=insurers', 'suppliers' => 'tab=suppliers'],
        'appointments.index' => ['week' => 'view=week'],
        'assets.index' => ['depreciation' => 'tab=depreciation', 'financing' => 'tab=financing'],
        'attendance.index' => ['leave' => 'tab=leave', 'rules' => 'tab=rules'],
        'claims.index' => ['aging' => 'tab=aging'],
        'doctors.index' => ['terms' => 'tab=ct'],
        'packages.index' => ['catalog' => 'tab=catalog'],
        'patients.show' => ['timeline' => 'tab=tl', 'history' => 'tab=mh', 'bills' => 'tab=bill', 'documents' => 'tab=doc'],
        'statements.index' => ['balance' => 'tab=bs', 'cash' => 'tab=cf&compare=1'],
        'tax.index' => ['wht' => 'tab=wht'],
        'visits.show' => ['orders' => 'tab=o', 'prescription' => 'tab=r', 'bill' => 'tab=b'],
    ];

    /** Data every page gets. It is kept once (the texts are read from lang/, the menus from _menus.json), so the files stay small. */
    private const SHARED = ['ui', 'auth_t', 'nav', 'csrf_token'];

    protected function tearDown(): void
    {
        $this->stopBilling();
        parent::tearDown();
    }

    public function test_the_saved_pages_are_what_the_server_sends(): void
    {
        $this->fillClinic();
        $menus = [];
        $pages = [];
        foreach ($this->addresses() as $file => [$who, $url, $session]) {
            $pages[$file] = $this->page($file, $who, $url, 'en', $session, $menus);
            $arabic = $this->page($file, $who, $url, 'ar', $session, $menus);
            if ($this->own($arabic) !== $this->own($pages[$file])) {
                $pages["{$file}.ar"] = $arabic;          // the server wrote some of its texts in Arabic
            }
        }
        $pages['_menus'] = $menus;

        if (getenv('UPDATE_FIXTURES')) {
            array_map('unlink', glob(self::FOLDER.'/*.json'));
            @mkdir(self::FOLDER, 0775, true);
            foreach ($pages as $file => $page) {
                file_put_contents(self::FOLDER."/{$file}.json", json_encode($page, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)."\n");
            }
        }

        $saved = array_map(fn ($f) => basename($f, '.json'), glob(self::FOLDER.'/*.json'));
        $this->assertEqualsCanonicalizing(array_keys($pages), $saved, 'A page was added or removed: write the files again (see the top of this file).');

        $changed = [];
        foreach ($pages as $file => $page) {
            $old = json_decode(file_get_contents(self::FOLDER."/{$file}.json"), true);
            if (($old['component'] ?? null) !== ($page['component'] ?? null)) {
                $changed[$file] = 'another page component';
            } elseif ($file !== '_menus' && $this->fields($old) !== $this->fields($page)) {
                $changed[$file] = ['new' => array_slice(array_diff($this->fields($page), $this->fields($old)), 0, 5), 'gone' => array_slice(array_diff($this->fields($old), $this->fields($page)), 0, 5)];
            }
        }
        $this->assertSame([], $changed, 'The server sends these pages other fields than the saved ones: write the files again (see the top of this file).');

        $components = array_unique(array_filter(array_column($pages, 'component')));
        $files = array_map(fn ($f) => substr($f, strlen(resource_path('js/Pages/')), -4), $this->vueFiles(resource_path('js/Pages')));
        $parts = array_filter($files, fn ($f) => str_starts_with($f, 'Dashboards/'));             // drawn inside Dashboard.vue, one for each role (see addresses())
        $this->assertSame([], array_values(array_diff($files, $components, $parts)), 'No saved page opens these screens.');
    }

    /** Every page: file name => [who, address, session]. Read from the routes, so a new page is here by itself. */
    private function addresses(): array
    {
        $c = $this->c;
        $numbers = [
            'user' => $c['doctor'], 'patient' => $c['patient'], 'visit' => $c['visit'], 'asset' => $c['loanAsset'], 'run' => $c['payrollPaid'], 'employee' => $c['employee'], 'doctor' => $c['doctor'], 'statement' => $c['commission'],
            'investigation' => $c['released'], 'patientPackage' => $c['package'], 'claim' => $c['claimAnswered'], 'invoice' => $c['due'], 'payment' => $c['payment'], 'creditNote' => $c['creditNote'], 'insurer' => $c['insurer'],
            'contract' => $c['contract'], 'service' => $c['cons'], 'bill' => $c['bill'], 'supplier' => $c['supplier'], 'issue' => $c['issue'], 'entry' => $c['manualEntry'], 'adjustment' => $c['adjustment'], 'company' => $c['fresh'],
        ];
        $words = ['token' => ['' => 'abc'], 'code' => ['' => '1010'], 'module' => ['' => $this->unbuiltModule()], 'type' => ['patients' => 'patients', 'services' => 'services', 'opening' => 'opening'],
            'tab' => array_combine($tabs = ['revenue', 'visits', 'patients', 'doctors', 'insurance', 'lab', 'cash', 'people'], $tabs)];
        $guest = ['login' => '', 'password.request' => '', 'password.reset' => '?email=person@example.test', 'verification.notice' => ''];

        $out = [];
        $unknown = [];
        foreach (Route::getRoutes() as $route) {
            $name = $route->getName() ?? 'GET '.$route->uri();
            if (! in_array('GET', $route->methods(), true) || in_array($name, self::NOT_PAGES, true)) {
                continue;
            }
            $who = isset($guest[$name]) ? null : match (true) {
                str_starts_with($name, 'platform.') => $c['super'],
                $name === 'closing.create' => $c[UserRole::Accountant->value],
                default => $c['owner'],
            };
            $given = [];
            $choices = ['' => null];
            foreach ($route->parameterNames() as $p) {
                if (isset($words[$p])) {
                    $choices = array_map(fn ($w) => [$p => $w], $words[$p]);
                } elseif (isset($numbers[$p])) {
                    $given[$p] = $numbers[$p]->id;
                } else {
                    $unknown[] = "{$name}: {{$p}}";
                    continue 2;
                }
            }
            foreach ($choices as $suffix => $word) {
                $out[$name.($suffix === '' ? '' : "-{$suffix}")] = [$who, route($name, $given + ($word ?? []), false).($guest[$name] ?? ''), $name === 'verification.notice' ? ['verification' => ['pending_email' => 'person@example.test']] : []];
            }
            foreach (self::ALSO[$name] ?? [] as $suffix => $query) {
                $out["{$name}-{$suffix}"] = [$who, route($name, $given, false)."?{$query}", []];
            }
        }
        $this->assertSame([], $unknown, 'A page with a new kind of record in its address: give it one in addresses().');

        foreach (UserRole::cases() as $role) {
            $out["dashboard-{$role->value}"] = [$c[$role->value], '/dashboard', []];
        }

        // records in another state show other parts of the page
        return $out + [
            'invoices.show-draft' => [$c['owner'], "/invoices/{$c['draft']->id}", []],
            'invoices.show-insured' => [$c['owner'], "/invoices/{$c['claimable']->id}", []],
            'invoices.show-discount' => [$c['owner'], "/invoices/{$c['discounted']->id}", []],
            'claims.show-draft' => [$c['owner'], "/claims/{$c['claimDraft']->id}", []],
            'claims.show-sent' => [$c['owner'], "/claims/{$c['claimSent']->id}", []],
            'claims.show-refused' => [$c['owner'], "/claims/{$c['claimRefused']->id}", []],
            'claims.show-paid' => [$c['owner'], "/claims/{$c['claimPaid']->id}", []],
            'visits.show-finished' => [$c['owner'], "/visits/{$c['finished']->id}", []],
            'investigations.show-open' => [$c['owner'], "/investigations/{$c['labRequest']->id}", []],
            'investigations.show-scan' => [$c['owner'], "/investigations/{$c['scanRequest']->id}", []],
            'payroll.show-draft' => [$c['owner'], "/payroll/{$c['payroll']->id}", []],
            'payroll.show-posted' => [$c['owner'], "/payroll/{$c['payrollPosted']->id}", []],
            'assets.show-owned' => [$c['owner'], "/assets/{$c['asset']->id}", []],
            'assets.edit-new' => [$c['owner'], "/assets/{$c['newAsset']->id}/edit", []],
            'employees.show-left' => [$c['owner'], "/employees/{$c['left']->id}", []],
            'patients.show-insured' => [$c['owner'], "/patients/{$c['insured']->id}", []],
            'doctors.show-owes' => [$c['owner'], "/doctors/{$c['doctorOwes']->id}", []],
            'commissions.show-unpaid' => [$c['owner'], "/commissions/{$c['commission2']->id}", []],
            'closing.show-auditor' => [$c[UserRole::Auditor->value], "/auditor/closing/adjustments/{$c['adjustment']->id}", []],
            'monthend.index-auditor' => [$c[UserRole::Auditor->value], '/month-end?month=2026-01', []],
            'monthend.index-year' => [$c['yearOpenOwner'], '/month-end?month=2025-12', []],
            'monthend.index-closed' => [$c['yearClosedOwner'], '/month-end?month=2025-12', []],
            'imports.show-preview' => [$c['owner'], $this->uploaded(), []],
            'opening.index-new' => [$c['freshOwner'], '/opening-balances', []],
            'opening.index-saved' => [$c['openedOwner'], '/opening-balances', []],
            'cashier.index-closed' => [$c[UserRole::Cashier->value], '/cashier', []],
            'patients.index-empty' => [$c['freshOwner'], '/patients', []],
            'invoices.index-empty' => [$c['freshOwner'], '/invoices', []],
            'dashboard-new-clinic' => [$c['freshOwner'], '/dashboard', []],
            'setup.show-platform' => [$c['super'], "/setup?company={$c['fresh']->id}&step=2", []],
        ];
    }

    private function page(string $file, ?User $who, string $url, string $language, array $session, array &$menus): array
    {
        Cache::flush();
        $this->flushSession();
        if ($who) {
            $who = $who->fresh();
            $who->forceFill(['language' => $language])->save();
            $this->actingAs($who);
        } else {
            auth()->logout();
        }
        config(['auth_verification.enabled' => str_starts_with($file, 'verification.')]);
        $r = $this->withSession($session + ['locale' => $language])->get($url);
        $this->assertSame(200, $r->getStatusCode(), "{$file} ({$url}) did not open: add it to NOT_PAGES, or give it what it needs. ".$r->headers->get('Location').' '.($r->exception?->getMessage() ?? ''));
        $this->assertNotNull($r->original, "{$file} ({$url}) is not a page: add it to NOT_PAGES.");
        $page = json_decode(json_encode($r->viewData('page')), true);
        if ($who) {
            $menus[$this->menuOf($page)] = $page['props']['nav'];
            $this->assertArrayHasKey('list', $page['props']['branches'], "{$file} sends its own 'branches', which hides the branch switcher and says 0 branches in the menu: call it 'branch_list'.");
        }

        return ['component' => $page['component'], 'url' => $page['url'], 'props' => array_diff_key($page['props'], array_flip(self::SHARED))];
    }

    /** Whose menu: the guards look it up by role (and by clinic, because a clinic may have parts of the app switched off). */
    private function menuOf(array $page): string
    {
        return $page['props']['auth']['user']['role'];
    }

    /** The data of the page itself, without the person, the language and what every page gets. */
    private function own(array $page): array
    {
        return array_diff_key($page['props'], array_flip(['auth', 'locale', 'dir', 'flash', 'errors', 'branches']));
    }

    /** A module that is still a "coming soon" page. When all are built, take the Module page out. */
    private function unbuiltModule(): string
    {
        $id = collect(Navigation::for($this->c['owner']))->flatMap(fn ($g) => collect($g['items'])->pluck('id'))->first(fn ($id) => ! Navigation::isBuilt($id));
        $this->assertNotNull($id, 'every module is built: the Module page is no longer needed');

        return $id;
    }

    /** The address of the preview of a file with a good row and a row with a mistake. */
    private function uploaded(): string
    {
        $this->actingAs($this->c['owner']);
        Cache::flush();
        $r = $this->post('/imports/patients/preview', ['file' => $this->sheet("Name,Arabic name,Gender,Phone\nHala Samir,,F,01005556667\n,,X,\n")]);

        return str_replace('http://localhost', '', (string) $r->headers->get('Location'));
    }

    private function vueFiles(string $folder): array
    {
        $out = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $f) {
            $f->getExtension() === 'vue' && $out[] = $f->getPathname();
        }

        return $out;
    }

    /** @return list<string> the names of all the fields, once each: the rows of a list and record numbers count as one */
    private function fields(mixed $value, string $at = ''): array
    {
        $out = [];
        foreach (is_array($value) ? $value : [] as $key => $inner) {
            $here = $at.'.'.preg_replace('/\d+/', '#', (string) $key);
            $out[$here] = true;
            $out += array_flip($this->fields($inner, $here));
        }
        $names = array_keys($out);
        sort($names);

        return $names;
    }
}
