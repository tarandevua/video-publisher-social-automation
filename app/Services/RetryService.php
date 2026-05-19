<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Config;
use Closure;
use Exception;
use Throwable;

/**
 * Retry service with exponential backoff.
 *
 * Wraps any callable and retries on failure up to N times,
 * doubling the delay between each attempt.
 */
final class RetryService
{
    private int $maxAttempts;
    private int $baseDelay;
    private float $multiplier;

    public function __construct(
        ?int   $maxAttempts = null,
        ?int   $baseDelay   = null,
        ?float $multiplier  = null,
    ) {
        $this->maxAttempts = $maxAttempts ?? Config::getInt('RETRY_MAX_ATTEMPTS', 3);
        $this->baseDelay   = $baseDelay   ?? Config::getInt('RETRY_BASE_DELAY_SECONDS', 5);
        $this->multiplier  = $multiplier  ?? (float) Config::get('RETRY_BACKOFF_MULTIPLIER', 2.0);
    }

    /**
     * Execute a callable with retry logic.
     *
     * @template T
     * @param  Closure(): T             $operation
     * @param  string                   $operationName  Label for logging
     * @param  class-string<Throwable>[] $retryOn       Exception types that trigger a retry
     * @return T
     * @throws Throwable
     */
    public function execute(
        Closure $operation,
        string $operationName = 'operation',
        array $retryOn = [Exception::class],
    ): mixed {
        $attempt = 0;
        $delay   = $this->baseDelay;

        while (true) {
            $attempt++;

            try {
                Logger::debug("Attempting {$operationName}", ['attempt' => $attempt]);

                return $operation();
            } catch (Throwable $e) {
                $shouldRetry = false;

                foreach ($retryOn as $exceptionClass) {
                    if ($e instanceof $exceptionClass) {
                        $shouldRetry = true;
                        break;
                    }
                }

                if (!$shouldRetry || $attempt >= $this->maxAttempts) {
                    Logger::error("All retry attempts exhausted for {$operationName}", [
                        'attempts'  => $attempt,
                        'exception' => $e->getMessage(),
                    ]);

                    throw $e;
                }

                Logger::warning("Retrying {$operationName} after failure", [
                    'attempt'   => $attempt,
                    'max'       => $this->maxAttempts,
                    'delay_sec' => $delay,
                    'error'     => $e->getMessage(),
                ]);

                sleep($delay);
                $delay = (int) round($delay * $this->multiplier);
            }
        }
    }
}
