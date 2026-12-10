<?php

declare(strict_types=1);

use Brewless\Laravel\Edge\EdgeData;
use Brewless\Laravel\Edge\EdgeException;
use Brewless\Laravel\Edge\PublishesToEdge;
use Brewless\Laravel\Edge\SyncEdgeData;
use Brewless\Laravel\Facades\Edge;
use Brewless\Laravel\Tests\TestCase;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\AssertionFailedError;

uses(TestCase::class);

/*
 * The database at the edge (BL-383): rows go to the outbox inside the
 * transaction of the save, and a queued job sends them to bunny.net with a
 * token Brewless hands out. Here bunny.net is a SQLite database in memory,
 * so the SQL that is sent is run for real.
 */

const DATA_KEY = 'ZWRnZS1rZXktZm9yLXRlc3RzLTMyLWJ5dGVzLWxvbmch';

const DATA_ENVIRONMENT = '01k9edgeenvironment00000002';

const DATA_URL = 'https://01edge-x.lite.bunnydb.net';

final class EdgeEvent extends Model
{
    use PublishesToEdge;

    public $timestamps = false;

    protected $table = 'edge_test_events';

    protected $guarded = [];

    protected $attributes = ['published' => true];

    public function edgeCollection(): string
    {
        return 'events';
    }

    public function toEdge(): ?array
    {
        return $this->published ? ['slug' => $this->slug, 'title' => $this->title] : null;
    }
}

/** bunny.net's database, as SQLite in memory, and what was asked of it and of Brewless. */
final class FakeBunnyDatabase
{
    public PDO $pdo;

    /** @var list<string> */
    public array $tokens = [];

    public int $tokenRequests = 0;

    public bool $down = false;

    public function __construct()
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    /** @return array<string, array<string, mixed>> */
    public function rows(string $collection = 'events'): array
    {
        $rows = [];

        foreach ($this->pdo->query('SELECT key, version, data FROM edge_'.$collection.' ORDER BY key')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[$row['key']] = [...json_decode($row['data'], true), '_version' => (int) $row['version']];
        }

        return $rows;
    }

    public function fake(): void
    {
        Http::fake([
            'acme.brewless.eu/api/runtime/edge/data/token' => function (): mixed {
                $this->tokenRequests++;

                return Http::response(['data' => ['url' => DATA_URL, 'token' => 'jwt-write-'.$this->tokenRequests, 'expires_at' => Carbon::now()->addHour()->toIso8601String()]]);
            },
            '01edge-x.lite.bunnydb.net/*' => function (Request $request): mixed {
                if ($this->down) {
                    return Http::response('', 502);
                }

                $this->tokens[] = (string) $request->header('Authorization')[0];
                $results = [];

                foreach ($request->data()['requests'] as $asked) {
                    if ($asked['type'] !== 'execute') {
                        $results[] = ['type' => 'ok', 'response' => ['type' => 'close']];

                        continue;
                    }

                    try {
                        $statement = $this->pdo->prepare($asked['stmt']['sql']);
                        $statement->execute(array_map(static fn (array $value): mixed => match ($value['type']) {
                            'null' => null,
                            'integer' => (int) $value['value'],
                            default => $value['value'],
                        }, $asked['stmt']['args']));
                        $rows = array_map(
                            static fn (array $row): array => array_map(static fn (mixed $cell): array => $cell === null ? ['type' => 'null'] : (is_int($cell) ? ['type' => 'integer', 'value' => (string) $cell] : ['type' => 'text', 'value' => (string) $cell]), $row),
                            $statement->fetchAll(PDO::FETCH_NUM),
                        );
                        $results[] = ['type' => 'ok', 'response' => ['type' => 'execute', 'result' => ['cols' => [], 'rows' => $rows]]];
                    } catch (PDOException $exception) {
                        $results[] = ['type' => 'error', 'error' => ['message' => 'SQLite error: '.$exception->getMessage()]];
                    }
                }

                return Http::response(['results' => $results]);
            },
        ]);
    }
}

function bunnyDatabase(): FakeBunnyDatabase
{
    $database = new FakeBunnyDatabase;
    $database->fake();

    return $database;
}

function syncEdgeData(int $attempt = 1): SyncEdgeData
{
    $job = new SyncEdgeData;
    $job->withFakeQueueInteractions();
    $job->job->attempts = $attempt;
    app()->call([$job, 'handle']);

    return $job;
}

function outbox(): array
{
    return DB::table(EdgeData::OUTBOX)->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();
}

beforeEach(function (): void {
    config([
        'brewless.edge_publish.url' => 'https://acme.brewless.eu/',
        'brewless.edge_publish.environment' => DATA_ENVIRONMENT,
        'brewless.edge_publish.key' => DATA_KEY,
        'brewless.edge_data.models' => [EdgeEvent::class],
    ]);

    (require __DIR__.'/../../database/migrations/create_brewless_edge_outbox_table.php.stub')->up();
    Schema::create('edge_test_events', static function (Blueprint $table): void {
        $table->id();
        $table->string('slug');
        $table->string('title');
        $table->boolean('published')->default(true);
    });

    // Every test has its own application, and so its own event dispatcher for the model's listeners.
    EdgeEvent::clearBootedModels();
    Http::preventStrayRequests();
    Carbon::setTestNow(CarbonImmutable::parse('2026-12-10 12:00:00.000001'));
});

test('a save writes its row to the outbox inside its own transaction, and queues the sending after the commit', function (): void {
    config(['queue.default' => 'database', 'queue.connections.database.connection' => 'testing']);

    DB::transaction(static function (): void {
        EdgeEvent::query()->create(['slug' => 'summer-fair', 'title' => 'Summer fair']);

        expect(outbox())->toHaveCount(1)->and(DB::table('jobs')->count())->toBe(0);
    });

    expect(DB::table('jobs')->count())->toBe(1);
    expect(outbox()[0])->toMatchArray(['collection' => 'events', 'key' => '1', 'data' => '{"slug":"summer-fair","title":"Summer fair"}']);

    try {
        DB::transaction(static function (): void {
            EdgeEvent::query()->create(['slug' => 'never', 'title' => 'Never']);

            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }

    expect(outbox())->toHaveCount(1)->and(DB::table('jobs')->count())->toBe(1);
});

test('the job sends the outbox to bunny.net with a token from Brewless, signed, and keeps the token', function (): void {
    Queue::fake();
    $bunny = bunnyDatabase();
    EdgeEvent::query()->create(['slug' => 'summer-fair', 'title' => 'Summer fair']);
    EdgeEvent::query()->create(['slug' => 'draft', 'title' => 'Draft', 'published' => false]);

    syncEdgeData();

    expect($bunny->rows())->toBe(['1' => ['slug' => 'summer-fair', 'title' => 'Summer fair', '_version' => (int) Carbon::now()->getPreciseTimestamp()]])
        ->and(outbox())->toBe([])
        ->and($bunny->tokens)->toBe(['Bearer jwt-write-1']);

    Http::assertSent(static function (Request $request): bool {
        $expected = hash_hmac('sha256', "POST\n/api/runtime/edge/data/token\n".Carbon::now()->getTimestamp()."\n".hash('sha256', ''), DATA_KEY);

        return $request->url() === 'https://acme.brewless.eu/api/runtime/edge/data/token'
            && $request->header('X-Brewless-Signature') === [$expected]
            && ! str_contains(json_encode($request->headers()).$request->body(), DATA_KEY);
    });

    EdgeEvent::query()->whereKey(1)->firstOrFail()->update(['title' => 'Summer fair 2027']);
    syncEdgeData();

    expect($bunny->tokenRequests)->toBe(1)
        ->and($bunny->rows()['1']['title'])->toBe('Summer fair 2027');
});

test('unpublishing or deleting takes the row away, and an older change never puts it back', function (): void {
    Queue::fake();
    $bunny = bunnyDatabase();
    $first = EdgeEvent::query()->create(['slug' => 'a', 'title' => 'A']);
    $second = EdgeEvent::query()->create(['slug' => 'b', 'title' => 'B']);
    syncEdgeData();

    $old = SyncEdgeData::statements([(object) ['collection' => 'events', 'key' => '1', 'version' => 1, 'data' => '{"slug":"a","title":"Old"}']]);

    Carbon::setTestNow(Carbon::now()->addSecond());
    $first->update(['published' => false]);
    $second->delete();
    syncEdgeData();

    expect($bunny->rows())->toBe([]);

    foreach ($old as $statement) {
        $bunny->pdo->prepare($statement['sql'])->execute($statement['args'] ?? []);
    }

    // A late put of a row that was taken away comes back; brewless:edge-data takes it away again.
    expect(array_keys($bunny->rows()))->toBe([1]);

    $bunny->pdo->exec("UPDATE edge_events SET version = 5, data = '{\"slug\":\"a\",\"title\":\"New\"}'");
    foreach ($old as $statement) {
        $bunny->pdo->prepare($statement['sql'])->execute($statement['args'] ?? []);
    }

    expect($bunny->rows()['1']['title'])->toBe('New');
});

test('a change made while the job was sending stays in the outbox for the next run', function (): void {
    Queue::fake();
    EdgeEvent::query()->create(['slug' => 'a', 'title' => 'A']);

    Http::fake([
        'acme.brewless.eu/*' => Http::response(['data' => ['url' => DATA_URL, 'token' => 'jwt-write-1', 'expires_at' => Carbon::now()->addHour()->toIso8601String()]]),
        '01edge-x.lite.bunnydb.net/*' => function (Request $request): mixed {
            // Saved again between the read of the outbox and the answer of bunny.net.
            Carbon::setTestNow(Carbon::now()->addSecond());
            EdgeEvent::query()->whereKey(1)->update(['title' => 'A2']);
            EdgeEvent::query()->whereKey(1)->firstOrFail()->publishToEdge();

            return Http::response(['results' => array_map(static fn (): array => ['type' => 'ok', 'response' => ['type' => 'execute', 'result' => ['rows' => []]]], $request->data()['requests'])]);
        },
    ]);

    syncEdgeData();

    expect(outbox())->toHaveCount(1)->and(outbox()[0]['data'])->toBe('{"slug":"a","title":"A2"}');
});

test('fields whose name says they are personal or secret are refused, whatever their value', function (array $fields, string $field): void {
    expect(static fn () => Edge::putData('events', '1', $fields))->toThrow(EdgeException::class, '"'.$field.'"');
    expect(outbox())->toBe([]);
})->with([
    'email' => [['title' => 'A', 'email' => 'x'], 'email'],
    'contact_email' => [['contact_email' => 'x'], 'contact_email'],
    'apiToken' => [['apiToken' => 'x'], 'apiToken'],
    'remember_token' => [['remember_token' => null], 'remember_token'],
    'nested ip' => [['visitor' => ['IP' => '127.0.0.1']], 'visitor.IP'],
    'iban' => [['payout_iban' => 'NL00'], 'payout_iban'],
]);

test('public fields with a refused word inside another word are taken', function (): void {
    Queue::fake();

    Edge::putData('events', 'x', ['description' => 'A', 'zip' => '1234AB', 'tokenizer' => 'b', 'shipping' => true]);

    expect(outbox())->toHaveCount(1);
});

test('a collection or key the edge never takes is refused before anything is written', function (string $collection, string $key): void {
    expect(static fn () => Edge::putData($collection, $key, ['title' => 'A']))->toThrow(EdgeException::class);
})->with([
    ['Events', '1'],
    ['events; DROP TABLE x', '1'],
    ['events', ''],
    ['events', str_repeat('k', 256)],
]);

test('bunny.net away keeps the rows in the outbox, asks a new token next time and tries again later', function (): void {
    Queue::fake();
    $bunny = bunnyDatabase();
    EdgeEvent::query()->create(['slug' => 'a', 'title' => 'A']);
    $bunny->down = true;

    $job = syncEdgeData();

    expect(outbox())->toHaveCount(1)
        ->and(Cache::get('brewless:edge-data-token:'.DATA_ENVIRONMENT))->toBeNull();
    $job->assertReleased(10);

    $bunny->down = false;
    syncEdgeData(2);

    expect(outbox())->toBe([])->and($bunny->tokenRequests)->toBe(2);
});

test('a statement bunny.net refuses keeps its row and logs which collection, never the token', function (): void {
    Queue::fake();
    Log::spy();
    $bunny = bunnyDatabase();
    $bunny->pdo->exec('CREATE TABLE edge_events (key TEXT PRIMARY KEY, version INTEGER NOT NULL, data TEXT NOT NULL CHECK (length(data) < 5))');
    EdgeEvent::query()->create(['slug' => 'a', 'title' => 'A']);

    syncEdgeData()->assertReleased(10);

    expect(outbox())->toHaveCount(1);
    Log::shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context): bool => str_contains($message, '"events"') && ! str_contains(json_encode($context), 'jwt-write'));
});

test('an environment without edge.data fails the job with a warning', function (): void {
    Queue::fake();
    Log::spy();
    Http::fake(['acme.brewless.eu/*' => Http::response(['message' => 'This environment has no database at the edge.'], 409)]);
    EdgeEvent::query()->create(['slug' => 'a', 'title' => 'A']);

    syncEdgeData()->assertFailed();

    expect(outbox())->toHaveCount(1);
    Log::shouldHaveReceived('warning')->withArgs(static fn (string $message): bool => str_contains($message, 'no database at the edge'));
});

test('without the edge key nothing is written or queued', function (): void {
    config(['brewless.edge_publish.key' => null]);
    Queue::fake();

    EdgeEvent::query()->create(['slug' => 'a', 'title' => 'A']);
    Edge::forgetData('events', '1');

    expect(outbox())->toBe([]);
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

test('brewless:edge-data puts right what differs, and --rebuild puts every row', function (): void {
    Queue::fake();
    $bunny = bunnyDatabase();
    EdgeEvent::query()->create(['slug' => 'a', 'title' => 'A']);
    EdgeEvent::query()->create(['slug' => 'b', 'title' => 'B']);
    EdgeEvent::query()->create(['slug' => 'c', 'title' => 'C', 'published' => false]);
    syncEdgeData();

    $bunny->pdo->exec("UPDATE edge_events SET data = '{\"slug\":\"b\",\"title\":\"Stale\"}' WHERE key = '2'");
    $bunny->pdo->exec("INSERT INTO edge_events (key, version, data) VALUES ('9', 1, '{\"slug\":\"gone\"}')");
    $bunny->pdo->exec("DELETE FROM edge_events WHERE key = '1'");

    $this->artisan('brewless:edge-data')->expectsOutputToContain('2 rows, 2 put, 1 taken away')->assertSuccessful();
    Queue::assertPushed(SyncEdgeData::class);
    syncEdgeData();

    expect(array_map(static fn (array $row): string => $row['title'] ?? $row['slug'], $bunny->rows()))->toBe(['1' => 'A', '2' => 'B']);

    $this->artisan('brewless:edge-data')->expectsOutputToContain('2 rows, 0 put, 0 taken away')->assertSuccessful();
    $this->artisan('brewless:edge-data --rebuild')->expectsOutputToContain('2 rows, 2 put, 0 taken away')->assertSuccessful();
});

test('brewless:edge-data on a new database at the edge puts every row, and says so without the key', function (): void {
    Queue::fake();
    bunnyDatabase();
    EdgeEvent::query()->create(['slug' => 'a', 'title' => 'A']);
    DB::table(EdgeData::OUTBOX)->delete();

    $this->artisan('brewless:edge-data')->expectsOutputToContain('1 rows, 1 put, 0 taken away')->assertSuccessful();

    config(['brewless.edge_publish.key' => null]);
    $this->artisan('brewless:edge-data')->expectsOutputToContain('no edge key')->assertSuccessful();
});

test('the fake keeps the rows a model publishes and asserts them', function (): void {
    $fake = Edge::fake();

    $event = EdgeEvent::query()->create(['slug' => 'a', 'title' => 'A']);
    $fake->assertDataPut('events', '1', ['slug' => 'a', 'title' => 'A']);
    $fake->assertDataPut('events', '1', static fn (array $fields): bool => $fields['slug'] === 'a');

    $event->delete();
    $fake->assertDataForgotten('events', '1');

    expect(static fn () => $fake->assertDataPut('events', '1'))->toThrow(AssertionFailedError::class)
        ->and(static fn () => Edge::putData('events', '2', ['email' => 'x']))->toThrow(EdgeException::class);

    Edge::fake()->assertNoData();
    expect(outbox())->toBe([]);
});
