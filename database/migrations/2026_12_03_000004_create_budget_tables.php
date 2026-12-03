<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('monthly_budgets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // null = overall expense budget for the month
            $table->foreignId('category_id')->nullable()->constrained()->restrictOnDelete();
            $table->date('month'); // always the 1st of the month
            $table->bigInteger('amount'); // whole rupiah
            $table->timestamps();
        });

        DB::statement('CREATE UNIQUE INDEX monthly_budgets_user_month_category_unique ON monthly_budgets (user_id, month, category_id) NULLS NOT DISTINCT');
        DB::statement('ALTER TABLE monthly_budgets ADD CONSTRAINT monthly_budgets_amount_check CHECK (amount > 0)');
        DB::statement('ALTER TABLE monthly_budgets ADD CONSTRAINT monthly_budgets_month_check CHECK (EXTRACT(DAY FROM month) = 1)');

        Schema::create('budget_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('monthly_budget_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('threshold'); // percent of budget, e.g. 80 or 100
            $table->timestamp('sent_at');
            $table->timestamps();

            $table->unique(['monthly_budget_id', 'threshold']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('budget_notifications');
        Schema::dropIfExists('monthly_budgets');
    }
};
