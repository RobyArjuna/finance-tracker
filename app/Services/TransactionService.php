<?php

namespace App\Services;

use App\Enums\TransactionType;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Transaction use cases shared by every entry point (Telegram bot, console).
 * All input is validated here; callers never write Transaction models directly.
 */
class TransactionService
{
    /** 1 trillion rupiah: far above any personal transaction, far below bigint. */
    public const MAX_AMOUNT = 1_000_000_000_000;

    public function __construct(private readonly WeeklyPeriodService $periods) {}

    public function create(User $user, array $input): Transaction
    {
        $data = $this->validate($user, $input, partial: false);

        return $user->transactions()->create($data)->load('category', 'weeklyPeriod');
    }

    public function update(User $user, Transaction $transaction, array $input): Transaction
    {
        $this->authorize($user, $transaction);

        // Validate the merged result so type and category stay consistent when only one of them changes.
        $current = [
            'type' => $transaction->type->value,
            'category_id' => $transaction->category_id,
            'account_id' => $transaction->account_id,
            'amount' => $transaction->amount,
            'transaction_date' => $transaction->transaction_date->toDateString(),
            'description' => $transaction->description,
        ];
        $data = $this->validate($user, [...$current, ...$input], partial: true);

        $transaction->update($data);

        return $transaction->load('category', 'weeklyPeriod');
    }

    public function delete(User $user, Transaction $transaction): void
    {
        $this->authorize($user, $transaction);
        $transaction->delete();
    }

    public function find(User $user, int $id): Transaction
    {
        return $user->transactions()->with('category', 'weeklyPeriod', 'account')->findOrFail($id);
    }

    /**
     * Filters (all optional): type, category_id, date_from, date_to (Y-m-d, inclusive),
     * week (period number), month (Y-m), search (text in description or category name).
     */
    public function query(User $user, array $filters = []): Builder
    {
        $f = Validator::make($filters, [
            'type' => ['nullable', Rule::enum(TransactionType::class)],
            'category_id' => ['nullable', 'integer'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'week' => ['nullable', 'integer'],
            'month' => ['nullable', 'date_format:Y-m'],
            'search' => ['nullable', 'string', 'max:100'],
        ])->validate();

        $query = Transaction::query()->whereBelongsTo($user);

        if (isset($f['type'])) {
            $query->where('type', $f['type']);
        }
        if (isset($f['category_id'])) {
            $query->where('category_id', $f['category_id']);
        }
        if (isset($f['date_from'])) {
            $query->where('transaction_date', '>=', $f['date_from']);
        }
        if (isset($f['date_to'])) {
            $query->where('transaction_date', '<=', $f['date_to']);
        }
        if (isset($f['week'])) {
            $start = $this->periods->startOf((int) $f['week']);
            $query->whereBetween('transaction_date', [$start->toDateString(), $start->addDays(6)->toDateString()]);
        }
        if (isset($f['month'])) {
            $start = CarbonImmutable::createFromFormat('!Y-m', $f['month']);
            $query->whereBetween('transaction_date', [$start->toDateString(), $start->endOfMonth()->toDateString()]);
        }
        if (isset($f['search'])) {
            $term = '%'.addcslashes($f['search'], '%_\\').'%';
            $query->where(fn (Builder $q) => $q
                ->where('description', 'ilike', $term)
                ->orWhereHas('category', fn (Builder $c) => $c->where('name', 'ilike', $term)));
        }

        return $query->orderByDesc('transaction_date')->orderByDesc('id');
    }

    public function paginate(User $user, array $filters = [], int $perPage = 10, int $page = 1): LengthAwarePaginator
    {
        return $this->query($user, $filters)
            ->with('category', 'weeklyPeriod', 'account')
            ->paginate(perPage: min(max($perPage, 1), 50), page: max($page, 1));
    }

    private function validate(User $user, array $input, bool $partial): array
    {
        $type = $input['type'] ?? null;
        $type = $type instanceof TransactionType ? $type->value : $type;

        $data = Validator::make($input, [
            'type' => ['required', Rule::enum(TransactionType::class)],
            'category_id' => [
                'required', 'integer',
                Rule::exists('categories', 'id')
                    ->where('type', is_string($type) ? $type : null)
                    ->where('is_active', true),
            ],
            'account_id' => ['required', 'integer', Rule::exists('accounts', 'id')->where('user_id', $user->id)],
            'amount' => ['required', 'integer', 'min:1', 'max:'.self::MAX_AMOUNT],
            'transaction_date' => ['required', 'date_format:Y-m-d'],
            'description' => ['nullable', 'string', 'max:255'],
            'source' => [$partial ? 'prohibited' : 'sometimes', 'string', 'max:20'],
        ], [
            'category_id.exists' => 'Kategori tidak cocok dengan jenis transaksi atau tidak aktif.',
            'account_id.required' => 'Rekening harus dipilih.',
            'account_id.exists' => 'Rekening tidak ditemukan.',
        ])->validate();

        $data['amount'] = (int) $data['amount'];

        return $data;
    }

    private function authorize(User $user, Transaction $transaction): void
    {
        if ((int) $transaction->user_id !== (int) $user->id) {
            throw new AuthorizationException('Transaksi ini bukan milik Anda.');
        }
    }
}
