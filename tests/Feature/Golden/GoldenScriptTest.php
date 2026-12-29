<?php

namespace Tests\Feature\Golden;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/** The expected numbers of the golden month come from make.py alone, and make.py knows nothing about the app. */
class GoldenScriptTest extends TestCase
{
    private const FOLDER = __DIR__.'/../../Fixtures/golden';

    /** Words that would mean the script reads the app, its database or its answers. */
    private const FORBIDDEN = '/\b(subprocess|socket|urllib|http|requests|sqlite3|pymysql|importlib|ctypes|artisan|localhost|popen|system|exec|eval|compile|__import__)\b|\bopen\s*\(|\.read_(text|bytes)\s*\(|\.php\b/';

    private static function code(): string
    {
        return preg_replace(['/"""[\s\S]*?"""/', '/#.*$/m'], '', file_get_contents(self::FOLDER.'/make.py'));
    }

    public function test_the_script_uses_only_arithmetic_and_dates(): void
    {
        preg_match_all('/^\s*(?:from\s+(\S+)\s+import.*|import\s+(.+))$/m', self::code(), $m);
        $used = array_values(array_unique(array_filter(array_merge($m[1], ...array_map(fn ($i) => array_map('trim', explode(',', $i)), $m[2])))));
        sort($used);
        $this->assertSame(['collections', 'datetime', 'decimal', 'json', 'pathlib', 'sys'], $used);
        $this->assertSame(0, preg_match(self::FORBIDDEN, self::code(), $found), 'make.py mentions '.($found[0] ?? ''));
        $this->assertSame(1, substr_count(self::code(), 'Path('), 'the only file it touches is the one it writes');
    }

    public function test_the_search_for_calls_to_the_app_finds_them(): void
    {
        foreach (['subprocess.run(["php"])', 'open("app/x")', 'Path("a").read_text()', 'x = "InvoiceMath.php"', 'import socket', '__import__("os")'] as $line) {
            $this->assertSame(1, preg_match(self::FORBIDDEN, $line), $line);
        }
    }

    public function test_month_json_is_what_the_script_writes_when_it_runs_alone(): void
    {
        $python = (new ExecutableFinder())->find('python3');
        if (! $python) {
            $this->markTestSkipped('python3 is not installed here');
        }

        // a copy in an empty folder, with an empty environment: there is no app near it to ask
        $folder = sys_get_temp_dir().'/golden-'.bin2hex(random_bytes(6));
        mkdir($folder);
        copy(self::FOLDER.'/make.py', "{$folder}/make.py");
        $run = new Process([$python, '-I', "{$folder}/make.py"], $folder, array_fill_keys(array_keys(getenv()), false));
        $run->run();
        $written = is_file("{$folder}/month.json") ? file_get_contents("{$folder}/month.json") : '';
        array_map('unlink', glob("{$folder}/*") ?: []);
        rmdir($folder);

        $this->assertTrue($run->isSuccessful(), $run->getErrorOutput());
        $this->assertTrue($written === file_get_contents(self::FOLDER.'/month.json'), 'month.json was edited by hand, or make.py changed: run python3 tests/Fixtures/golden/make.py');
    }
}
