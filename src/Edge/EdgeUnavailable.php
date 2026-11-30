<?php

declare(strict_types=1);

namespace Brewless\Laravel\Edge;

/**
 * Publishing to the edge is not possible from this environment, for one of
 * two reasons. The container has no edge key (`switchedOff` false): one of
 * BREWLESS_API_URL, BREWLESS_ENVIRONMENT and BREWLESS_EDGE_KEY is missing,
 * as on a laptop, in a test and in an environment whose brewless.yml does not
 * say `edge: { publish: true }`; nothing was sent. Or Brewless answered 403
 * (`switchedOff` true): the key is there, but publishing is switched off for
 * the environment.
 */
final class EdgeUnavailable extends EdgeException
{
    public function __construct(string $message, public readonly bool $switchedOff)
    {
        parent::__construct($message, $switchedOff ? 403 : 0);
    }

    public static function notConfigured(): self
    {
        return new self('Publishing to the edge is not set up for this environment: BREWLESS_API_URL, BREWLESS_ENVIRONMENT and BREWLESS_EDGE_KEY are all needed. Set `edge: { publish: true }` for the environment in brewless.yml and deploy.', false);
    }

    public static function switchedOff(?string $message): self
    {
        return new self('Publishing to the edge is switched off for this environment'.($message !== null && $message !== '' ? ': '.$message : '.'), true);
    }
}
