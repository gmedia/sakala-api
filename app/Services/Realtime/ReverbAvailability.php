<?php

declare(strict_types=1);

namespace App\Services\Realtime;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** Whether the Reverb server that broadcasts go to answers. */
final class ReverbAvailability
{
    /**
     * How long one failure speaks for every other broadcast, so that an
     * unreachable host costs the queue worker one failed send and one probe per
     * interval instead of a failed send per broadcast. The price: a broadcast
     * announced just after Reverb is back can wait for its next try.
     */
    public const REMEMBER_DOWN_SECONDS = 10;

    private const CACHE_KEY = 'realtime:reverb-down';

    private const CONNECT_TIMEOUT_SECONDS = 2;

    private const TIMEOUT_SECONDS = 3;

    /** False when broadcasts go nowhere, to the log, or to another service. */
    public function isUsed(): bool
    {
        return $this->connection()['driver'] === 'reverb';
    }

    public function isKnownDown(): bool
    {
        return Cache::has(self::CACHE_KEY);
    }

    public function rememberDown(): void
    {
        Cache::put(self::CACHE_KEY, true, self::REMEMBER_DOWN_SECONDS);
    }

    /** Asks Reverb's own health route, which needs no credentials. */
    public function answers(): bool
    {
        $options = $this->connection()['options'];
        $url = sprintf('%s://%s:%s/up', $options['scheme'] ?? 'https', $options['host'] ?? '', $options['port'] ?? 443);

        try {
            return Http::connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout(self::TIMEOUT_SECONDS)
                ->get($url)
                ->successful();
        } catch (ConnectionException) {
            return false;
        }
    }

    /** @return array{driver: string|null, options: array{scheme?: string, host?: string|null, port?: int|string}} */
    private function connection(): array
    {
        /** @var array{driver?: string, options?: array{scheme?: string, host?: string|null, port?: int|string}} $connection */
        $connection = (array) config('broadcasting.connections.'.config('broadcasting.default'));

        return ['driver' => $connection['driver'] ?? null, 'options' => $connection['options'] ?? []];
    }
}
