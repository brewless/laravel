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
 * /api/runtime/edge/publish` with up to 100 paths, and `PUT
 * /api/runtime/edge/redirects` with the whole set of redirects. Brewless
 * renders nothing itself; it fetches each page from the application and puts
 * it at the edge, in an operation of its own. Only when brewless.yml says
 * `edge: { publish: true }` for the environment, which gives every container
 * `BREWLESS_API_URL`, `BREWLESS_ENVIRONMENT` and `BREWLESS_EDGE_KEY`.
 *
 * Signed as the capacity client signs (CapacityClient::signature()): an
 * HMAC-SHA256 over the method, the path, the time and the SHA-256 of the
 * body. The key itself is never sent, logged or put in an exception.
 *
 * Brewless out of reach, busy (5xx) or throttling (429) is tried again after
 * half a second, a second and two seconds, each time signed anew: Brewless
 * refuses a signature it saw before. That is safe, because publishing a page
 * twice gives the same page, and a set of redirects replaces the one before.
 *
 * Use Edge (or the facade) rather than this: it puts the paths in order and
 * sends them from a queued job, so the application never waits on Brewless.
 */
final readonly class EdgeClient
{
    public const string PUBLISH_PATH = '/api/runtime/edge/publish';

    public const string REDIRECTS_PATH = '/api/runtime/edge/redirects';

    /** Paths Brewless takes in one request. */
    public const int MAX_PATHS = 100;

    /** Redirects Brewless keeps for one environment. */
    public const int MAX_REDIRECTS = 10_000;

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

        return $this->send('POST', self::PUBLISH_PATH, array_filter(['paths' => $paths, 'reason' => $reason], static fn (mixed $value): bool => $value !== null));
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

        return $this->send('PUT', self::REDIRECTS_PATH, ['redirects' => $rules]);
    }

    /**
     * @param  array<string, mixed>  $payload
     *
     * @throws EdgeException
     */
    private function send(string $method, string $path, array $payload): string
    {
        if (! $this->configured()) {
            throw EdgeUnavailable::notConfigured();
        }

        try {
            $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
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
                $response = $this->http
                    ->timeout($this->timeout)
                    ->connectTimeout($this->connectTimeout)
                    ->acceptJson()
                    ->withHeaders([
                        'X-Brewless-Environment' => (string) $this->environment,
                        'X-Brewless-Timestamp' => (string) $timestamp,
                        'X-Brewless-Signature' => CapacityClient::signature($method, $path, (string) $timestamp, $body, (string) $this->key),
                    ])
                    ->withBody($body, 'application/json')
                    ->send($method, $url);

                if (! $response->serverError() && $response->status() !== 429) {
                    return $this->operation($response);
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
        $message = $response->json('message');
        $message = is_string($message) ? $message : null;

        if ($response->status() === 403) {
            throw EdgeUnavailable::switchedOff($message);
        }

        if (! $response->successful()) {
            $errors = $response->json('errors');

            throw EdgeRefused::answered($response->status(), $message, is_array($errors) ? $errors : []);
        }

        $operation = $response->json('data.operation');

        return is_string($operation) && $operation !== '' ? $operation : throw EdgeException::unexpectedAnswer($response->status());
    }
}
