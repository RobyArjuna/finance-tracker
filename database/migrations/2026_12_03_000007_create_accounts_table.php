<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 30);
            // Balance before the first recorded transaction. Current balance = opening + income - expense.
            $table->bigInteger('opening_balance')->default(0);
            $table->timestamps();

            // Target of transactions' composite FK: a transaction can only use its own user's account.
            $table->unique(['id', 'user_id']);
        });

        DB::statement('CREATE UNIQUE INDEX accounts_user_name_unique ON accounts (user_id, lower(name))');

        Schema::table('transactions', function (Blueprint $table) {
            // Nullable only for transactions recorded before accounts existed; the service requires it for new ones.
            $table->unsignedBigInteger('account_id')->nullable();
            $table->foreign(['account_id', 'user_id'])->references(['id', 'user_id'])->on('accounts')->restrictOnDelete();
            $table->index('account_id');
        });

        // Existing users get the default accounts.
        $now = now();
        foreach (DB::table('users')->pluck('id') as $userId) {
            foreach (config('finance.default_accounts') as $name) {
                DB::table('accounts')->insert(['user_id' => $userId, 'name' => $name, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropForeign(['account_id', 'user_id']);
            $table->dropIndex(['account_id']);
            $table->dropColumn('account_id');
        });
        Schema::dropIfExists('accounts');
    }
};
