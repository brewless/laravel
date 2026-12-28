<?php

declare(strict_types=1);

namespace Brewless\Laravel\Tests\Mcp;

use Laravel\Mcp\Server\Contracts\Method;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;

final class PickyDiscover implements Method
{
    public function handle(JsonRpcRequest $request, ServerContext $context): JsonRpcResponse
    {
        return JsonRpcResponse::result($request->id, [
            'supportedVersions' => $context->supportedProtocolVersions,
            'capabilities' => $context->serverCapabilities,
            'instructions' => 'Hello '.($request->meta()['io.modelcontextprotocol/clientInfo']['name'] ?? 'stranger'),
        ]);
    }
}
