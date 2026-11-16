<?php

declare(strict_types=1);

namespace Nabafzar\LogCenter\CircuitBreaker;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Nabafzar\LogCenter\Logging\FailureLog;
use Throwable;

/**
 * Stops sending to a driver that keeps failing.
 *
 * Without it, every log written while the destination is down waits for the
 * driver timeout: in a synchronous setup that is seconds added to each failing
 * request, and with the queue it is a worker held for the same time, attempt
 * after attempt. After `threshold` retryable failures (timeouts, HTTP 429 and
 * 5xx) within `cooldown` seconds, sends to that driver are skipped for
 * `cooldown` seconds; the fallback driver, if any, still runs.
 *
 * The state lives in the cache. A cache outage must never block delivery, so
 * every store error means "closed" (keep sending).
 */
final class CircuitBreaker
{
    public function isEnabled(): bool
    {
        return filter_var(config('logcenter.circuit_breaker.enabled', true), FILTER_VALIDATE_BOOL);
    }

    public function isOpen(string $driver): bool
    {
        if (! $this->isEnabled()) {
            return false;
        }

        try {
            return $this->store()->has($this->openKey($driver));
        } catch (Throwable) {
            return false;
        }
    }

    public function recordFailure(string $driver): void
    {
        if (! $this->isEnabled()) {
            return;
        }

        $cooldown = $this->positiveInt('logcenter.circuit_breaker.cooldown', 60);
        $threshold = $this->positiveInt('logcenter.circuit_breaker.threshold', 5);

        try {
            $store = $this->store();
            $store->add($this->failuresKey($driver), 0, $cooldown);

            if ((int) $store->increment($this->failuresKey($driver)) < $threshold) {
                return;
            }

            // add() is atomic: with many workers failing at once, only one
            // opens the circuit and reports it.
            $opened = $store->add($this->openKey($driver), true, $cooldown);
            $store->forget($this->failuresKey($driver));
        } catch (Throwable) {
            return;
        }

        if ($opened) {
            FailureLog::write('Log Center paused a driver after repeated failures', [
                'driver' => $driver,
                'failures' => $threshold,
                'seconds' => $cooldown,
            ]);
        }
    }

    /**
     * Close the circuit and forget counted failures, for example before a
     * manual `logcenter:test-log`.
     */
    public function reset(string $driver): void
    {
        try {
            $store = $this->store();
            $store->forget($this->openKey($driver));
            $store->forget($this->failuresKey($driver));
        } catch (Throwable) {
            // Nothing to reset when the store is unavailable.
        }
    }

    private function store(): Repository
    {
        $store = config('logcenter.circuit_breaker.store');

        return Cache::store(is_string($store) && trim($store) !== '' ? trim($store) : null);
    }

    private function positiveInt(string $key, int $default): int
    {
        $value = config($key);

        return is_numeric($value) && (int) $value > 0 ? (int) $value : $default;
    }

    private function openKey(string $driver): string
    {
        return 'logcenter:circuit:open:'.$driver;
    }

    private function failuresKey(string $driver): string
    {
        return 'logcenter:circuit:failures:'.$driver;
    }
}
