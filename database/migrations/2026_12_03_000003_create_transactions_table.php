<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('type', 7);
            $table->unsignedBigInteger('category_id');
            $table->foreignId('weekly_period_id')->constrained()->restrictOnDelete();
            $table->bigInteger('amount'); // whole rupiah
            $table->date('transaction_date');
            $table->string('description', 255)->nullable();
            $table->string('source', 20)->default('telegram');
            $table->timestamps();

            $table->foreign(['category_id', 'type'])->references(['id', 'type'])->on('categories')->restrictOnDelete();
            $table->index(['user_id', 'transaction_date']);
            $table->index(['user_id', 'weekly_period_id']);
            $table->index('category_id');
        });

        DB::statement("ALTER TABLE transactions ADD CONSTRAINT transactions_type_check CHECK (type IN ('income', 'expense'))");
        DB::statement('ALTER TABLE transactions ADD CONSTRAINT transactions_amount_check CHECK (amount > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('transactions');
    }
};
