<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('weekly_periods', function (Blueprint $table) {
            $table->id();
            // 1 = week starting at the anchor date; 0 and negatives are weeks before it.
            $table->integer('number')->unique();
            $table->date('start_date')->unique();
            $table->date('end_date')->unique();
            $table->timestamps();
        });

        DB::statement("ALTER TABLE weekly_periods ADD CONSTRAINT weekly_periods_range_check CHECK (end_date = start_date + 6 AND EXTRACT(ISODOW FROM start_date) = 1)");
    }

    public function down(): void
    {
        Schema::dropIfExists('weekly_periods');
    }
};
