<?php

declare(strict_types=1);

namespace Brewless\Laravel\Edge;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Throwable;

/**
 * Sends the outbox (EdgeData::OUTBOX) to the database at the edge, after
 * the transaction that wrote it committed: with a token Brewless hands out
 * for an hour (kept in the cache until five minutes before it runs out),
 * straight to bunny.net, a hundred rows a request.
 *
 * A row the edge took leaves the outbox, unless it changed again in the
 * meantime: then the newer change stays for the next run. The edge keeps the
 * newest version of a row (the later of two in the same microsecond), so two
 * jobs sending the same row, or an older one late, never replace a row with an
 * older one. A row taken away and then put late comes back until the next
 * `brewless:edge-data`.
 *
 * The table of a collection is made when it is not there yet, so a row can
 * be published before the deploy that names its route. Brewless adds the
 * indexes and the full-text search of the routes at the deploy.
 *
 * Brewless or the database away is tried again later, five times over some
 * twenty minutes; the rows wait in the outbox meanwhile, and the next change
 * or `brewless:edge-data` sends them. A refusal (no `edge.data` for this
 * environment) is logged as a warning. Neither key nor token is logged.
 */
final class SyncEdgeData implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    /** Rows per request to the database. */
    public const int ROWS = 100;

    /** Requests per run; a longer outbox goes on in a new job. */
    public const int ROUNDS = 20;

    public int $tries = 5;

    public function __construct(public readonly ?string $database = null)
    {
        $this->afterCommit();
    }

    /**
     * Seconds before each next try.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 60, 300, 900];
    }

    public function handle(EdgeClient $client, EdgeSql $sql, ConnectionResolverInterface $databases, Repository $cache, LoggerInterface $log): void
    {
        if (! $client->configured()) {
            return;
        }

        $outbox = fn () => $databases->connection($this->database)->table(EdgeData::OUTBOX);
        $cacheKey = 'brewless:edge-data-token:'.$client->environment();

        try {
            for ($round = 0; $round < self::ROUNDS; $round++) {
                /** @var list<object{id: int, collection: string, key: string, version: int|string, data: string|null}> $rows */
                $rows = $outbox()->orderBy('id')->limit(self::ROWS)->get()->all();

                if ($rows === []) {
                    return;
                }

                $access = self::token($client, $cache, $cacheKey);
                $statements = self::statements($rows);

                try {
                    $results = array_slice($sql->execute($access['url'], $access['token'], $statements), count($statements) - count($rows));
                } catch (EdgeUnreachable $exception) {
                    // A token bunny.net no longer takes looks the same as bunny.net away: ask a new one next time.
                    $cache->forget($cacheKey);

                    throw $exception;
                }

                $failed = [];

                foreach ($rows as $index => $row) {
                    if ($results[$index]['ok'] ?? false) {
                        $outbox()->where('id', $row->id)->where('version', $row->version)->delete();
                    } else {
                        $failed[$row->collection] = $results[$index]['error'] ?? 'no answer';
                    }
                }

                if ($failed !== []) {
                    foreach ($failed as $collection => $error) {
                        $log->warning('A row of "'.$collection.'" could not be written to the database at the edge; it stays in the outbox.', ['error' => $error]);
                    }

                    throw EdgeUnreachable::because('the database at the edge refused '.count($failed).' collection(s)', 1);
                }

                if (count($rows) < self::ROWS) {
                    return;
                }
            }

            dispatch(new self($this->database));
        } catch (EdgeUnreachable $exception) {
            if ($this->attempts() >= $this->tries) {
                throw $exception;
            }

            $backoff = $this->backoff();
            $this->release($backoff[$this->attempts() - 1] ?? end($backoff));
        } catch (EdgeUnavailable $exception) {
            if ($exception->switchedOff) {
                $this->refused($exception, $log);
            }
        } catch (EdgeException $exception) {
            $this->refused($exception, $log);
        }
    }

    /**
     * The table a collection is kept in at the edge. The same statement as Brewless's deploy makes it with.
     */
    public static function table(string $collection): string
    {
        return 'CREATE TABLE IF NOT EXISTS edge_'.$collection.' (key TEXT PRIMARY KEY, version INTEGER NOT NULL, data TEXT NOT NULL CHECK (json_valid(data)))';
    }

    /**
     * The statements for these rows: the tables first, then one statement per row, in the same order.
     *
     * @param  list<object{collection: string, key: string, version: int|string, data: string|null}>  $rows
     * @return list<array{sql: string, args?: list<string|int|null>}>
     */
    public static function statements(array $rows): array
    {
        $tables = [];
        $writes = [];

        foreach ($rows as $row) {
            // Checked again: the outbox is a table anyone with the database can write to.
            EdgeData::check($row->collection, $row->key);
            $table = 'edge_'.$row->collection;
            $tables[$table] = ['sql' => self::table($row->collection)];
            $version = (int) $row->version;

            $writes[] = $row->data === null
                ? ['sql' => 'DELETE FROM '.$table.' WHERE key = ? AND version <= ?', 'args' => [$row->key, $version]]
                : ['sql' => 'INSERT INTO '.$table.' (key, version, data) VALUES (?, ?, ?) ON CONFLICT (key) DO UPDATE SET version = excluded.version, data = excluded.data WHERE excluded.version >= '.$table.'.version', 'args' => [$row->key, $version, $row->data]];
        }

        return [...array_values($tables), ...$writes];
    }

    /**
     * @return array{url: string, token: string, expires_at: string}
     *
     * @throws EdgeException
     */
    private static function token(EdgeClient $client, Repository $cache, string $cacheKey): array
    {
        $kept = $cache->get($cacheKey);

        if (is_array($kept) && is_string($kept['url'] ?? null) && is_string($kept['token'] ?? null) && is_string($kept['expires_at'] ?? null)) {
            /** @var array{url: string, token: string, expires_at: string} $kept */
            return $kept;
        }

        $access = $client->dataToken();
        self::keep($cache, $cacheKey, $access);

        return $access;
    }

    /**
     * @param  array{url: string, token: string, expires_at: string}  $access
     */
    private static function keep(Repository $cache, string $cacheKey, #[SensitiveParameter] array $access): void
    {
        try {
            $seconds = (int) Carbon::now()->diffInSeconds(Carbon::parse($access['expires_at']), false) - 300;
        } catch (Throwable) {
            return;
        }

        if ($seconds > 0) {
            $cache->put($cacheKey, $access, $seconds);
        }
    }

    private function refused(EdgeException $exception, LoggerInterface $log): void
    {
        $log->warning($exception->getMessage());

        $this->fail($exception);
    }
}
