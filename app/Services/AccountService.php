<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/** Accounts (BCA, Mandiri, Krom, Shopee, ...) and their balances. All amounts are whole rupiah. */
class AccountService
{
    public const MAX_NAME = 30;

    public function seedDefaults(User $user): void
    {
        foreach (config('finance.default_accounts') as $name) {
            $user->accounts()->firstOrCreate(['name' => $name]);
        }
    }

    /** @return array<int, string> id => name, in creation order */
    public function names(User $user): array
    {
        return $user->accounts()->orderBy('id')->pluck('name', 'id')->all();
    }

    /** @param  int|string  $opening  balance the account has right now, before any recorded transaction */
    public function create(User $user, string $name, int|string $opening = 0): Account
    {
        $name = $this->cleanName($name);
        $this->assertAmount($opening, 'saldo');

        if ($user->accounts()->whereRaw('lower(name) = ?', [mb_strtolower($name)])->exists()) {
            throw ValidationException::withMessages(['name' => "Rekening {$name} sudah ada."]);
        }

        return $user->accounts()->create(['name' => $name, 'opening_balance' => (int) $opening]);
    }

    /** Make the account's balance equal $target now by adjusting its opening balance. */
    public function setBalance(User $user, Account $account, int|string $target): Account
    {
        $this->authorize($user, $account);
        $this->assertAmount($target, 'saldo');

        $account->update(['opening_balance' => (int) $target - $this->net($account->id, $user->id)]);

        return $account;
    }

    /** Only accounts without transactions can be removed. */
    public function delete(User $user, Account $account): void
    {
        $this->authorize($user, $account);

        if ($account->transactions()->exists()) {
            throw ValidationException::withMessages(['account' => "Rekening {$account->name} masih punya transaksi, tidak bisa dihapus."]);
        }
        $account->delete();
    }

    public function findByName(User $user, string $name): ?Account
    {
        return $user->accounts()->whereRaw('lower(name) = ?', [mb_strtolower(trim($name))])->first();
    }

    /**
     * @return array{accounts: list<array{account: Account, balance: int}>, unassigned: ?int, total: int}
     *         unassigned = net of transactions recorded without an account (null when there are none)
     */
    public function balances(User $user): array
    {
        $net = Transaction::query()->toBase()
            ->where('user_id', $user->id)
            ->selectRaw("account_id, COALESCE(SUM(CASE WHEN type = 'income' THEN amount ELSE -amount END), 0) AS net")
            ->groupBy('account_id')
            ->pluck('net', 'account_id');

        $rows = $user->accounts()->orderBy('id')->get()->map(fn (Account $a) => [
            'account' => $a,
            'balance' => $a->opening_balance + (int) ($net[$a->id] ?? 0),
        ])->all();

        $unassigned = $net->has('') ? (int) $net->get('') : null; // a null account_id group is keyed ''

        return [
            'accounts' => $rows,
            'unassigned' => $unassigned,
            'total' => array_sum(array_column($rows, 'balance')) + ($unassigned ?? 0),
        ];
    }

    private function net(int $accountId, int $userId): int
    {
        return (int) Transaction::query()->toBase()
            ->where(['user_id' => $userId, 'account_id' => $accountId])
            ->selectRaw("COALESCE(SUM(CASE WHEN type = 'income' THEN amount ELSE -amount END), 0) AS net")
            ->value('net');
    }

    private function cleanName(string $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name));

        if ($name === '' || mb_strlen($name) > self::MAX_NAME || ! preg_match('/^[\p{L}\p{N} ._&-]+$/u', $name)) {
            throw ValidationException::withMessages(['name' => 'Nama rekening 1–'.self::MAX_NAME.' karakter: huruf, angka, spasi, titik, strip, atau &.']);
        }

        // Typed all lowercase ("jago") → "Jago"; names typed with capitals (BCA, SeaBank) are kept.
        return $name === mb_strtolower($name) ? mb_convert_case($name, MB_CASE_TITLE) : $name;
    }

    private function assertAmount(int|string $amount, string $field): void
    {
        $whole = is_int($amount) || (is_string($amount) && preg_match('/^-?\d{1,15}$/', $amount));
        if (! $whole || abs((int) $amount) > TransactionService::MAX_AMOUNT) {
            throw ValidationException::withMessages([$field => 'Saldo harus bilangan bulat rupiah.']);
        }
    }

    private function authorize(User $user, Account $account): void
    {
        if ((int) $account->user_id !== (int) $user->id) {
            throw new \Illuminate\Auth\Access\AuthorizationException('Rekening ini bukan milik Anda.');
        }
    }
}
