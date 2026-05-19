<?php

declare(strict_types=1);

namespace App\Platforms;

use App\Config\Config;
use App\Services\Logger;
use App\Services\RetryService;
use GuzzleHttp\Client;

/**
 * Abstract base for all platform adapters.
 * Provides shared HTTP client, retry service, and caption helpers.
 */
abstract class AbstractPlatform implements PlatformInterface
{
    protected Client $http;
    protected RetryService $retry;

    public function __construct()
    {
        $this->http  = new Client([
            'timeout'         => 120,
            'connect_timeout' => 15,
            'http_errors'     => false, // We handle HTTP errors manually
        ]);
        $this->retry = new RetryService();
    }

    /**
     * Build a full caption from content record: caption + hashtags combined.
     *
     * @param array<string, mixed> $content
     */
    protected function buildCaption(array $content): string
    {
        $caption   = trim($content['caption'] ?? '');
        $hashtags  = $content['hashtags'] ?? [];

        if (!empty($hashtags)) {
            $caption .= "\n\n" . implode(' ', $hashtags);
        }

        return $caption;
    }

    /**
     * Build a short title (first 100 chars of caption, stripped of hashtags).
     *
     * @param array<string, mixed> $content
     */
    protected function buildTitle(array $content): string
    {
        $title = preg_replace('/#\S+/', '', $content['caption'] ?? '');
        $title = trim(preg_replace('/\s+/', ' ', $title));

        return mb_substr($title, 0, 100);
    }

    /**
     * Extract clean hashtag strings (without the # symbol) for API tag fields.
     *
     * @param  array<string, mixed> $content
     * @return string[]
     */
    protected function extractTags(array $content): array
    {
        return array_map(
            fn (string $tag) => ltrim($tag, '#'),
            $content['hashtags'] ?? []
        );
    }

    /**
     * Log an info message with platform context.
     *
     * @param array<string, mixed> $context
     */
    protected function log(string $message, array $context = []): void
    {
        Logger::info("[{$this->getName()}] {$message}", array_merge(['platform' => $this->getName()], $context));
    }

    /**
     * Log an error with platform context.
     *
     * @param array<string, mixed> $context
     */
    protected function logError(string $message, array $context = []): void
    {
        Logger::error("[{$this->getName()}] {$message}", array_merge(['platform' => $this->getName()], $context));
    }

    /**
     * Throw with a platform-prefixed message.
     */
    protected function fail(string $message): never
    {
        throw new \RuntimeException("[{$this->getName()}] {$message}");
    }
}
