<?php

namespace Tests\Unit;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** tests/README.md names every test file, every helper and every browser script, and nothing that is gone. */
class TestIndexTest extends TestCase
{
    public function test_the_readme_names_every_file_and_nothing_else(): void
    {
        $files = array_merge(
            $this->files('tests/Feature', '.php'), $this->files('tests/Security', '.php'), $this->files('tests/Unit', '.php'),
            $this->files('tests/Concerns', '.php'), $this->files('tests/js', '.js'), $this->files('e2e', '.mjs'),
        );
        $this->assertGreaterThan(150, count($files));

        preg_match_all('~^\| `((?:tests|e2e)/[^`]+\.(?:php|js|mjs))` \| (.*) \|$~m', $this->readme(), $rows);

        $this->assertSame([], array_values(array_diff($files, $rows[1])), 'add a line for these to tests/README.md');
        $this->assertSame([], array_values(array_diff($rows[1], $files)), 'tests/README.md names files that do not exist');
        $this->assertSame([], array_values(array_diff_key($rows[1], array_unique($rows[1]))), 'tests/README.md names a file twice');
        $this->assertSame([], array_values(array_filter($rows[2], fn ($text) => mb_strlen(trim($text)) < 15)), 'a line of tests/README.md says nothing');
    }

    public function test_the_folders_named_in_the_readme_exist(): void
    {
        preg_match_all('~`(tests/[\w/]+|e2e)/?`~', $this->readme(), $m);

        $this->assertNotEmpty($m[1]);
        foreach (array_unique($m[1]) as $path) {
            $this->assertDirectoryExists(dirname(__DIR__, 2).'/'.rtrim($path, '/'));
        }
    }

    private function readme(): string
    {
        return (string) file_get_contents(dirname(__DIR__).'/README.md');
    }

    /** @return list<string> */
    private function files(string $folder, string $ending): array
    {
        $root = dirname(__DIR__, 2).'/';
        $out = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.$folder, FilesystemIterator::SKIP_DOTS)) as $file) {
            if (str_ends_with($file->getFilename(), $ending)) {
                $out[] = substr($file->getPathname(), strlen($root));
            }
        }
        sort($out);

        return $out;
    }
}
