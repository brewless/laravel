<?php

declare(strict_types=1);

namespace Brewless\Laravel\Edge;

use Carbon\CarbonImmutable;

/**
 * The last publish Brewless ran for the environment (one operation, which
 * may hold several requests' addresses) and what it came to: how many
 * addresses were published, removed (the application answered 404, 410 or a
 * redirect), emptied but not kept, and failed.
 */
final readonly class EdgeLastPublish
{
    public const string QUEUED = 'queued';

    public const string RUNNING = 'running';

    public const string SUCCEEDED = 'succeeded';

    public const string FAILED = 'failed';

    public const string CANCELLED = 'cancelled';

    public function __construct(
        /** When it finished, or when it was asked for while it has not. */
        public ?CarbonImmutable $at,
        /** One of the constants of this class. */
        public string $status,
        public int $published,
        public int $removed,
        public int $notKept,
        public int $failed,
    ) {}

    /** Whether Brewless is still working on it. */
    public function isRunning(): bool
    {
        return in_array($this->status, [self::QUEUED, self::RUNNING], true);
    }
}
