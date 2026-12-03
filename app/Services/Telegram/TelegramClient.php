<?php

namespace App\Services\Telegram;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Thin wrapper over the Telegram Bot API. The token never leaves this class or appears in errors. */
class TelegramClient
{
    public function __construct(private readonly ?string $token) {}

    /** @return array<string, mixed> the API "result" */
    public function call(string $method, array $params = [], int $timeout = 15): array
    {
        if (! $this->token) {
            throw new RuntimeException('TELEGRAM_BOT_TOKEN is not configured.');
        }

        try {
            $response = Http::asJson()
                ->timeout($timeout)
                ->post("https://api.telegram.org/bot{$this->token}/{$method}", $params);
        } catch (ConnectionException $e) {
            // The exception message contains the request URL, which contains the token.
            throw new RuntimeException("Telegram {$method} failed: ".str_replace($this->token, '***', $e->getMessage()));
        }

        $body = $response->json();
        if (! $response->successful() || ! ($body['ok'] ?? false)) {
            $description = is_array($body) ? ($body['description'] ?? '') : '';
            throw new RuntimeException("Telegram {$method} failed: HTTP {$response->status()} {$description}");
        }

        return (array) $body['result'];
    }

    public function sendMessage(int $chatId, string $html, array $extra = []): array
    {
        return $this->call('sendMessage', [
            'chat_id' => $chatId,
            'text' => $html,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
            ...$extra,
        ]);
    }
}
