<?php

declare(strict_types=1);

namespace Brewless\Laravel\Edge;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Carbon;
use JsonException;

/**
 * The application's side of the database at the edge (`edge.data` and
 * `edge.routes` in brewless.yml): the edge script answers a route from it
 * without waking the container, and this keeps it a copy of what the
 * application publishes.
 *
 * A change is written to the outbox (`brewless_edge_outbox`) on the
 * connection of the change itself, so inside its transaction: a change that
 * commits is sent, one that rolls back never is. SyncEdgeData sends the
 * outbox from the queue, after the commit. Every row carries the time it
 * changed, in microseconds, and the edge keeps the newest.
 *
 * Everybody can read that database through the routes, so it only takes
 * public data: a field whose name says it is personal or secret is refused
 * (REFUSED_WORDS), whatever its value.
 *
 * The rules are static, so the fake checks exactly what the real one checks.
 */
final readonly class EdgeData
{
    public const string OUTBOX = 'brewless_edge_outbox';

    public const int MAX_KEY = 255;

    /** The largest row, as JSON: the edge answers a list of up to 50 of them in one response. */
    public const int MAX_ROW_BYTES = 65_536;

    /** A collection, as `edge.routes` in brewless.yml names it (the app's ManifestSchema::EDGE_DATA_NAME). */
    public const string COLLECTION = '/^[a-z][a-z0-9_]{0,39}$/D';

    /** A word of a field name that keeps the field out of the database at the edge. */
    public const array REFUSED_WORDS = ['password', 'passwd', 'token', 'secret', 'email', 'phone', 'iban', 'ip'];

    public function __construct(private ConnectionResolverInterface $databases, private Dispatcher $bus, private bool $configured) {}

    public function configured(): bool
    {
        return $this->configured;
    }

    /**
     * Publish this row, or replace it: its fields as the edge answers them.
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws EdgeException for a collection, key or field the edge never takes
     */
    public function put(string $collection, string $key, array $fields, ?string $connection = null): void
    {
        $data = self::row($collection, $key, $fields);

        if ($this->configured) {
            $this->write($collection, $key, $data, $connection);
        }
    }

    /**
     * Take this row away from the edge.
     *
     * @throws EdgeException for a collection or key the edge never takes
     */
    public function forget(string $collection, string $key, ?string $connection = null): void
    {
        self::check($collection, $key);

        if ($this->configured) {
            $this->write($collection, $key, null, $connection);
        }
    }

    /**
     * The row as JSON, checked.
     *
     * @param  array<array-key, mixed>  $fields
     *
     * @throws EdgeException
     */
    public static function row(string $collection, string $key, array $fields): string
    {
        self::check($collection, $key);
        self::refuse($collection, $fields);

        // The edge answers a row as an object of fields, never as a list.
        try {
            $json = json_encode((object) $fields, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw EdgeException::unwritable($exception->getMessage());
        }

        if (strlen($json) > self::MAX_ROW_BYTES) {
            throw EdgeException::rowTooLarge($collection, $key, strlen($json));
        }

        return $json;
    }

    /**
     * @throws EdgeException
     */
    public static function check(string $collection, string $key): void
    {
        if (preg_match(self::COLLECTION, $collection) !== 1) {
            throw EdgeException::invalidCollection($collection);
        }

        if ($key === '' || mb_strlen($key) > self::MAX_KEY) {
            throw EdgeException::invalidKey($collection);
        }
    }

    /**
     * Whether a field name holds a refused word: `email`, `contact_email`, `apiToken` and `IP` do,
     * `description`, `zip` and `tokenizer` do not.
     */
    public static function refused(string $field): bool
    {
        $words = preg_split('/[^a-z0-9]+/', strtolower((string) preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $field))) ?: [];

        return array_intersect($words, self::REFUSED_WORDS) !== [];
    }

    /** The version of a change made now: microseconds, so a later change is always newer. */
    public static function version(): int
    {
        return (int) Carbon::now()->getPreciseTimestamp();
    }

    /**
     * @param  array<array-key, mixed>  $fields
     *
     * @throws EdgeException
     */
    private static function refuse(string $collection, array $fields, string $prefix = ''): void
    {
        foreach ($fields as $field => $value) {
            if (is_string($field) && self::refused($field)) {
                throw EdgeException::refusedField($collection, $prefix.$field);
            }

            if (is_array($value)) {
                self::refuse($collection, $value, $prefix.$field.'.');
            }
        }
    }

    /**
     * Write a row (JSON from row()) or its removal (null) to the outbox without sending it yet: for many
     * rows at once, followed by one SyncEdgeData.
     */
    public function stage(string $collection, string $key, ?string $data, ?string $connection = null): void
    {
        $this->databases->connection($connection)->table(self::OUTBOX)->upsert(
            [['collection' => $collection, 'key' => $key, 'version' => self::version(), 'data' => $data, 'created_at' => Carbon::now()]],
            ['collection', 'key'],
            ['version', 'data', 'created_at'],
        );
    }

    private function write(string $collection, string $key, ?string $data, ?string $connection): void
    {
        $this->stage($collection, $key, $data, $connection);

        $this->bus->dispatch(new SyncEdgeData($connection));
    }
}
