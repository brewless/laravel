<?php

declare(strict_types=1);

namespace Brewless\Laravel\Edge;

use Carbon\CarbonImmutable;

/**
 * One address the application asked to publish, and what became of it.
 * The outcome is null while Brewless has not got to it yet.
 */
final readonly class EdgePublication
{
    /** Emptied at the edge and asked again; with `edge.keep_pages` the new page is in the storage zone too. */
    public const string PUBLISHED = 'published';

    /** The application answered 404, 410 or a redirect: emptied at the edge and taken out of the storage zone. */
    public const string REMOVED = 'removed';

    /** Emptied at the edge, but the page could not be kept: it set a cookie, was not public, or came from the edge itself. */
    public const string NOT_KEPT = 'not_kept';

    /** bunny.net or the application gave no answer; the edge has the page it had, until it expires. */
    public const string FAILED = 'failed';

    public function __construct(
        /** A path starting with / or an https:// URL, as it was asked for. */
        public string $path,
        /** One of the constants of this class; null while it waits. */
        public ?string $outcome,
        /** The reason given with the publish, such as `post.saved`. */
        public ?string $reason,
        /** When it was asked for. */
        public ?CarbonImmutable $at,
    ) {}

    /** Whether Brewless has not got to it yet. */
    public function isWaiting(): bool
    {
        return $this->outcome === null;
    }
}
