<?php

declare(strict_types=1);

namespace Brewless\Laravel\Tests\Mcp;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

final class SearchProducts extends Tool
{
    protected string $description = 'Search the products by keyword.';

    public function handle(Request $request): Response
    {
        return Response::text('No products.');
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'q' => $schema->string()->description('Keywords')->required(),
        ];
    }
}
