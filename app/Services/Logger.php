<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Config;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger as MonologLogger;
use Psr\Log\LoggerInterface;

/**
 * Structured JSON logger with daily rotation.
 * Outputs to storage/logs/publisher-YYYY-MM-DD.log
 */
final class Logger
{
    private static ?LoggerInterface $instance = null;

    public static function getInstance(): LoggerInterface
    {
        if (self::$instance !== null) {
            return self::$instance;
        }

        $logDir  = Config::getString('LOG_DIR', 'storage/logs');
        $logFile = rtrim($logDir, '/') . '/publisher.log';
        $level   = self::resolveLevel(Config::getString('LOG_LEVEL', 'info'));

        $logger = new MonologLogger('video-publisher');

        // Rotating file handler — keeps 30 days of logs
        $fileHandler = new RotatingFileHandler($logFile, 30, $level);
        $fileHandler->setFormatter(new JsonFormatter());
        $logger->pushHandler($fileHandler);

        // Also stream to STDOUT for cron visibility
        $stdoutHandler = new StreamHandler('php://stdout', $level);
        $logger->pushHandler($stdoutHandler);

        self::$instance = $logger;

        return $logger;
    }

    /**
     * Convenience proxy methods
     */
    public static function info(string $message, array $context = []): void
    {
        self::getInstance()->info($message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        self::getInstance()->error($message, $context);
    }

    public static function warning(string $message, array $context = []): void
    {
        self::getInstance()->warning($message, $context);
    }

    public static function debug(string $message, array $context = []): void
    {
        self::getInstance()->debug($message, $context);
    }

    public static function critical(string $message, array $context = []): void
    {
        self::getInstance()->critical($message, $context);
    }

    private static function resolveLevel(string $level): Level
    {
        return match (strtolower($level)) {
            'debug'    => Level::Debug,
            'warning'  => Level::Warning,
            'error'    => Level::Error,
            'critical' => Level::Critical,
            default    => Level::Info,
        };
    }
}
