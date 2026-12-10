<?php

declare(strict_types=1);

namespace Brewless\Laravel\Edge;

use Closure;
use Laravel\Mcp\Server\Contracts\Transport;
use RuntimeException;

/**
 * The transport brewless:mcp gives an MCP server of laravel/mcp, in the
 * place of its HttpTransport: a JSON-RPC message goes to the server's own
 * handler, as a request body would, and what the server sends back is kept
 * instead of answered. No request, no middleware, no session.
 *
 * Written for every laravel/mcp from 0.5 on: up to 0.9 a transport also
 * carries a session id, from 1.0 on it does not. Only loaded when laravel/mcp
 * is installed.
 */
final class McpTransport implements Transport
{
    private ?Closure $handler = null;

    /** @var list<string> */
    private array $sent = [];

    public function onReceive(Closure $handler): void
    {
        $this->handler = $handler;
    }

    public function run(): mixed
    {
        return null;
    }

    public function send(string $message, ?string $sessionId = null): void
    {
        $this->sent[] = $message;
    }

    public function sessionId(): ?string
    {
        return null;
    }

    public function stream(Closure $stream): void
    {
        $stream();
    }

    /**
     * Hand the server one JSON-RPC message and give what it sent back: nothing for a notification.
     *
     * @return list<string>
     */
    public function ask(string $message): array
    {
        if ($this->handler === null) {
            throw new RuntimeException('The MCP server was not started.');
        }

        $this->sent = [];
        ($this->handler)($message);

        return $this->sent;
    }
}
