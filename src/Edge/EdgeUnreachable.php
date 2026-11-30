<?php

declare(strict_types=1);

namespace Brewless\Laravel\Edge;

use Throwable;

/**
 * Brewless could not be reached, was busy (5xx) or asked to slow down (429)
 * on every try. Sending the same again later is safe: publishing a page
 * twice puts the same page at the edge, and a set of redirects replaces the
 * one before. A queued publish is tried again after this.
 */
final class EdgeUnreachable extends EdgeException
{
    public static function because(string $reason, int $tries, ?Throwable $previous = null): self
    {
        return new self('Brewless could not be reached to publish to the edge: '.$reason.', after '.$tries.' '.($tries === 1 ? 'try' : 'tries').'.', 0, $previous);
    }
}
