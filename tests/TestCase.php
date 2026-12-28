<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Concerns\CreatesClinics;

abstract class TestCase extends BaseTestCase
{
    // makeCompany(), makeUser() and makeTeam() live in tests/Concerns/CreatesClinics.php
    use CreatesClinics;

    protected function setUp(): void
    {
        parent::setUp();

        // Pages are tested without needing the compiled front end.
        $this->withoutVite();
    }
}
