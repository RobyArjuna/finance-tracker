<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // RefreshDatabase wipes the database: never let tests run against a non-test database.
        $db = config('database.connections.'.config('database.default').'.database');
        if (! str_ends_with((string) $db, '_test')) {
            throw new \RuntimeException("Refusing to run tests against database [{$db}].");
        }
    }
}
