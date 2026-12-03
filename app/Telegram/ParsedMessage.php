<?php

namespace App\Telegram;

use App\Enums\TransactionType;
use Carbon\CarbonImmutable;

/**
 * Result of parsing one Indonesian chat message.
 * intent: 'transaction' (fields may be partial) or 'query' (a question about a period).
 */
final class ParsedMessage
{
    public function __construct(
        public string $intent,
        public ?TransactionType $type = null,
        public ?int $amount = null,
        public ?int $categoryId = null,
        public ?CarbonImmutable $date = null,
        public ?string $description = null,
        public bool $amountInvalid = false,
        // query intent
        public ?string $period = null, // today | week | month | balance
        public ?int $week = null,
        public ?string $month = null, // Y-m
        public ?int $accountId = null,
    ) {}

    public function isEmptyTransaction(): bool
    {
        return $this->type === null && $this->amount === null && $this->categoryId === null && ! $this->amountInvalid;
    }
}
