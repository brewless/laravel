<?php

declare(strict_types=1);

namespace Brewless\Laravel\Tests\Mcp;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

/** A tool only some callers see: the edge cannot answer a list with it. */
final class AdminTool extends Tool
{
    protected string $description = 'Refund an order.';

    public function handle(Request $request): Response
    {
        return Response::text('Refunded.');
    }

    public function shouldRegister(): bool
    {
        return auth()->check();
    }
}
