<?php

namespace Tests\Feature\Golden;

/** Plays the month once, keeps what the screens and the files showed, and compares it with the expected numbers. */
trait ComparesTheMonth
{
    /** @var array<string, mixed>|null */
    protected static ?array $story = null;

    /** @var array<string, array<string, array>> moment → screen → what it was given */
    protected static array $screens = [];

    /** @var array<string, string> */
    protected static array $files = [];

    /** @var array<string, array<string, int>> */
    protected static array $ids = [];

    /** @var array<int, string> */
    protected static array $gaps = [];

    /** @var array<string, true> */
    protected static array $used = [];

    protected static ?\Throwable $stopped = null;

    /** @var array<int, string> what differs in this test */
    protected static array $notes = [];

    protected function openTheMonth(): void
    {
        self::$notes = [];
        if (self::$story === null) {
            self::$story = self::story();
            try {
                $this->setTheStage();
                $this->play(self::$story);
            } catch (\Throwable $e) {
                self::$stopped = $e;
            }
            self::$gaps = $this->differences;
            self::$used = $this->callers;
            self::$ids = array_map(fn ($rows) => array_map(fn ($row) => $row instanceof \Illuminate\Database\Eloquent\Model ? (int) $row->getKey() : 0, $rows), $this->made);
            \Illuminate\Support\Carbon::setTestNow();
        }
        if (self::$stopped) {
            $this->fail(self::$stopped->getMessage());       // nothing can be compared until the story plays to its end
        }
    }

    public static function tearDownAfterClass(): void
    {
        parent::tearDownAfterClass();
        self::$story = self::$stopped = null;
        self::$screens = self::$files = self::$ids = self::$gaps = self::$used = self::$notes = [];
    }

    /** Opens every screen that shows a number, and keeps it. */
    protected function look(string $moment): void
    {
        $day = self::$story['shots'][$moment]['day'];
        $first = substr($day, 0, 7).'-01';
        $keep = function (string $name, string $who, string $uri) use ($moment) {
            self::$screens[$moment][$name] = array_diff_key($this->screen($who, $uri), ['ui' => 1, 'auth_t' => 1]);
        };

        $keep('trial', 'auditor', "/auditor/trial?as_of={$day}");
        $keep('checks', 'auditor', '/auditor/checks');
        foreach (['patients', 'insurers', 'suppliers'] as $tab) {
            $keep("aging {$tab}", 'owner', "/aging?tab={$tab}");
        }
        foreach (['month' => "from={$first}", 'year' => 'from='.substr($day, 0, 4).'-01-01', 'month_maadi' => "from={$first}&branch=".$this->places['maadi']->id, 'month_heliopolis' => "from={$first}&branch=".$this->places['heliopolis']->id] as $name => $query) {
            $keep("statements {$name}", 'owner', "/statements?{$query}&to={$day}");
        }
        foreach (['accountant', 'manager', 'layla', 'cashier_a', 'hr'] as $who) {
            $keep("dashboard {$who}", $who, '/dashboard');
        }
        $keep('dashboard owner month', 'owner', '/dashboard');
        $keep('dashboard owner ytd', 'owner', '/dashboard?period=ytd');
        if ($moment === 'new_year') {
            return;
        }

        $month = substr($day, 0, 7);
        $keep('journal', 'auditor', "/auditor/journal?from={$first}&to={$day}");
        $keep('ledger', 'auditor', "/auditor/ledger?from={$first}&to={$day}");
        $keep('tax vat', 'accountant', "/tax?tab=vat&month={$month}");
        $keep('tax wht', 'accountant', "/tax?tab=wht&month={$month}");
        foreach (['revenue', 'patients', 'doctors', 'insurance', 'lab', 'cash', 'people'] as $tab) {
            $keep("report {$tab}", 'owner', "/reports/{$tab}?from={$first}&to={$day}");
        }
        foreach (['invoices', 'cashier', 'bills', 'packages', 'doctors', 'assets'] as $list) {
            $keep($list, 'owner', "/{$list}");
        }
        if ($moment === 'last_day') {
            $keep('cashier of cashier_a', 'cashier_a', '/cashier');
            $keep('report cash of November', 'owner', '/reports/cash?from=2035-11-01&to=2035-11-30');
        }
        if ($moment === 'month_done') {
            foreach (['1000', '1010', '1100', '1110', '2000', '2100', '2300', '4040', '5100'] as $code) {
                $keep("ledger {$code}", 'auditor', "/auditor/ledger/{$code}?from={$first}&to={$day}");
            }
            self::$files['report revenue'] = $this->download('owner', "/reports/revenue?from={$first}&to={$day}&export=xlsx");
        }
        if ($moment === 'year_closed') {
            foreach (['invoice' => '/invoices', 'receipt' => '/payments', 'note' => '/credit-notes', 'pack' => '/packages', 'claim' => '/claims', 'bill' => '/bills', 'asset' => '/assets', 'patient' => '/patients', 'supplier' => '/suppliers'] as $kind => $path) {
                foreach ($this->made[$kind] as $key => $row) {
                    $keep(($kind === 'pack' ? 'package' : $kind)." {$key}", 'owner', "{$path}/{$row->id}");
                }
            }
            $keep('payroll', 'owner', '/payroll/'.$this->id('run', 'payroll'));

            foreach (['trial' => "/auditor/trial?as_of={$day}", 'ledger' => "/auditor/ledger?from={$first}&to={$day}", 'journal' => "/auditor/journal?from={$first}&to={$day}"] as $name => $uri) {
                self::$files[$name] = $this->download('auditor', "{$uri}&export=xlsx");
            }
            foreach (['patients', 'insurers', 'suppliers'] as $tab) {
                self::$files["aging {$tab}"] = $this->download('owner', "/aging?tab={$tab}&export=xlsx");
            }
            self::$files['bills'] = $this->download('owner', '/bills?export=xlsx');
            self::$files['expenses'] = $this->download('owner', "/expenses?from={$first}&to={$day}&export=xlsx");
            self::$files['vat'] = $this->download('accountant', "/tax/vat.xlsx?month={$month}");
            $this->send('owner', 'POST', '/statements/issue', ['from' => $first, 'to' => $day, 'compare' => false]);
            self::$files['statements'] = $this->download('owner', '/statements/issued/'.$this->newest(\App\Models\StatementIssue::class, 'pack_of_statements', 'month')->id.'/excel');
            self::$files['export'] = $this->download('owner', '/data-export/download?groups[]=billing&groups[]=accounting');
        }
    }

    // ── looking at what was kept ────────────────────────────────────────

    protected function seen(string $moment, string $screen): array
    {
        return self::$screens[$moment][$screen] ?? $this->fail("The screen \"{$screen}\" was not kept on {$moment}");
    }

    protected function block(string $moment, string $tab, string $key): array
    {
        return collect($this->seen($moment, "report {$tab}")['report']['blocks'])->firstWhere('key', $key) ?? $this->fail("Report {$tab} has no part {$key}");
    }

    protected function kpi(string $moment, string $tab, string $key): array
    {
        return collect($this->block($moment, $tab, 'summary')['items'])->firstWhere('key', $key) ?? $this->fail("Report {$tab} has no figure {$key}");
    }

    protected function same(string $what, mixed $want, mixed $got): void
    {
        $this->addToAssertionCount(1);
        $equal = is_numeric($want) && is_numeric($got) ? abs($want - $got) < 0.005 : $want === $got;
        if (! $equal) {
            self::$notes[] = "{$what}: the rules give ".json_encode($want).', the app shows '.json_encode($got);
        }
    }

    /** Two lists by name. A name that is only in one of them is a difference, unless its amounts are all zero. */
    protected function sameList(string $what, array $want, array $got, bool $sorted = false): void
    {
        if ($sorted) {
            sort($want);
            sort($got);
        }
        $zero = fn ($v) => array_map(fn ($x) => 0, (array) $v);
        foreach (array_unique([...array_keys($want), ...array_keys($got)]) as $key) {
            $a = (array) ($want[$key] ?? $zero($got[$key] ?? 0));
            $b = (array) ($got[$key] ?? $zero($want[$key] ?? 0));
            foreach ($a as $i => $v) {
                $this->same("{$what} {$key}".(count($a) > 1 ? "[{$i}]" : ''), $v, $b[$i] ?? null);
            }
        }
    }

    protected function done(): void
    {
        $this->assertSame([], self::$notes);
    }

    protected function rows(array $rows, string $key, array $fields): array
    {
        $out = [];
        foreach ($rows as $r) {
            $out[$r[$key]] = array_map(fn ($f) => (float) $r[$f], $fields);
        }

        return $out;
    }

    protected function compareIncome(string $what, array $want, array $got): void
    {
        foreach (['revenue' => 'revenue', 'discounts' => 'discounts', 'cost' => 'cost', 'opex' => 'opex', 'other_income' => 'other_income', 'other_expense' => 'other_expense'] as $part) {
            $this->sameList("{$what} {$part}", $want[$part], array_column($got[$part]['lines'], 'amount', 'code'));
        }
        foreach (['net_revenue', 'gross_profit', 'operating_profit', 'net_profit'] as $total) {
            $this->same("{$what} {$total}", $want[$total], $got[$total]);
        }
    }

    // ── files ───────────────────────────────────────────────────────────

    private function unzip(string $bytes): array
    {
        $path = tempnam(sys_get_temp_dir(), 'golden');
        file_put_contents($path, $bytes);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path) === true, 'a real file');
        $out = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $out[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }
        $zip->close();
        unlink($path);

        return $out;
    }

    /** The cells of an Excel file: sheet → row → column. A number is a float, a word a string. */
    protected function sheet(string $file): array
    {
        $sheets = [];
        $parts = $this->unzip(self::$files[$file]);
        for ($n = 1; isset($parts["xl/worksheets/sheet{$n}.xml"]); $n++) {
            $rows = [];
            foreach (simplexml_load_string($parts["xl/worksheets/sheet{$n}.xml"])->sheetData->row as $row) {
                $cells = [];
                foreach ($row->c as $c) {
                    preg_match('/^[A-Z]+/', (string) $c['r'], $m);
                    $column = array_reduce(str_split($m[0]), fn ($sum, $letter) => $sum * 26 + ord($letter) - 64, 0) - 1;
                    $cells[$column] = (string) $c['t'] === 'inlineStr' ? (string) $c->is->t : (float) $c->v;
                }
                $rows[] = $cells;
            }
            $sheets[] = $rows;
        }
        $this->assertNotEmpty($sheets, "{$file} has sheets");

        return $sheets;
    }

    protected function numbers(array $sheet): array
    {
        return array_values(array_filter(array_merge(...array_map('array_values', $sheet)), 'is_float'));
    }

    /** @return array<string, array<int, array<string, string>>> file → rows by heading */
    protected function csvFiles(string $bytes): array
    {
        $out = [];
        foreach ($this->unzip($bytes) as $name => $raw) {
            if (! str_ends_with($name, '.csv')) {
                continue;
            }
            $h = fopen('php://temp', 'r+');
            fwrite($h, preg_replace('/^\xEF\xBB\xBF/', '', $raw));
            rewind($h);
            $head = fgetcsv($h, 0, ',', '"', '');
            $out[basename($name)] = [];
            while (($r = fgetcsv($h, 0, ',', '"', '')) !== false) {
                $out[basename($name)][] = array_combine($head, $r);
            }
            fclose($h);
        }

        return $out;
    }

    // ── the places in app/ that post ────────────────────────────────────

    /** @return array<int, array{0: string, 1: string, 2: int, 3: int}> file, function, first line, last line */
    protected static function placesThatPost(string $folder): array
    {
        $out = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php' && $file->getFilename() !== 'JournalService.php') {
                foreach (self::callsIn(file_get_contents($file->getPathname())) as $call) {
                    $out[] = [str_replace(base_path().'/', '', $file->getPathname()), ...$call];
                }
            }
        }
        sort($out);

        return $out;
    }

    /** @return array<int, array{0: string, 1: int, 2: int}> function, first line, last line of every JournalService::post( and ::reverse( */
    protected static function callsIn(string $code): array
    {
        $tokens = array_values(array_filter(\PhpToken::tokenize($code), fn ($t) => ! $t->isIgnorable()));
        $out = [];
        foreach ($tokens as $i => $t) {
            if (! preg_match('/(^|\\\\)JournalService$/', $t->text) || ($tokens[$i + 1]->text ?? '') !== '::' || ! in_array($tokens[$i + 2]->text ?? '', ['post', 'reverse'], true) || ($tokens[$i + 3]->text ?? '') !== '(') {
                continue;
            }
            $depth = 0;
            for ($j = $i + 3; isset($tokens[$j]); $j++) {
                $depth += match ($tokens[$j]->text) { '(' => 1, ')' => -1, default => 0 };
                if ($depth === 0) {
                    break;
                }
            }
            $out[] = [$tokens[$i + 2]->text, $t->line, $tokens[$j]->line];
        }

        return $out;
    }
}
