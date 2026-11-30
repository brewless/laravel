<?php

declare(strict_types=1);

namespace Brewless\Laravel\Edge;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * Publishing to the edge for this environment as Brewless reports it
 * (`GET /api/runtime/edge/status`): whether brewless.yml switched it on, with
 * keeping pages in the storage zone and search, how many redirects the edge
 * keeps, how many addresses wait for their outcome, the last publish and the
 * addresses published lately (the most recent first, at most 20).
 *
 * Read from Brewless's own records: nothing is asked of bunny.net, and
 * nothing is sent to the application.
 */
final readonly class EdgeStatus
{
    /**
     * @param  list<EdgePublication>  $recent  the most recent first
     */
    public function __construct(
        /** Whether brewless.yml says `edge: { publish: true }` for the environment. */
        public bool $publish,
        /** Whether a published page is kept in the storage zone too (`edge.keep_pages`). */
        public bool $keepPages,
        /** Whether the edge answers the search (`edge.search`). */
        public bool $search,
        /** How many redirects the edge keeps. */
        public int $redirects,
        /** How many addresses were asked for and have no outcome yet. */
        public int $waiting,
        /** The last publish; null before the first one. */
        public ?EdgeLastPublish $last,
        public array $recent,
    ) {}

    /**
     * @param  array<array-key, mixed>  $answer  the `data` Brewless answered with
     *
     * @throws EdgeException when the answer does not say whether publishing is on
     */
    public static function fromAnswer(array $answer, int $status = 200): self
    {
        if (! is_bool($answer['publish'] ?? null)) {
            throw EdgeException::unexpectedAnswer($status);
        }

        $last = is_array($answer['last'] ?? null) ? $answer['last'] : null;
        $recent = [];

        foreach (is_array($answer['recent'] ?? null) ? $answer['recent'] : [] as $publication) {
            if (is_array($publication) && is_string($publication['path'] ?? null) && $publication['path'] !== '') {
                $recent[] = new EdgePublication(
                    $publication['path'],
                    self::text($publication['outcome'] ?? null),
                    self::text($publication['reason'] ?? null),
                    self::time($publication['at'] ?? null),
                );
            }
        }

        return new self(
            $answer['publish'],
            ($answer['keep_pages'] ?? false) === true,
            ($answer['search'] ?? false) === true,
            self::number($answer['redirects'] ?? null),
            self::number($answer['waiting'] ?? null),
            $last === null ? null : new EdgeLastPublish(
                self::time($last['at'] ?? null),
                self::text($last['status'] ?? null) ?? '',
                self::number($last['published'] ?? null),
                self::number($last['removed'] ?? null),
                self::number($last['not_kept'] ?? null),
                self::number($last['failed'] ?? null),
            ),
            $recent,
        );
    }

    /**
     * The status in the shape Brewless answers with, so fromAnswer() reads it back: what the cache keeps,
     * since the cache takes plain data only.
     *
     * @return array{publish: bool, keep_pages: bool, search: bool, redirects: int, waiting: int, last: array{at: string|null, status: string, published: int, removed: int, not_kept: int, failed: int}|null, recent: list<array{path: string, outcome: string|null, reason: string|null, at: string|null}>}
     */
    public function toArray(): array
    {
        return [
            'publish' => $this->publish,
            'keep_pages' => $this->keepPages,
            'search' => $this->search,
            'redirects' => $this->redirects,
            'waiting' => $this->waiting,
            'last' => $this->last === null ? null : [
                'at' => $this->last->at?->toIso8601String(),
                'status' => $this->last->status,
                'published' => $this->last->published,
                'removed' => $this->last->removed,
                'not_kept' => $this->last->notKept,
                'failed' => $this->last->failed,
            ],
            'recent' => array_map(static fn (EdgePublication $publication): array => [
                'path' => $publication->path,
                'outcome' => $publication->outcome,
                'reason' => $publication->reason,
                'at' => $publication->at?->toIso8601String(),
            ], $this->recent),
        ];
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function number(mixed $value): int
    {
        return is_int($value) && $value > 0 ? $value : 0;
    }

    private static function time(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
