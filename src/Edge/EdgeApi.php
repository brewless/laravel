<?php

declare(strict_types=1);

namespace Brewless\Laravel\Edge;

/**
 * Publishing to the edge: Brewless fetches a page from the application and
 * puts it at bunny.net, so a visitor gets it without waking the container,
 * and keeps the environment's redirects there. Type-hint this interface (or
 * use the Edge facade), so a test can swap in Edge::fake().
 *
 * Without BREWLESS_EDGE_KEY (a laptop, a test, an environment whose
 * brewless.yml does not say `edge: { publish: true }`) every method does
 * nothing.
 */
interface EdgeApi
{
    /** Whether the environment may publish: BREWLESS_API_URL, BREWLESS_ENVIRONMENT and BREWLESS_EDGE_KEY are there. */
    public function configured(): bool;

    /**
     * Publish these pages from a queued job, once the database transaction around the call has committed.
     * Paths start with / (published on every hostname of the environment) or are https:// URLs on one of
     * its own hostnames; a query is left off, the same path twice is sent once, and null is skipped (an
     * entry without a URL). Any number: they go in parts of 100. Brewless being away never reaches the
     * caller; the job tries again.
     *
     * @param  string|array<array-key, string|null>  $paths
     *
     * @throws EdgeException only for a path that is not a path or URL
     */
    public function publish(string|array $paths, ?string $reason = null): void;

    /**
     * Publish at most 100 pages now and give the id of Brewless's operation; null when the environment
     * has no edge key.
     *
     * @param  string|array<array-key, string|null>  $paths
     *
     * @throws EdgeException
     */
    public function publishNow(string|array $paths, ?string $reason = null): ?string;

    /**
     * Replace every redirect at the edge with these, from a queued job after the transaction committed.
     * Either `['/old' => '/new']` (a 301) or `[['from' => '/old', 'to' => '/new', 'status' => 308]]`, or
     * both mixed. A `from` ending in `*` is a prefix rule. An empty list removes every redirect.
     *
     * @param  array<array-key, mixed>  $rules
     *
     * @throws EdgeException only for a rule Brewless would never take, or more than 10,000
     */
    public function redirects(array $rules): void;

    /**
     * Replace the redirects now and give the id of Brewless's operation; null when the environment has
     * no edge key.
     *
     * @param  array<array-key, mixed>  $rules
     *
     * @throws EdgeException
     */
    public function redirectsNow(array $rules): ?string;

    /**
     * What Brewless knows of publishing for this environment: whether it is on, the last publish, the
     * addresses published lately and the number of redirects. Kept for 30 seconds, so a dashboard that
     * polls does not ask Brewless each time. Null when the environment has no edge key.
     *
     * @throws EdgeException when Brewless refuses (EdgeRefused, EdgeUnavailable on 403) or cannot be reached (EdgeUnreachable)
     */
    public function status(): ?EdgeStatus;
}
