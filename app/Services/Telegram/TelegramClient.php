<?php

namespace App\Services\Telegram;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/** Thin wrapper over the Telegram Bot API. The token never leaves this class or appears in errors. */
class TelegramClient
{
    public function __construct(private readonly ?string $token) {}

    /** @return array<string, mixed> the API "result" */
    public function call(string $method, array $params = [], int $timeout = 15, array $files = []): array
    {
        if (! $this->token) {
            throw new RuntimeException('TELEGRAM_BOT_TOKEN is not configured.');
        }

        try {
            $http = Http::timeout($timeout);
            foreach ($files as $field => [$filename, $content]) {
                $http = $http->attach($field, $content, $filename);
            }
            $response = ($files === [] ? $http->asJson() : $http)
                ->post("https://api.telegram.org/bot{$this->token}/{$method}", $params);
        } catch (Throwable $e) {
            // HTTP client exception messages can contain the request URL, which contains the token.
            throw new RuntimeException("Telegram {$method} failed: ".str_replace($this->token, '***', $e->getMessage()));
        }

        $body = $response->json();
        if (! $response->successful() || ! ($body['ok'] ?? false)) {
            $description = is_array($body) ? ($body['description'] ?? '') : '';
            throw new RuntimeException("Telegram {$method} failed: HTTP {$response->status()} {$description}");
        }

        return (array) $body['result'];
    }

    /** @return list<array<string, mixed>> */
    public function getUpdates(int $offset, int $timeout): array
    {
        return array_values($this->call('getUpdates', [
            'offset' => $offset,
            'timeout' => $timeout,
            'allowed_updates' => ['message', 'callback_query'],
        ], timeout: $timeout + 10));
    }

    public function answerCallbackQuery(string $id, ?string $text = null): void
    {
        $this->call('answerCallbackQuery', array_filter(['callback_query_id' => $id, 'text' => $text]));
    }

    /** @param  list<list<array{text: string, callback_data: string}>>  $rows */
    public static function keyboard(array $rows): array
    {
        return ['reply_markup' => ['inline_keyboard' => $rows]];
    }

    public function editMessageText(int $chatId, int $messageId, string $html, array $extra = []): array
    {
        return $this->call('editMessageText', [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => $html,
            'parse_mode' => 'HTML',
            ...$extra,
        ]);
    }

    public function sendDocument(int $chatId, string $filename, string $content, string $caption = ''): array
    {
        return $this->call('sendDocument', array_filter(['chat_id' => $chatId, 'caption' => $caption]),
            timeout: 60, files: ['document' => [$filename, $content]]);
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
