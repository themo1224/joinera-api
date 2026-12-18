<?php

namespace App\Services\AdminAlerts;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Fail-soft Telegram Bot API sender for Staff ops alerts.
 */
class SendTelegramOpsMessage
{
    public function handle(string $text): bool
    {
        $token = trim((string) config('joinera.notifications.telegram.bot_token', ''));
        $chatId = trim((string) config('joinera.notifications.telegram.chat_id', ''));

        if ($token === '' || $chatId === '') {
            return false;
        }

        $url = sprintf('https://api.telegram.org/bot%s/sendMessage', $token);

        try {
            $response = Http::timeout(10)
                ->acceptJson()
                ->asJson()
                ->post($url, [
                    'chat_id' => $chatId,
                    'text' => $text,
                    'disable_web_page_preview' => true,
                ]);
        } catch (Throwable $e) {
            Log::warning('staff_ops_telegram_failed', [
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        if (! $response->successful()) {
            Log::warning('staff_ops_telegram_rejected', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return false;
        }

        return true;
    }
}
