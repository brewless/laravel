<?php

declare(strict_types=1);

namespace Brewless\Laravel\Edge;

use Brewless\Laravel\Capacity\CapacityClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Sleep;
use JsonException;
use SensitiveParameter;

/**
 * Sends pages and redirects to the edge through Brewless: `POST
 * /api/runtime/edge/publish` with up to 100 paths, `PUT
 * /api/runtime/edge/redirects` with the whole set of redirects, and `PUT
 * /api/runtime/edge/mcp` with what the edge answers for the application's MCP
 * servers (brewless:mcp). `GET
 * /api/runtime/edge/status` reads back what became of them. Brewless
 * renders nothing itself; it fetches each page from the application and puts
 * it at the edge, in an operation of its own. Only when brewless.yml says
 * `edge: { publish: true }` for the environment, which gives every container
 * `BREWLESS_API_URL`, `BREWLESS_ENVIRONMENT` and `BREWLESS_EDGE_KEY`.
 *
 * Signed as the capacity client signs (CapacityClient::signature()): an
 * HMAC-SHA256 over the method, the path, the time and the SHA-256 of the
 * body (an empty body for the status). The key itself is never sent, logged or put in an exception.
 *
 * Brewless out of reach, busy (5xx) or throttling (429) is tried again after
 * half a second, a second and two seconds, each time signed anew: Brewless
 * refuses a signature it saw before. That is safe, because publishing a page
 * twice gives the same page, and a set of redirects or MCP servers replaces
 * the one before.
 *
 * Use Edge (or the facade) rather than this: it puts the paths in order and
 * sends them from a queued job, so the application never waits on Brewless.
 */
final readonly class EdgeClient
{
    public const string PUBLISH_PATH = '/api/runtime/edge/publish';

    public const string REDIRECTS_PATH = '/api/runtime/edge/redirects';

    public const string STATUS_PATH = '/api/runtime/edge/status';

    public const string MCP_PATH = '/api/runtime/edge/mcp';

    public const string DATA_TOKEN_PATH = '/api/runtime/edge/data/token';

    /** Paths Brewless takes in one request. */
    public const int MAX_PATHS = 100;

    /** Redirects Brewless keeps for one environment. */
    public const int MAX_REDIRECTS = 10_000;

    /** MCP servers the edge answers for in one environment. */
    public const int MAX_MCP_SERVERS = 20;

    /** The most the MCP servers may be together, in bytes as sent. */
    public const int MAX_MCP_BYTES = 512 * 1024;

    /**
     * @param  list<int>  $retryMilliseconds  how long to wait before each try after the first
     */
    public function __construct(
        private Factory $http,
        private ?string $url,
        private ?string $environment,
        #[SensitiveParameter]
        private ?string $key,
        private int $timeout = 10,
        private int $connectTimeout = 5,
        private array $retryMilliseconds = [500, 1000, 2000],
    ) {}

    /** Whether the environment may publish: the three variables are there. */
    public function configured(): bool
    {
        return $this->url !== null && $this->url !== '' && $this->environment !== null && $this->environment !== '' && $this->key !== null && $this->key !== '';
    }

    /** The environment the key belongs to; null without one. */
    public function environment(): ?string
    {
        return $this->environment !== null && $this->environment !== '' ? $this->environment : null;
    }

    /**
     * Ask Brewless to publish these paths, as they are given: 1 to 100, each a path starting with / or an
     * https:// URL on one of the environment's own hostnames, without a query. Gives the id of the operation.
     *
     * @param  list<string>  $paths
     *
     * @throws EdgeException
     */
    public function publish(array $paths, ?string $reason = null): string
    {
        if (count($paths) > self::MAX_PATHS) {
            throw EdgeException::tooManyPaths(count($paths));
        }

        return $this->operation($this->send('POST', self::PUBLISH_PATH, array_filter(['paths' => $paths, 'reason' => $reason], static fn (mixed $value): bool => $value !== null)));
    }

    /**
     * Replace every redirect at the edge with these. An empty list removes them all. Gives the id of the operation.
     *
     * @param  list<array{from: string, to: string, status: int}>  $rules
     *
     * @throws EdgeException
     */
    public function redirects(array $rules): string
    {
        if (count($rules) > self::MAX_REDIRECTS) {
            throw EdgeException::tooManyRedirects(count($rules));
        }

        return $this->operation($this->send('PUT', self::REDIRECTS_PATH, ['redirects' => $rules]));
    }

    /**
     * Replace what the edge answers for the application's MCP servers with these (McpDiscovery builds
     * them): per path, the `initialize` and the lists the server gave itself. An empty list removes them
     * all. Gives the id of the operation.
     *
     * @param  list<array<string, mixed>>  $servers
     *
     * @throws EdgeException
     */
    public function mcp(array $servers): string
    {
        if (count($servers) > self::MAX_MCP_SERVERS) {
            throw EdgeException::tooManyMcpServers(count($servers));
        }

        return $this->operation($this->send('PUT', self::MCP_PATH, ['servers' => $servers]));
    }

    /**
     * A token that writes to the database at the edge (`edge.data`) for an hour, with the address of
     * that database. Brewless keeps no token: it asks bunny.net for a new one each time. A signed POST
     * without a body.
     *
     * @return array{url: string, token: string, expires_at: string}
     *
     * @throws EdgeException
     */
    public function dataToken(): array
    {
        $response = $this->send('POST', self::DATA_TOKEN_PATH);
        $this->refuse($response);
        $data = $response->json('data');

        if (! is_array($data) || ! is_string($data['url'] ?? null) || ! is_string($data['token'] ?? null) || ! is_string($data['expires_at'] ?? null)) {
            throw EdgeException::unexpectedAnswer($response->status());
        }

        return ['url' => $data['url'], 'token' => $data['token'], 'expires_at' => $data['expires_at']];
    }

    /**
     * What Brewless knows of publishing for this environment: whether it is on, the last publish, the
     * addresses published lately and how many redirects the edge keeps. A signed GET without a body.
     *
     * @throws EdgeException
     */
    public function status(): EdgeStatus
    {
        $response = $this->send('GET', self::STATUS_PATH);
        $this->refuse($response);
        $data = $response->json('data');

        return is_array($data) ? EdgeStatus::fromAnswer($data, $response->status()) : throw EdgeException::unexpectedAnswer($response->status());
    }

    /**
     * @param  array<string, mixed>|null  $payload  sent as JSON; null sends no body (and signs an empty one)
     *
     * @throws EdgeException
     */
    private function send(string $method, string $path, ?array $payload = null): Response
    {
        if (! $this->configured()) {
            throw EdgeUnavailable::notConfigured();
        }

        try {
            $body = $payload === null ? '' : json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw EdgeException::unwritable($exception->getMessage());
        }

        $url = rtrim((string) $this->url, '/').$path;
        $previous = 0;
        $tries = 0;

        while (true) {
            // A new timestamp for every try, never the one before: Brewless refuses a signature it already saw.
            $timestamp = max(Carbon::now()->getTimestamp(), $previous + 1);
            $previous = $timestamp;
            $tries++;
            $failure = null;

            try {
                $request = $this->http
                    ->timeout($this->timeout)
                    ->connectTimeout($this->connectTimeout)
                    ->acceptJson()
                    ->withHeaders([
                        'X-Brewless-Environment' => (string) $this->environment,
                        'X-Brewless-Timestamp' => (string) $timestamp,
                        'X-Brewless-Signature' => CapacityClient::signature($method, $path, (string) $timestamp, $body, (string) $this->key),
                    ]);

                if ($payload !== null) {
                    $request = $request->withBody($body, 'application/json');
                }

                $response = $request->send($method, $url);

                if (! $response->serverError() && $response->status() !== 429) {
                    return $response;
                }

                $reason = 'it answered '.$response->status();
            } catch (ConnectionException $exception) {
                $reason = 'no connection';
                $failure = $exception;
            }

            if ($tries > count($this->retryMilliseconds)) {
                throw EdgeUnreachable::because($reason, $tries, $failure);
            }

            Sleep::for($this->retryMilliseconds[$tries - 1])->milliseconds();
        }
    }

    /**
     * @throws EdgeException
     */
    private function operation(Response $response): string
    {
        $this->refuse($response);

        $operation = $response->json('data.operation');

        return is_string($operation) && $operation !== '' ? $operation : throw EdgeException::unexpectedAnswer($response->status());
    }

    /**
     * Throws for an answer that says no: 403 publishing switched off, any other failure a refusal.
     *
     * @throws EdgeException
     */
    private function refuse(Response $response): void
    {
        if ($response->successful()) {
            return;
        }

        $message = $response->json('message');
        $message = is_string($message) ? $message : null;

        if ($response->status() === 403) {
            throw EdgeUnavailable::switchedOff($message);
        }

        $errors = $response->json('errors');

        throw EdgeRefused::answered($response->status(), $message, is_array($errors) ? $errors : []);
    }
}
