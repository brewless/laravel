<?php

declare(strict_types=1);

namespace Brewless\Laravel\Tests\Mcp;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

final class NumberedTool extends Tool
{
    public function __construct(int $number)
    {
        $this->name = 'tool-'.$number;
        $this->description = 'Tool number '.$number.'.';
    }

    public function handle(Request $request): Response
    {
        return Response::text('Done.');
    }
}
