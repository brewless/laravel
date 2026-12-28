<?php

declare(strict_types=1);

namespace Brewless\Laravel\Tests\Mcp;

use Laravel\Mcp\Server;

/** A server whose answer to server/discover names the client that asks. */
final class PickyServer extends Server
{
    protected array $tools = [SearchProducts::class];

    protected function boot(): void
    {
        $this->addMethod('server/discover', PickyDiscover::class);
    }
}
