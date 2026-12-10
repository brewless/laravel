<?php

declare(strict_types=1);

namespace Brewless\Laravel\Tests\Mcp;

use Laravel\Mcp\Server;

/** More tools than laravel/mcp puts on one page (15). */
final class BigServer extends Server
{
    protected function boot(): void
    {
        $this->tools = array_map(static fn (int $number): NumberedTool => new NumberedTool($number), range(1, 40));
    }
}
