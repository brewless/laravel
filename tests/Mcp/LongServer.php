<?php

declare(strict_types=1);

namespace Brewless\Laravel\Tests\Mcp;

use Laravel\Mcp\Server;

/** A server whose instructions fit the edge once, and not twice. */
final class LongServer extends Server
{
    protected array $tools = [SearchProducts::class];

    protected function boot(): void
    {
        $this->instructions = str_repeat('x', 300 * 1024);
    }
}
