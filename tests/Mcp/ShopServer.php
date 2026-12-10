<?php

declare(strict_types=1);

namespace Brewless\Laravel\Tests\Mcp;

use Laravel\Mcp\Server;

final class ShopServer extends Server
{
    protected string $name = 'Shop';

    protected string $version = '1.2.0';

    protected string $instructions = 'Search the shop and greet its customers.';

    protected array $tools = [SearchProducts::class];

    protected array $prompts = [Greeting::class];

    protected array $resources = [Catalogue::class];
}
