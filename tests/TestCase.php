<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;
use Tests\Concerns\CreatesClinics;

abstract class TestCase extends BaseTestCase
{
    // makeCompany(), makeUser() and makeTeam() live in tests/Concerns/CreatesClinics.php
    use CreatesClinics;

    /**
     * The tests empty their database, so a wrong one is refused before that happens: this runs ahead of RefreshDatabase.
     * A cached config is refused too, because it ignores phpunit.xml and points at the database of .env.
     */
    public function createApplication(): Application
    {
        if (is_file(dirname(__DIR__).'/bootstrap/cache/config.php')) {
            throw new RuntimeException('Stopped: the config is cached, so the tests would use the real database. Run: php artisan config:clear');
        }

        $app = parent::createApplication();
        $connection = $app['config']->get('database.default');
        self::refuseUnlessTestDatabase((string) $app['config']->get("database.connections.{$connection}.database"));

        return $app;
    }

    public static function refuseUnlessTestDatabase(string $database): void
    {
        if (! str_ends_with($database, '_test')) {
            throw new RuntimeException("Stopped: the tests empty their database, and '{$database}' is not a test one. Its name must end with _test.");
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Pages are tested without needing the compiled front end.
        $this->withoutVite();
    }
}
