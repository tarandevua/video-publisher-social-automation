<?php

declare(strict_types=1);

namespace App\Config;

use Dotenv\Dotenv;
use RuntimeException;

/**
 * Central configuration manager.
 * Loads .env, validates required keys, and provides typed accessors.
 */
final class Config
{
    private static bool $loaded = false;

    /** @var array<string, mixed> */
    private static array $cache = [];

    public static function load(string $rootPath): void
    {
        if (self::$loaded) {
            return;
        }

        $dotenv = Dotenv::createImmutable($rootPath);
        $dotenv->load();
        $dotenv->required([
            'INSTAGRAM_ACCOUNT_ID',
            'INSTAGRAM_ACCESS_TOKEN',
            'YOUTUBE_CLIENT_ID',
            'YOUTUBE_CLIENT_SECRET',
            'TIKTOK_CLIENT_KEY',
            'TIKTOK_CLIENT_SECRET',
        ]);

        self::$loaded = true;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        if (array_key_exists($key, self::$cache)) {
            return self::$cache[$key];
        }

        $value = $_ENV[$key] ?? $default;
        self::$cache[$key] = $value;

        return $value;
    }

    public static function getString(string $key, string $default = ''): string
    {
        return (string) self::get($key, $default);
    }

    public static function getInt(string $key, int $default = 0): int
    {
        return (int) self::get($key, $default);
    }

    public static function getBool(string $key, bool $default = false): bool
    {
        $value = strtolower((string) self::get($key, $default ? 'true' : 'false'));

        return in_array($value, ['true', '1', 'yes', 'on'], true);
    }

    public static function require(string $key): string
    {
        $value = self::get($key);

        if ($value === null || $value === '') {
            throw new RuntimeException("Required config key '{$key}' is missing or empty.");
        }

        return (string) $value;
    }

    public static function isDryRun(): bool
    {
        return self::getBool('DRY_RUN', false);
    }

    public static function getTimezone(): string
    {
        return self::getString('APP_TIMEZONE', 'UTC');
    }
}
