<?php

declare(strict_types=1);

namespace Brewless\Laravel\Tests\Mcp;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

final class Greeting extends Prompt
{
    protected string $description = 'Greets a customer by name.';

    public function handle(Request $request): Response
    {
        return Response::text('Hello.');
    }

    /**
     * @return list<Argument>
     */
    public function arguments(): array
    {
        return [new Argument(name: 'name', description: 'Who to greet', required: true)];
    }
}
