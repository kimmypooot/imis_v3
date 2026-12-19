<?php

namespace App\Support\Executive\Sources;

use App\Models\Application;
use App\Support\Executive\MetricFeed;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Exec-2: a connected system's summary feed. IMIS asks the system's
 * `feed_url` for its figures with the shared key as a bearer token; the
 * system answers in the MetricFeed format (docs/executive-feed.md). IMIS
 * never connects to a system's database.
 */
class SystemFeedSource implements MetricSource
{
    public const TIMEOUT_SECONDS = 10;

    /** A summary is small; anything bigger isn't one. */
    public const MAX_BYTES = 256 * 1024;

    public function __construct(private readonly Application $application) {}

    public static function keyFor(Application $application): string
    {
        return "system:{$application->id}";
    }

    public function key(): string
    {
        return self::keyFor($this->application);
    }

    public function label(): string
    {
        return $this->application->name;
    }

    public function kind(): string
    {
        return 'system';
    }

    /** An answer fetched ahead in a pool (see `queue()`), so several systems are asked at once. */
    public Response|Throwable|null $prefetched = null;

    public function hasFeedKey(): bool
    {
        return filled($this->application->feed_key);
    }

    /** Adds this system's request to a pool, under its key. */
    public function queue(Pool $pool): mixed
    {
        return $this->request($pool->as($this->key()));
    }

    private function request(PendingRequest $request): mixed
    {
        return $request->withToken($this->application->feed_key)
            ->acceptJson()
            ->timeout(self::TIMEOUT_SECONDS)
            ->connectTimeout(5)
            ->withoutRedirecting()
            ->get($this->application->feed_url);
    }

    public function collect(): array
    {
        if (! $this->hasFeedKey()) {
            throw new RuntimeException('No feed key yet — generate one in Executive Dashboard → Settings.');
        }

        $response = $this->prefetched ?? $this->request(Http::createPendingRequest());

        if ($response instanceof Throwable) {
            throw $response;
        }

        if (! $response->successful()) {
            throw new RuntimeException("The system answered HTTP {$response->status()}.");
        }

        if (strlen($response->body()) > self::MAX_BYTES) {
            throw new RuntimeException('The feed is larger than '.(self::MAX_BYTES / 1024).' KB.');
        }

        return MetricFeed::fromFeed($response->json());
    }
}
