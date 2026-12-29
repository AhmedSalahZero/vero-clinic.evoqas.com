<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** What keeps the tests away from real data, and keeps browser output out of the tests folder. */
class TestSetupTest extends TestCase
{
    #[DataProvider('realDatabases')]
    public function test_a_database_that_is_not_a_test_one_is_refused(string $name): void
    {
        $this->expectException(RuntimeException::class);

        \Tests\TestCase::refuseUnlessTestDatabase($name);
    }

    public static function realDatabases(): array
    {
        return [['vero_clinic'], ['vero_clinic_journey'], ['vero_clinic_test_copy'], ['']];
    }

    public function test_the_test_databases_are_accepted(): void
    {
        \Tests\TestCase::refuseUnlessTestDatabase('vero_clinic_test');
        \Tests\TestCase::refuseUnlessTestDatabase('vero_clinic_browser_test');

        $this->addToAssertionCount(2);
    }

    public function test_the_tests_folder_holds_no_browser_scripts_or_output(): void
    {
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__), \FilesystemIterator::SKIP_DOTS)) as $file) {
            $output = preg_match('/\.(png|jpe?g|gif|webp|pdf|webm|mp4|zip|html?)$/i', $file->getFilename());
            $browser = preg_match('/\.[cm]?js$/', $file->getFilename()) && preg_match('/[\'"](@playwright\/test|playwright|puppeteer)[\'"]/', (string) file_get_contents($file->getPathname()));
            if ($output || $browser) {
                $found[] = $file->getPathname();
            }
        }

        $this->assertSame([], $found, 'Browser scripts belong in e2e/, and their output in storage/e2e-run/.');
    }
}
