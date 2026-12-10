<?php

declare(strict_types=1);

namespace Brewless\Laravel\Edge;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Cache\Repository;

/**
 * Publishing to the edge from the application, behind the Edge facade. It
 * puts what it is given in the shape Brewless takes (one path once, no
 * query, at most 100 per request) and hands the sending to a queued job, so a
 * save never waits on Brewless and never fails because of it.
 *
 * The status is read from Brewless at most every 30 seconds per environment:
 * a dashboard that polls asks the cache, not Brewless. The cache keeps the
 * answer as an array, never as an object.
 *
 * The rules for what is a path and what is a redirect are here, as static
 * functions, so the fake checks exactly what the real one checks.
 */
final readonly class Edge implements EdgeApi
{
    /** The redirect statuses the edge answers with. */
    public const array STATUSES = [301, 302, 307, 308];

    /** The longest reason Brewless keeps with an operation. */
    public const int MAX_REASON = 100;

    /** Seconds the status is kept before Brewless is asked again. */
    public const int STATUS_SECONDS = 30;

    public function __construct(private EdgeClient $client, private Dispatcher $bus, private Repository $cache, private ?EdgeData $data = null) {}

    public function configured(): bool
    {
        return $this->client->configured();
    }

    public function publish(string|array $paths, ?string $reason = null): void
    {
        $paths = self::paths($paths);

        if ($paths === [] || ! $this->configured()) {
            return;
        }

        foreach (array_chunk($paths, EdgeClient::MAX_PATHS) as $part) {
            $this->bus->dispatch(new PublishToEdge($part, self::reason($reason)));
        }
    }

    public function publishNow(string|array $paths, ?string $reason = null): ?string
    {
        $paths = self::paths($paths);

        if ($paths === [] || ! $this->configured()) {
            return null;
        }

        return $this->client->publish($paths, self::reason($reason));
    }

    public function redirects(array $rules): void
    {
        $rules = self::rules($rules);

        if ($this->configured()) {
            $this->bus->dispatch(new PublishRedirects($rules));
        }
    }

    public function redirectsNow(array $rules): ?string
    {
        $rules = self::rules($rules);

        return $this->configured() ? $this->client->redirects($rules) : null;
    }

    public function putData(string $collection, string $key, array $fields, ?string $connection = null): void
    {
        ($this->data ?? resolve(EdgeData::class))->put($collection, $key, $fields, $connection);
    }

    public function forgetData(string $collection, string $key, ?string $connection = null): void
    {
        ($this->data ?? resolve(EdgeData::class))->forget($collection, $key, $connection);
    }

    public function status(): ?EdgeStatus
    {
        if (! $this->configured()) {
            return null;
        }

        $key = 'brewless:edge-status:'.$this->client->environment();
        $kept = $this->cache->get($key);

        if (is_array($kept)) {
            return EdgeStatus::fromAnswer($kept);
        }

        $status = $this->client->status();
        $this->cache->put($key, $status->toArray(), self::STATUS_SECONDS);

        return $status;
    }

    /**
     * The paths as Brewless takes them, in the order given, each once: the query and fragment left off,
     * `http://` made `https://`, a path without its leading slash given one, and null and empty skipped.
     *
     * @param  string|array<array-key, string|null>  $paths
     * @return list<string>
     *
     * @throws EdgeException for anything that is neither a path nor an http(s) URL
     */
    public static function paths(string|array $paths): array
    {
        $normal = [];

        foreach (is_string($paths) ? [$paths] : $paths as $path) {
            if (! is_string($path) || ($path = trim($path)) === '') {
                continue;
            }

            $normal[] = self::path($path);
        }

        return array_values(array_unique($normal));
    }

    /**
     * The redirects as Brewless takes them: a list of `from`, `to` and `status`.
     *
     * @param  array<array-key, mixed>  $rules
     * @return list<array{from: string, to: string, status: int}>
     *
     * @throws EdgeException
     */
    public static function rules(array $rules): array
    {
        if (count($rules) > EdgeClient::MAX_REDIRECTS) {
            throw EdgeException::tooManyRedirects(count($rules));
        }

        $normal = [];
        $position = 0;

        foreach ($rules as $key => $value) {
            $position++;

            if (is_string($key) && is_string($value)) {
                $normal[] = self::rule($key, $value, 301, 'at position '.$position);
            } elseif (is_array($value)) {
                $normal[] = self::rule($value['from'] ?? null, $value['to'] ?? null, $value['status'] ?? 301, 'at position '.$position);
            } else {
                throw EdgeException::invalidRedirect('at position '.$position, "give it as '/old' => '/new' or as ['from' => '/old', 'to' => '/new', 'status' => 301]");
            }
        }

        return $normal;
    }

    /**
     * One redirect, checked: `from` a path, `to` a path or an https:// URL, `status` one of 301, 302, 307
     * and 308. `$where` names the rule in the message, such as "at position 3" or "on line 12".
     *
     * @return array{from: string, to: string, status: int}
     *
     * @throws EdgeException
     */
    public static function rule(mixed $from, mixed $to, mixed $status, string $where): array
    {
        if (! is_string($from) || ! str_starts_with($from = trim($from), '/')) {
            throw EdgeException::invalidRedirect($where, '`from` must be a path that starts with /');
        }

        if (! is_string($to) || (! str_starts_with($to = trim($to), '/') && ! str_starts_with($to, 'https://')) || str_starts_with($to, '//')) {
            throw EdgeException::invalidRedirect($where, '`to` must be a path that starts with / or an https:// URL');
        }

        if (is_string($status) && ctype_digit(trim($status))) {
            $status = (int) trim($status);
        }

        if (! in_array($status, self::STATUSES, true)) {
            throw EdgeException::invalidRedirect($where, '`status` must be one of '.implode(', ', self::STATUSES));
        }

        return ['from' => $from, 'to' => $to, 'status' => $status];
    }

    /** The reason, cut to what Brewless keeps; null when there is none. */
    public static function reason(?string $reason): ?string
    {
        $reason = $reason === null ? '' : trim($reason);

        return $reason === '' ? null : mb_substr($reason, 0, self::MAX_REASON);
    }

    /**
     * @throws EdgeException
     */
    private static function path(string $path): string
    {
        if (preg_match('#^https?://#i', $path) === 1) {
            $parts = parse_url($path);

            if ($parts === false || ! isset($parts['host']) || $parts['host'] === '' || isset($parts['user'])) {
                throw EdgeException::invalidPath($path);
            }

            return 'https://'.strtolower($parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '').($parts['path'] ?? '/');
        }

        if (str_contains($path, '://') || str_starts_with($path, '//')) {
            throw EdgeException::invalidPath($path);
        }

        $path = substr($path, 0, strcspn($path, '?#'));

        return str_starts_with($path, '/') ? $path : '/'.$path;
    }
}
