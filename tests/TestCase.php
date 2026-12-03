<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertTestDatabase();
    }

    /**
     * RefreshDatabase migrates inside setUpTraits(), so the guard must run here, before any table is dropped.
     * (Overriding the trait's beforeRefreshingDatabase() hook would not work: trait methods beat inherited ones.)
     */
    protected function setUpTraits()
    {
        $this->assertTestDatabase();

        return parent::setUpTraits();
    }

    private function assertTestDatabase(): void
    {
        $db = config('database.connections.'.config('database.default').'.database');
        if (! str_ends_with((string) $db, '_test')) {
            throw new \RuntimeException("Refusing to run tests against database [{$db}].");
        }
    }
}
