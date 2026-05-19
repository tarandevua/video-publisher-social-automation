<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Config;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Throwable;

/**
 * Sends Telegram notifications on success, failure, or summaries.
 * Enable by setting TELEGRAM_ENABLED=true in .env
 */
final class TelegramNotifier
{
    private static ?self $instance = null;
    private Client $http;
    private bool $enabled;
    private string $botToken;
    private string $chatId;

    private function __construct()
    {
        $this->enabled   = Config::getBool('TELEGRAM_ENABLED', false);
        $this->botToken  = Config::getString('TELEGRAM_BOT_TOKEN');
        $this->chatId    = Config::getString('TELEGRAM_CHAT_ID');
        $this->http      = new Client(['timeout' => 10]);
    }

    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    public function notifySuccess(int $contentId, string $platform, string $postId): void
    {
        if (!$this->enabled) {
            return;
        }

        $emoji   = $this->platformEmoji($platform);
        $message = "{$emoji} *Posted successfully!*\n"
            . "Content ID: `{$contentId}`\n"
            . "Platform: `{$platform}`\n"
            . "Post ID: `{$postId}`";

        $this->send($message);
    }

    public function notifyFailure(int $contentId, string $platform, string $error): void
    {
        if (!$this->enabled) {
            return;
        }

        $message = "❌ *Upload failed!*\n"
            . "Content ID: `{$contentId}`\n"
            . "Platform: `{$platform}`\n"
            . "Error: `{$error}`";

        $this->send($message);
    }

    /**
     * @param array<string, array{success: int, failed: int}> $summary
     */
    public function notifySummary(array $summary): void
    {
        if (!$this->enabled) {
            return;
        }

        $lines = ["📊 *Daily publishing summary:*\n"];

        foreach ($summary as $platform => $counts) {
            $emoji  = $this->platformEmoji($platform);
            $lines[] = "{$emoji} {$platform}: ✅ {$counts['success']} success, ❌ {$counts['failed']} failed";
        }

        $this->send(implode("\n", $lines));
    }

    private function send(string $message): void
    {
        try {
            $this->http->post("https://api.telegram.org/bot{$this->botToken}/sendMessage", [
                'json' => [
                    'chat_id'    => $this->chatId,
                    'text'       => $message,
                    'parse_mode' => 'Markdown',
                ],
            ]);
        } catch (Throwable $e) {
            // Never let Telegram failures crash the main process
            Logger::warning('Telegram notification failed', ['error' => $e->getMessage()]);
        }
    }

    private function platformEmoji(string $platform): string
    {
        return match ($platform) {
            'instagram' => '📸',
            'youtube'   => '▶️',
            'tiktok'    => '🎵',
            default     => '📤',
        };
    }
}
