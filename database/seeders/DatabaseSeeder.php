<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /** Runs on every deploy (production has no dev dependencies, so no factories here). */
    public function run(): void
    {
        $this->call(CategorySeeder::class);
    }
}
