<?php

declare(strict_types=1);

namespace Brewless\Laravel\Edge;

use Closure;
use PHPUnit\Framework\Assert;

/**
 * Publishing to the edge for an application's own tests, from Edge::fake():
 * nothing is queued or sent, every publish and every set of redirects is
 * kept in memory, and the assertions say what the application asked for.
 * Paths and redirects are checked and put in shape the same way as by the
 * real one, so a path the real one refuses is refused here too.
 */
final class FakeEdge implements EdgeApi
{
    /** @var list<array{paths: list<string>, reason: string|null}> */
    private array $published = [];

    /** @var list<list<array{from: string, to: string, status: int}>> */
    private array $redirects = [];

    private EdgeStatus $status;

    public function __construct()
    {
        $this->status = new EdgeStatus(true, false, false, 0, 0, null, []);
    }

    public function configured(): bool
    {
        return true;
    }

    public function publish(string|array $paths, ?string $reason = null): void
    {
        $this->keep($paths, $reason);
    }

    public function publishNow(string|array $paths, ?string $reason = null): ?string
    {
        return $this->keep($paths, $reason) ? 'fake-operation-'.count($this->published) : null;
    }

    public function redirects(array $rules): void
    {
        $this->redirects[] = Edge::rules($rules);
    }

    public function redirectsNow(array $rules): ?string
    {
        $this->redirects[] = Edge::rules($rules);

        return 'fake-operation-redirects-'.count($this->redirects);
    }

    /** The status given with withStatus(); publishing on and nothing published before that. */
    public function status(): EdgeStatus
    {
        return $this->status;
    }

    /**
     * The status status() gives from now on: an EdgeStatus, or an array in the shape Brewless answers
     * with (`publish`, `keep_pages`, `search`, `redirects`, `waiting`, `last`, `recent`).
     *
     * @param  EdgeStatus|array<array-key, mixed>  $status
     */
    public function withStatus(EdgeStatus|array $status): self
    {
        $this->status = $status instanceof EdgeStatus ? $status : EdgeStatus::fromAnswer($status);

        return $this;
    }

    /**
     * Assert that every one of these paths was published, in one call or in several. With a callback:
     * that at least one call passes it, given the paths and the reason of that call.
     *
     * @param  string|array<array-key, string|null>|(Closure(list<string>, string|null): bool)  $paths
     */
    public function assertPublished(string|array|Closure $paths): void
    {
        if ($paths instanceof Closure) {
            foreach ($this->published as $call) {
                if ($paths($call['paths'], $call['reason']) === true) {
                    Assert::assertTrue(true);

                    return;
                }
            }

            Assert::fail('Nothing was published to the edge that passes the callback.');
        }

        foreach (Edge::paths($paths) as $path) {
            Assert::assertContains($path, $this->publishedPaths(), '"'.$path.'" was not published to the edge.');
        }
    }

    /**
     * @param  string|array<array-key, string|null>  $paths
     */
    public function assertNotPublished(string|array $paths): void
    {
        foreach (Edge::paths($paths) as $path) {
            Assert::assertNotContains($path, $this->publishedPaths(), '"'.$path.'" was published to the edge.');
        }
    }

    public function assertNothingPublished(): void
    {
        Assert::assertSame([], $this->publishedPaths(), 'Paths were published to the edge: '.implode(', ', $this->publishedPaths()).'.');
    }

    /**
     * Assert that the last set of redirects sent is exactly this one (in either form Edge::redirects()
     * takes), or that it passes the callback.
     *
     * @param  array<array-key, mixed>|(Closure(list<array{from: string, to: string, status: int}>): bool)  $rules
     */
    public function assertRedirects(array|Closure $rules): void
    {
        Assert::assertNotSame([], $this->redirects, 'No redirects were sent to the edge.');

        $last = $this->redirects[array_key_last($this->redirects)];

        if ($rules instanceof Closure) {
            Assert::assertTrue($rules($last), 'The redirects sent to the edge do not pass the callback.');

            return;
        }

        Assert::assertSame(Edge::rules($rules), $last, 'Other redirects were sent to the edge.');
    }

    public function assertNoRedirects(): void
    {
        Assert::assertSame([], $this->redirects, 'Redirects were sent to the edge.');
    }

    /**
     * Every path published, each once, in the order first asked for.
     *
     * @return list<string>
     */
    public function publishedPaths(): array
    {
        return array_values(array_unique(array_merge([], ...array_column($this->published, 'paths'))));
    }

    /**
     * Every set of redirects sent, in order.
     *
     * @return list<list<array{from: string, to: string, status: int}>>
     */
    public function sentRedirects(): array
    {
        return $this->redirects;
    }

    /**
     * @param  string|array<array-key, string|null>  $paths
     */
    private function keep(string|array $paths, ?string $reason): bool
    {
        $paths = Edge::paths($paths);

        if ($paths === []) {
            return false;
        }

        $this->published[] = ['paths' => $paths, 'reason' => Edge::reason($reason)];

        return true;
    }
}
