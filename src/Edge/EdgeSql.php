<?php

declare(strict_types=1);

namespace Brewless\Laravel\Edge;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use SensitiveParameter;

/**
 * Talks to the database at the edge (a Bunny Database, `edge.data`) itself:
 * `POST <url>/v2/pipeline` with the token Brewless handed out for an hour.
 * Brewless is not in between, so writing a thousand rows wakes nothing of
 * Brewless's.
 *
 * Every statement gets its own result: bunny.net answers a statement that
 * fails with a 200 and an error in its place, and the others still run.
 */
final readonly class EdgeSql
{
    public function __construct(private Factory $http, private int $timeout = 15) {}

    /**
     * @param  list<array{sql: string, args?: list<string|int|null>}>  $statements
     * @return list<array{ok: bool, rows: list<list<string|int|float|null>>, error: string|null}>
     *
     * @throws EdgeUnreachable when the database cannot be reached or answers with a failure
     */
    public function execute(string $url, #[SensitiveParameter] string $token, array $statements): array
    {
        $requests = array_map(static fn (array $statement): array => ['type' => 'execute', 'stmt' => [
            'sql' => $statement['sql'],
            'args' => array_map(self::value(...), $statement['args'] ?? []),
        ]], $statements);

        try {
            $response = $this->http->timeout($this->timeout)->withToken($token)->acceptJson()
                ->post(rtrim($url, '/').'/v2/pipeline', ['requests' => [...$requests, ['type' => 'close']]]);
        } catch (ConnectionException $exception) {
            throw EdgeUnreachable::because('the database at the edge could not be reached', 1, $exception);
        }

        $results = $response->json('results');

        if (! $response->successful() || ! is_array($results)) {
            throw EdgeUnreachable::because('the database at the edge answered '.$response->status(), 1);
        }

        $answers = [];

        foreach (array_keys($statements) as $index) {
            $result = $results[$index] ?? null;

            if (! is_array($result) || ($result['type'] ?? null) !== 'ok') {
                $message = is_array($result) ? ($result['error']['message'] ?? null) : null;
                $answers[] = ['ok' => false, 'rows' => [], 'error' => is_string($message) ? $message : 'no answer'];

                continue;
            }

            $rows = $result['response']['result']['rows'] ?? [];
            $answers[] = ['ok' => true, 'rows' => array_values(array_map(
                static fn (mixed $row): array => array_values(array_map(self::fromSql(...), is_array($row) ? $row : [])),
                is_array($rows) ? $rows : [],
            )), 'error' => null];
        }

        return $answers;
    }

    /**
     * @return array{type: string, value?: string}
     */
    private static function value(string|int|null $value): array
    {
        return match (true) {
            $value === null => ['type' => 'null'],
            is_int($value) => ['type' => 'integer', 'value' => (string) $value],
            default => ['type' => 'text', 'value' => $value],
        };
    }

    private static function fromSql(mixed $cell): string|int|float|null
    {
        if (! is_array($cell) || ($cell['type'] ?? 'null') === 'null') {
            return null;
        }

        $value = $cell['value'] ?? null;

        return match ($cell['type']) {
            'integer' => (int) $value,
            'float' => (float) $value,
            default => is_scalar($value) ? (string) $value : null,
        };
    }
}
