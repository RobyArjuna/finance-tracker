<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EnvironmentTest extends TestCase
{
    public function test_it_connects_to_postgres(): void
    {
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame(1, DB::selectOne('select 1 as ok')->ok);
    }

    public function test_it_uses_jakarta_time_and_indonesian_locale(): void
    {
        $this->assertSame('Asia/Jakarta', config('app.timezone'));
        $this->assertSame('Asia/Jakarta', now()->getTimezone()->getName());
        $this->assertSame('id', app()->getLocale());
    }
}
