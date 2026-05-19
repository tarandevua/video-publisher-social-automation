<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Config;
use App\Platforms\PlatformFactory;
use App\Repositories\ContentRepository;
use Throwable;

/**
 * Main orchestrator service.
 *
 * Loads today's due content, iterates over each platform,
 * delegates to the appropriate adapter, and updates the database.
 */
final class PublisherService
{
    private ContentRepository $repository;
    private TelegramNotifier $telegram;

    /** @var array<string, array{success: int, failed: int}> */
    private array $summary = [];

    public function __construct(ContentRepository $repository)
    {
        $this->repository = $repository;
        $this->telegram   = TelegramNotifier::getInstance();
    }

    /**
     * Run the full publishing cycle.
     *
     * @param  string[] $platformFilter  Only process these platforms (empty = all)
     */
    public function run(array $platformFilter = []): void
    {
        Logger::info('=== Publisher run started ===', [
            'dry_run'   => Config::isDryRun(),
            'timezone'  => Config::getTimezone(),
            'filter'    => $platformFilter ?: 'all',
        ]);

        $dueItems = $this->repository->findDueToday($platformFilter);

        if (empty($dueItems)) {
            Logger::info('No content due today. Nothing to publish.');

            return;
        }

        foreach ($dueItems as $content) {
            if (!$this->repository->validate($content)) {
                Logger::warning('Skipping invalid content record', ['id' => $content['id'] ?? 'unknown']);
                continue;
            }

            $this->processContent($content, $platformFilter);
        }

        Logger::info('=== Publisher run complete ===', ['summary' => $this->summary]);

        $this->telegram->notifySummary($this->summary);
    }

    /**
     * Process a single content item across all its target platforms.
     *
     * @param array<string, mixed> $content
     * @param string[]             $platformFilter
     */
    private function processContent(array $content, array $platformFilter): void
    {
        $id               = (int) $content['id'];
        $requestedPlatforms = $content['platforms'] ?? [];
        $posted           = $content['posted'] ?? [];

        // Apply filter
        $platforms = empty($platformFilter)
            ? $requestedPlatforms
            : array_intersect($requestedPlatforms, $platformFilter);

        Logger::info('Processing content item', [
            'id'        => $id,
            'date'      => $content['date'],
            'platforms' => $platforms,
        ]);

        foreach ($platforms as $platformName) {
            // Idempotency: skip already posted
            if ($posted[$platformName] ?? false) {
                Logger::info("Already posted to {$platformName}, skipping", ['id' => $id]);
                continue;
            }

            $this->publishToPlatform($id, $platformName, $content);
        }
    }

    /**
     * Attempt to publish to a single platform, with error isolation.
     *
     * @param array<string, mixed> $content
     */
    private function publishToPlatform(int $id, string $platformName, array $content): void
    {
        if (!isset($this->summary[$platformName])) {
            $this->summary[$platformName] = ['success' => 0, 'failed' => 0];
        }

        try {
            Logger::info("Publishing to {$platformName}", ['content_id' => $id]);

            $platform = PlatformFactory::make($platformName);
            $postId   = $platform->publish($content);

            $this->repository->markPosted($id, $platformName, $postId);
            $this->telegram->notifySuccess($id, $platformName, $postId);

            $this->summary[$platformName]['success']++;

            Logger::info("Successfully published to {$platformName}", [
                'content_id' => $id,
                'post_id'    => $postId,
            ]);
        } catch (Throwable $e) {
            $this->summary[$platformName]['failed']++;

            $errorMsg = $e->getMessage();

            Logger::error("Failed to publish to {$platformName}", [
                'content_id' => $id,
                'error'      => $errorMsg,
                'trace'      => $e->getTraceAsString(),
            ]);

            $this->repository->markFailed($id, $platformName, $errorMsg);
            $this->telegram->notifyFailure($id, $platformName, $errorMsg);

            // Continue to next platform — one failure doesn't abort the rest
        }
    }
}