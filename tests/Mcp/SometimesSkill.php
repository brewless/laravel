<?php

declare(strict_types=1);

namespace Brewless\Laravel\Tests\Mcp;

use Laravel\Mcp\Server\Skill;

/** A skill only some callers see: the edge cannot answer resources/list with it. */
final class SometimesSkill extends Skill
{
    public function path(): string
    {
        return __DIR__;
    }

    public function shouldRegister(): bool
    {
        return auth()->check();
    }
}
