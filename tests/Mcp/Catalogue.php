<?php

declare(strict_types=1);

namespace Brewless\Laravel\Tests\Mcp;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Resource;

final class Catalogue extends Resource
{
    protected string $uri = 'shop://catalogue';

    protected string $mimeType = 'text/markdown';

    protected string $description = 'Every product of the shop.';

    public function handle(Request $request): Response
    {
        return Response::text('# Catalogue');
    }
}
