<?php

declare(strict_types=1);

namespace Brewless\Laravel\Tests\Mcp;

use Laravel\Mcp\Server;

final class AdminServer extends Server
{
    protected array $tools = [SearchProducts::class, AdminTool::class];
}
