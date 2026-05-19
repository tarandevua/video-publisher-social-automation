<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Config\Config;
use App\Services\Logger;
use Carbon\Carbon;
use RuntimeException;

/**
 * JSON-backed content database.
 *
 * Provides atomic read/write with file locking to prevent corruption
 * if multiple cron processes overlap (shouldn't happen, but protected).
 */
final class ContentRepository
{
    private string $path;

    /** @var array<int, array<string, mixed>> */
    private array $records = [];

    private bool $loaded = false;

    public function __construct(?string $path = null)
    {
        $this->path = $path ?? Config::getString('CONTENT_DB_PATH', 'storage/posts.json');

        if (!file_exists($this->path)) {
            throw new RuntimeException("Content database not found at: {$this->path}");
        }
    }

    /**
     * Load and parse the JSON database.
     */
    public function load(): void
    {
        if ($this->loaded) {
            return;
        }

        $raw = file_get_contents($this->path);

        if ($raw === false) {
            throw new RuntimeException("Failed to read content database: {$this->path}");
        }

        $decoded = json_decode($raw, true);

        if (!is_array($decoded)) {
            throw new RuntimeException("Content database JSON is invalid or malformed.");
        }

        $this->records = $decoded;
        $this->loaded  = true;

        Logger::info('Content database loaded', [
            'path'         => $this->path,
            'total_records' => count($this->records),
        ]);
    }

    /**
     * Return all records scheduled for today that have at least one
     * unposted platform matching the provided list.
     *
     * @param  string[] $platforms  e.g. ['instagram', 'youtube', 'tiktok']
     * @return array<int, array<string, mixed>>
     */
    public function findDueToday(array $platforms = []): array
    {
        $this->load();

        $today    = Carbon::now(Config::getTimezone())->toDateString();
        $due      = [];

        foreach ($this->records as $record) {
            if (!isset($record['date']) || $record['date'] !== $today) {
                continue;
            }

            $requestedPlatforms = $record['platforms'] ?? [];
            $posted             = $record['posted'] ?? [];

            // If specific platforms are requested, filter by them
            $targetPlatforms = empty($platforms) ? $requestedPlatforms : array_intersect($requestedPlatforms, $platforms);

            foreach ($targetPlatforms as $platform) {
                // Include record if any platform is not yet posted
                if (!($posted[$platform] ?? false)) {
                    $due[] = $record;
                    break;
                }
            }
        }

        Logger::info('Found records due today', ['date' => $today, 'count' => count($due)]);

        return $due;
    }

    /**
     * Mark a specific platform as posted for a given record ID.
     * Also stores the platform-specific post ID returned by the API.
     */
    public function markPosted(int $id, string $platform, string $postId = ''): void
    {
        $this->load();

        foreach ($this->records as &$record) {
            if ((int) $record['id'] !== $id) {
                continue;
            }

            $record['posted'][$platform]    = true;
            $record['post_ids'][$platform]  = $postId;
            $record['posted_at'][$platform] = Carbon::now(Config::getTimezone())->toIso8601String();

            Logger::info('Marked as posted', [
                'id'       => $id,
                'platform' => $platform,
                'post_id'  => $postId,
            ]);

            break;
        }
        unset($record);

        $this->persist();
    }

    /**
     * Mark a specific platform as failed with an error message.
     */
    public function markFailed(int $id, string $platform, string $error): void
    {
        $this->load();

        foreach ($this->records as &$record) {
            if ((int) $record['id'] !== $id) {
                continue;
            }

            $record['errors'][$platform][] = [
                'time'    => Carbon::now(Config::getTimezone())->toIso8601String(),
                'message' => $error,
            ];

            break;
        }
        unset($record);

        $this->persist();
    }

    /**
     * Validate a content record has all required fields.
     *
     * @param  array<string, mixed> $record
     */
    public function validate(array $record): bool
    {
        $required = ['id', 'date', 'video_url', 'caption', 'platforms', 'posted'];

        foreach ($required as $field) {
            if (!isset($record[$field])) {
                Logger::warning("Record is missing required field: '{$field}'", ['record' => $record]);

                return false;
            }
        }

        if (!filter_var($record['video_url'], FILTER_VALIDATE_URL)) {
            Logger::warning("Record has invalid video_url", ['id' => $record['id'], 'url' => $record['video_url']]);

            return false;
        }

        return true;
    }

    /**
     * Write current records back to disk atomically.
     */
    private function persist(): void
    {
        $tmp  = $this->path . '.tmp.' . getmypid();
        $json = json_encode($this->records, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($json === false) {
            throw new RuntimeException("Failed to encode content database to JSON.");
        }

        // Write to temp file first
        if (file_put_contents($tmp, $json, LOCK_EX) === false) {
            throw new RuntimeException("Failed to write temp file: {$tmp}");
        }

        // Atomic rename
        if (!rename($tmp, $this->path)) {
            unlink($tmp);
            throw new RuntimeException("Failed to atomically replace content database.");
        }

        Logger::debug('Content database persisted', ['path' => $this->path]);
    }
}