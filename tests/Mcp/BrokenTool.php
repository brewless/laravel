<?php

declare(strict_types=1);

namespace Brewless\Laravel\Tests\Mcp;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use RuntimeException;

final class BrokenTool extends Tool
{
    public function description(): string
    {
        throw new RuntimeException('The catalogue is not there.');
    }

    public function handle(Request $request): Response
    {
        return Response::text('Never.');
    }
}
