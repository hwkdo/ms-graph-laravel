<?php

declare(strict_types=1);

namespace Hwkdo\MsGraphLaravel\Support;

use Microsoft\Kiota\Abstractions\ApiException;
use Throwable;

final class OnenoteGraphPacer
{
    /**
     * @param  (callable(int): void)|null  $sleeper
     */
    public function __construct(
        private int $batchSize = 20,
        private int $batchPauseMicroseconds = 10_000_000,
        private int $pagePauseMicroseconds = 1_000_000,
        private mixed $sleeper = null,
    ) {}

    public function batchSize(): int
    {
        return max(1, min(20, $this->batchSize));
    }

    public function pauseBetweenBatches(): void
    {
        $this->sleep($this->batchPauseMicroseconds);
    }

    public function pauseBetweenPages(): void
    {
        $this->sleep($this->pagePauseMicroseconds);
    }

    public function pauseForRetry(Throwable $exception, int $attempt): void
    {
        $seconds = $this->retrySecondsFromException($exception) ?? min(2 ** max(1, $attempt), 60);

        $this->sleep($seconds * 1_000_000);
    }

    /**
     * @param  array<string, mixed>  $headers
     */
    public function pauseForRetryHeaders(array $headers, int $attempt): void
    {
        $seconds = $this->headerRetrySeconds($headers) ?? min(2 ** max(1, $attempt), 60);

        $this->sleep($seconds * 1_000_000);
    }

    public function isRateLimit(Throwable $exception): bool
    {
        if ($exception instanceof ApiException && $exception->getResponseStatusCode() === 429) {
            return true;
        }

        if ($this->isRateLimitMessage($exception->getMessage())) {
            return true;
        }

        $previous = $exception->getPrevious();

        return $previous instanceof Throwable && $this->isRateLimit($previous);
    }

    public function isRateLimitMessage(string $message): bool
    {
        return str_contains($message, '429')
            || str_contains($message, 'Too Many Requests')
            || str_contains($message, 'ApplicationThrottled');
    }

    private function retrySecondsFromException(Throwable $exception): ?int
    {
        if ($exception instanceof ApiException) {
            $seconds = $this->headerRetrySeconds($exception->getResponseHeaders());
            if ($seconds !== null) {
                return $seconds;
            }
        }

        $previous = $exception->getPrevious();
        if ($previous instanceof Throwable && $previous !== $exception) {
            return $this->retrySecondsFromException($previous);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $headers
     */
    private function headerRetrySeconds(array $headers): ?int
    {
        foreach ($headers as $name => $value) {
            if (strtolower((string) $name) !== 'retry-after') {
                continue;
            }

            $raw = is_array($value) ? ($value[0] ?? '') : $value;
            if (is_numeric($raw)) {
                return min(120, max(1, (int) $raw));
            }
        }

        return null;
    }

    private function sleep(int $microseconds): void
    {
        if ($microseconds <= 0) {
            return;
        }

        if (is_callable($this->sleeper)) {
            ($this->sleeper)($microseconds);

            return;
        }

        usleep($microseconds);
    }
}
