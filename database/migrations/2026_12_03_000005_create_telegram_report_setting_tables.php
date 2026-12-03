<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->bigInteger('telegram_id')->unique();
            $table->bigInteger('chat_id');
            $table->string('username')->nullable();
            $table->timestamps();
        });

        Schema::create('report_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('telegram_user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 10); // weekly | monthly
            $table->date('period_start');
            $table->date('period_end');
            $table->foreignId('weekly_period_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('status', 10)->default('pending'); // pending | sent | failed
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            // One report per recipient per period: prevents duplicate delivery.
            $table->unique(['telegram_user_id', 'type', 'period_start']);
        });

        DB::statement("ALTER TABLE report_logs ADD CONSTRAINT report_logs_type_check CHECK (type IN ('weekly', 'monthly'))");
        DB::statement("ALTER TABLE report_logs ADD CONSTRAINT report_logs_status_check CHECK (status IN ('pending', 'sent', 'failed'))");

        Schema::create('settings', function (Blueprint $table) {
            $table->string('key', 100)->primary();
            $table->jsonb('value')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settings');
        Schema::dropIfExists('report_logs');
        Schema::dropIfExists('telegram_users');
    }
};
