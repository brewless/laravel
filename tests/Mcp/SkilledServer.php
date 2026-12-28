<?php

declare(strict_types=1);

namespace Brewless\Laravel\Tests\Mcp;

use Laravel\Mcp\Server;

final class SkilledServer extends Server
{
    protected array $skills = [SometimesSkill::class];
}
