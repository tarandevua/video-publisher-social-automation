#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * ============================================================
 * Video Publisher — Main Cron Entry Point
 * ============================================================
 *
 * Usage:
 *   php cron.php                              # publish all due today
 *   php cron.php --platform=instagram        # only Instagram
 *   php cron.php --platform=youtube,tiktok   # YouTube + TikTok
 *   php cron.php --dry-run                   # simulate, no API calls
 *   php cron.php --validate                  # just check credentials
 *
 * Cron example (runs at 10:00 AM daily):
 *   0 10 * * * php /var/www/app/cron.php >> /var/log/publisher.log 2>&1
 * ============================================================
 */

// Resolve project root regardless of working directory
$rootPath = dirname(__FILE__);
chdir($rootPath);

// Autoload
$autoload = $rootPath . '/vendor/autoload.php';
if (!file_exists($autoload)) {
    fwrite(STDERR, "Autoloader not found. Run: composer install\n");
    exit(1);
}
require $autoload;

use App\Config\Config;
use App\Platforms\PlatformFactory;
use App\Repositories\ContentRepository;
use App\Services\Logger;
use App\Services\PublisherService;

// ──────────────────────────────────────────────
// Parse CLI Arguments
// ──────────────────────────────────────────────

$options = getopt('', [
    'dry-run',
    'platform',
    'validate',
    'help',
]);

if (isset($options['help'])) {
    echo <<<HELP
    Video Publisher — CLI Options
    ─────────────────────────────
    --platform=NAME[,NAME]   Only run for specific platform(s)
    --dry-run                Simulate without making API calls
    --validate               Validate credentials then exit
    --help                   Show this help

    HELP;
    exit(0);
}

// Allow --dry-run flag to override .env setting
if (isset($options['dry-run'])) {
    $_ENV['DRY_RUN'] = 'true';
}

// ──────────────────────────────────────────────
// Boot
// ──────────────────────────────────────────────

try {
    Config::load($rootPath);
    date_default_timezone_set(Config::getTimezone());
} catch (Throwable $e) {
    fwrite(STDERR, "Config error: " . $e->getMessage() . "\n");
    exit(1);
}

Logger::info('Video Publisher starting', [
    'php_version' => PHP_VERSION,
    'timezone' => Config::getTimezone(),
    'dry_run' => Config::isDryRun(),
    'args' => $argv,
]);

// ──────────────────────────────────────────────
// Platform filter
// ──────────────────────────────────────────────

$platformFilter = [];

if (!empty($options['platform'])) {
    $platformFilter = array_map(
        'trim',
        explode(',', strtolower($options['platform']))
    );

    $supported = PlatformFactory::supportedPlatforms();

    foreach ($platformFilter as $p) {
        if (!in_array($p, $supported, true)) {
            Logger::error("Unsupported platform: '{$p}'", ['supported' => $supported]);
            fwrite(STDERR, "Unsupported platform: '{$p}'. Choose from: " . implode(', ', $supported) . "\n");
            exit(1);
        }
    }

    Logger::info('Platform filter active', ['platforms' => $platformFilter]);
}

// ──────────────────────────────────────────────
// Credential validation mode
// ──────────────────────────────────────────────

if (isset($options['validate'])) {
    Logger::info('Running credential validation...');

    $platforms = empty($platformFilter) ? PlatformFactory::supportedPlatforms() : $platformFilter;
    $allValid = true;

    foreach ($platforms as $name) {
        $platform = PlatformFactory::make($name);
        $valid = $platform->validateCredentials();

        echo sprintf("[%s] %s: %s\n", $valid ? 'OK' : 'FAIL', $name, $valid ? 'credentials valid' : 'INVALID');

        if (!$valid) {
            $allValid = false;
        }
    }

    exit($allValid ? 0 : 1);
}

// ──────────────────────────────────────────────
// Lock file — prevent overlapping runs
// ──────────────────────────────────────────────

$lockFile = $rootPath . '/storage/publisher.lock';
$lockFh = fopen($lockFile, 'c');

if (!$lockFh || !flock($lockFh, LOCK_EX | LOCK_NB)) {
    Logger::warning('Another publisher instance is running. Exiting.');
    exit(0);
}

// ──────────────────────────────────────────────
// Main Execution
// ──────────────────────────────────────────────

$exitCode = 0;

try {
    $repository = new ContentRepository();
    $publisher = new PublisherService($repository);
    $publisher->run($platformFilter);
} catch (Throwable $e) {
    Logger::critical('Fatal error in publisher run', [
        'error' => $e->getMessage(),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'trace' => $e->getTraceAsString(),
    ]);

    fwrite(STDERR, "FATAL: " . $e->getMessage() . "\n");
    $exitCode = 1;
} finally {
    // Release lock
    flock($lockFh, LOCK_UN);
    fclose($lockFh);
    @unlink($lockFile);
}

exit($exitCode);