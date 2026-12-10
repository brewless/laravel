<?php

declare(strict_types=1);

namespace Brewless\Laravel\Facades;

use Brewless\Laravel\Edge\EdgeApi;
use Brewless\Laravel\Edge\FakeEdge;
use Illuminate\Support\Facades\Facade;

/**
 * Publishing to the edge (Brewless\Laravel\Edge\Edge). Only a door to it:
 * everything it does is in that class.
 *
 * @method static bool configured()
 * @method static void publish(string|array<array-key, string|null> $paths, ?string $reason = null)
 * @method static string|null publishNow(string|array<array-key, string|null> $paths, ?string $reason = null)
 * @method static void redirects(array<array-key, mixed> $rules)
 * @method static string|null redirectsNow(array<array-key, mixed> $rules)
 * @method static void putData(string $collection, string $key, array<string, mixed> $fields, ?string $connection = null)
 * @method static void forgetData(string $collection, string $key, ?string $connection = null)
 * @method static \Brewless\Laravel\Edge\EdgeStatus|null status()
 *
 * @see \Brewless\Laravel\Edge\Edge
 */
final class Edge extends Facade
{
    /**
     * Swap publishing for the in-memory fake in the application's own tests: nothing is queued or sent,
     * and the fake has assertions. Code that type-hints EdgeApi gets the fake too.
     */
    public static function fake(): FakeEdge
    {
        self::swap($fake = new FakeEdge);

        return $fake;
    }

    protected static function getFacadeAccessor(): string
    {
        return EdgeApi::class;
    }
}
