<?php

declare(strict_types=1);

namespace Brewless\Laravel\Console;

use Brewless\Laravel\Edge\EdgeClient;
use Brewless\Laravel\Edge\EdgeException;
use Brewless\Laravel\Edge\EdgeRefused;
use Brewless\Laravel\Edge\McpDiscovery;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Laravel\Mcp\Server;

/**
 * Sends Brewless what the edge answers for the application's MCP servers
 * (laravel/mcp), so the `initialize` and the lists a client asks for at the
 * start of every chat do not wake the container. Made for a release command,
 * so the answers change with the code:
 *
 *     release: [migrate --force, brewless:mcp]
 *
 * Every server answers for itself, in this process (McpDiscovery); a server
 * whose answers can differ per request is left out with the reason, and the
 * container keeps answering it. The set replaces the one before, so a server
 * that is gone is gone at the edge too.
 *
 * As brewless:redirects: the servers are rendered also in an environment
 * without the edge key, which then sends nothing and ends well. A left-out
 * server is not a failure; Brewless refusing or out of reach is.
 */
final class McpCommand extends Command
{
    protected $signature = 'brewless:mcp
        {--auth=* : What the edge asks of a caller on a path, over what the route\'s middleware says: /mcp=none, /mcp=bearer or /mcp=jwt}
        {--except=* : A path to leave out, such as /mcp/admin}';

    protected $description = 'Let the edge answer the discovery of the application\'s MCP servers';

    public function handle(McpDiscovery $discovery, EdgeClient $edge): int
    {
        try {
            $auth = self::overrides((array) $this->option('auth'));
            $except = array_values(array_map(self::path(...), array_filter((array) $this->option('except'), is_string(...))));
        } catch (InvalidArgumentException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $found = $discovery->discover($auth, $except);

        if ($found === []) {
            $this->components->info('This application has no MCP server on the web'.(class_exists(Server::class) ? '' : ' (laravel/mcp is not installed)').'.');
        }

        foreach (array_diff(array_unique([...array_keys($auth), ...$except]), array_column($found, 'path')) as $path) {
            $this->components->warn('No MCP server of this application answers on '.$path.', which --auth or --except names.');
        }

        foreach ($found as $entry) {
            if ($entry['server'] === null) {
                $this->line('  <fg=yellow>'.$entry['path'].'</> left out: '.$entry['skipped']);

                continue;
            }

            $this->components->twoColumnDetail($entry['path'], $entry['auth'].', '.self::counts($entry['counts']));

            if ($entry['stateless_skipped'] !== null) {
                $this->line('  <fg=yellow>'.$entry['path'].'</> the stateless protocol is left to the container: '.$entry['stateless_skipped']);
            }
        }

        $servers = array_values(array_filter(array_column($found, 'server'), is_array(...)));

        if (count($servers) > EdgeClient::MAX_MCP_SERVERS) {
            $this->components->warn('The edge answers for '.EdgeClient::MAX_MCP_SERVERS.' MCP servers at most; left out: '.implode(', ', array_column(array_slice($servers, EdgeClient::MAX_MCP_SERVERS), 'path')).'.');
            $servers = array_slice($servers, 0, EdgeClient::MAX_MCP_SERVERS);
        }

        // The lists go along twice, once per protocol: rather without the second than refused, which stops the release.
        if (array_filter($servers, static fn (array $server): bool => isset($server['stateless'])) !== [] && self::bytes($servers) > EdgeClient::MAX_MCP_BYTES) {
            $this->components->warn('The answers are more than '.intdiv(EdgeClient::MAX_MCP_BYTES, 1024).' KB together; those to the stateless protocol (server/discover) are left to the container.');
            $servers = array_map(static fn (array $server): array => array_diff_key($server, ['stateless' => true]), $servers);
        }

        if (! $edge->configured()) {
            $this->components->warn('No MCP servers were sent: this environment has no edge key (BREWLESS_EDGE_KEY). Set `edge: { publish: true }` for it in brewless.yml and deploy.');

            return self::SUCCESS;
        }

        try {
            $operation = $edge->mcp($servers);
        } catch (EdgeException $exception) {
            $this->components->error($exception->getMessage());

            // What Brewless did not take, per field (servers.0.auth), so the release says what to change.
            foreach ($exception instanceof EdgeRefused ? $exception->errors : [] as $field => $messages) {
                $this->line('  <fg=red>'.$field.'</> '.implode(' ', $messages));
            }

            return self::FAILURE;
        }

        $this->components->info(($servers === []
            ? 'Brewless removes every MCP server from the edge'
            : 'Brewless lets the edge answer the discovery of '.count($servers).' MCP '.(count($servers) === 1 ? 'server' : 'servers')).': operation '.$operation.'.');

        return self::SUCCESS;
    }

    /**
     * How large the servers are as EdgeClient sends them.
     *
     * @param  list<array<string, mixed>>  $servers
     */
    private static function bytes(array $servers): int
    {
        return strlen(json_encode(['servers' => $servers], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * `--auth=/mcp=bearer`, as path => auth.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<string, string>
     */
    private static function overrides(array $values): array
    {
        $overrides = [];

        foreach ($values as $value) {
            $at = is_string($value) ? strrpos($value, '=') : false;
            $auth = $at === false ? '' : substr((string) $value, $at + 1);

            if ($at === false || ! in_array($auth, McpDiscovery::AUTH, true)) {
                throw new InvalidArgumentException('Give --auth as a path and none, bearer or jwt, such as --auth=/mcp=none; "'.(is_string($value) ? $value : '').'" is not.');
            }

            $overrides[self::path(substr((string) $value, 0, $at))] = $auth;
        }

        return $overrides;
    }

    /** A path as McpDiscovery names it: a leading /, no trailing /, each `{parameter}` a `*`. */
    private static function path(string $path): string
    {
        return (string) preg_replace('/\{\w+\}/', '*', '/'.trim(trim($path), '/'));
    }

    /**
     * @param  array{tools: int, prompts: int, resources: int}  $counts
     */
    private static function counts(array $counts): string
    {
        return implode(', ', array_map(
            static fn (string $kind, int $count): string => $count.' '.($count === 1 ? substr($kind, 0, -1) : $kind),
            array_keys($counts),
            $counts,
        ));
    }
}
