<?php

declare(strict_types=1);

use Brewless\Laravel\Edge\Edge as EdgeService;
use Brewless\Laravel\Edge\EdgeApi;
use Brewless\Laravel\Edge\EdgeClient;
use Brewless\Laravel\Edge\EdgeException;
use Brewless\Laravel\Edge\EdgeLastPublish;
use Brewless\Laravel\Edge\EdgePublication;
use Brewless\Laravel\Edge\EdgeRefused;
use Brewless\Laravel\Edge\EdgeStatus;
use Brewless\Laravel\Edge\EdgeUnavailable;
use Brewless\Laravel\Edge\EdgeUnreachable;
use Brewless\Laravel\Edge\FakeEdge;
use Brewless\Laravel\Edge\PublishRedirects;
use Brewless\Laravel\Edge\PublishToEdge;
use Brewless\Laravel\Edge\RedirectsCsv;
use Brewless\Laravel\Facades\Edge;
use Brewless\Laravel\Tests\TestCase;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\AssertionFailedError;

uses(TestCase::class);

const EDGE_KEY = 'ZWRnZS1rZXktZm9yLXRlc3RzLTMyLWJ5dGVzLWxvbmch';

const EDGE_ENVIRONMENT = '01k9edgeenvironment00000001';

beforeEach(function (): void {
    config([
        'brewless.edge_publish.url' => 'https://acme.brewless.eu/',
        'brewless.edge_publish.environment' => EDGE_ENVIRONMENT,
        'brewless.edge_publish.key' => EDGE_KEY,
    ]);

    Http::preventStrayRequests();
});

/**
 * @return array{data: array<string, mixed>}
 */
function edgeOperation(array $changes = []): array
{
    return ['data' => [...['operation' => '01k9operation0000000000001', 'status' => 'pending', 'paths' => 1], ...$changes]];
}

function runJob(PublishToEdge|PublishRedirects $job, int $attempt = 1): PublishToEdge|PublishRedirects
{
    $job->withFakeQueueInteractions();
    $job->job->attempts = $attempt;
    app()->call([$job, 'handle']);

    return $job;
}

test('a publish is signed over the exact body, like every runtime request', function (): void {
    Carbon::setTestNow(CarbonImmutable::createFromTimestamp(1793000000));
    Http::fake(['acme.brewless.eu/*' => Http::response(edgeOperation(['paths' => 2]), 202)]);

    $operation = Edge::publishNow(['/blog/hello', 'https://shop.example/sitemap.xml'], 'entry.saved');

    Http::assertSent(static function (Request $request): bool {
        $body = '{"paths":["/blog/hello","https://shop.example/sitemap.xml"],"reason":"entry.saved"}';
        $expected = hash_hmac('sha256', "POST\n/api/runtime/edge/publish\n1793000000\n".hash('sha256', $body), EDGE_KEY);

        return $request->method() === 'POST'
            && $request->url() === 'https://acme.brewless.eu/api/runtime/edge/publish'
            && $request->body() === $body
            && $request->header('Content-Type') === ['application/json']
            && $request->header('Accept') === ['application/json']
            && $request->header('X-Brewless-Environment') === [EDGE_ENVIRONMENT]
            && $request->header('X-Brewless-Timestamp') === ['1793000000']
            && $request->header('X-Brewless-Signature') === [$expected]
            && ! str_contains(json_encode($request->headers()).$request->body(), EDGE_KEY);
    });

    expect($operation)->toBe('01k9operation0000000000001');
});

test('the redirects are put whole, signed over the exact body', function (): void {
    Carbon::setTestNow(CarbonImmutable::createFromTimestamp(1793000000));
    Http::fake(['acme.brewless.eu/*' => Http::response(edgeOperation(['redirects' => 2]), 202)]);

    Edge::redirectsNow(['/old' => '/new', ['from' => '/docs/*', 'to' => 'https://docs.example.com/', 'status' => 308]]);

    Http::assertSent(static function (Request $request): bool {
        $body = '{"redirects":[{"from":"/old","to":"/new","status":301},{"from":"/docs/*","to":"https://docs.example.com/","status":308}]}';
        $expected = hash_hmac('sha256', "PUT\n/api/runtime/edge/redirects\n1793000000\n".hash('sha256', $body), EDGE_KEY);

        return $request->method() === 'PUT'
            && $request->url() === 'https://acme.brewless.eu/api/runtime/edge/redirects'
            && $request->body() === $body
            && $request->header('X-Brewless-Signature') === [$expected];
    });
});

test('without the edge key nothing is queued or sent, and nothing throws', function (): void {
    config(['brewless.edge_publish.key' => null]);
    Queue::fake();

    Edge::publish('/blog/hello');
    Edge::redirects(['/old' => '/new']);

    expect(Edge::configured())->toBeFalse()
        ->and(Edge::publishNow('/blog/hello'))->toBeNull()
        ->and(Edge::redirectsNow([]))->toBeNull();

    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

test('the client itself says the key is missing, and that is not publishing switched off', function (): void {
    config(['brewless.edge_publish.key' => '']);

    try {
        resolve(EdgeClient::class)->publish(['/']);
        $this->fail('No exception.');
    } catch (EdgeUnavailable $exception) {
        expect($exception->switchedOff)->toBeFalse()->and($exception->getMessage())->toContain('BREWLESS_EDGE_KEY');
    }

    Http::assertNothingSent();
});

test('paths go in queued jobs of at most 100', function (): void {
    Queue::fake();

    Edge::publish(array_map(static fn (int $i): string => '/post/'.$i, range(1, 250)), 'import');

    Queue::assertPushed(PublishToEdge::class, 3);
    $sizes = Queue::pushed(PublishToEdge::class)->map(static fn (PublishToEdge $job): int => count($job->paths))->all();

    expect($sizes)->toBe([100, 100, 50])
        ->and(Queue::pushed(PublishToEdge::class)->first()->reason)->toBe('import')
        ->and(Queue::pushed(PublishToEdge::class)->first()->paths[0])->toBe('/post/1');
});

test('a path is sent once, without its query, and https', function (): void {
    expect(EdgeService::paths([
        '/blog/hello?utm_source=x',
        '/blog/hello',
        'https://Shop.example/sitemap.xml?page=2#top',
        'http://shop.example/feed',
        null,
        '  ',
        'blog',
        '/search#results',
    ]))->toBe(['/blog/hello', 'https://shop.example/sitemap.xml', 'https://shop.example/feed', '/blog', '/search'])
        ->and(EdgeService::paths('https://shop.example'))->toBe(['https://shop.example/']);
});

test('something that is not a path is refused before anything is queued', function (string $path): void {
    Queue::fake();

    expect(fn () => Edge::publish(['/fine', $path]))->toThrow(EdgeException::class);

    Queue::assertNothingPushed();
})->with(['ftp://shop.example/file', '//shop.example/page', 'https://']);

test('a long reason is cut to what Brewless keeps', function (): void {
    expect(EdgeService::reason(str_repeat('a', 150)))->toHaveLength(100)
        ->and(EdgeService::reason('  '))->toBeNull();
});

test('the job is queued only once the transaction around the save has committed', function (): void {
    config(['queue.default' => 'database', 'queue.connections.database.connection' => 'testing']);

    DB::transaction(function (): void {
        Edge::publish('/blog/hello');
        Edge::redirects(['/old' => '/new']);

        expect(DB::table('jobs')->count())->toBe(0);
    });

    expect(DB::table('jobs')->count())->toBe(2);
});

test('a job that was rolled back with its transaction is never queued', function (): void {
    config(['queue.default' => 'database', 'queue.connections.database.connection' => 'testing']);

    try {
        DB::transaction(function (): void {
            Edge::publish('/blog/hello');

            throw new RuntimeException('the save failed');
        });
    } catch (RuntimeException) {
    }

    expect(DB::table('jobs')->count())->toBe(0);
});

test('the job sends its paths', function (): void {
    Http::fake(['acme.brewless.eu/*' => Http::response(edgeOperation(), 202)]);

    runJob(new PublishToEdge(['/blog/hello'], 'entry.saved'))->assertNotFailed();

    Http::assertSent(static fn (Request $request): bool => $request->data() === ['paths' => ['/blog/hello'], 'reason' => 'entry.saved']);
});

test('the job tries again later when Brewless is away or busy', function (Closure $answer): void {
    Sleep::fake();
    Http::fake(['acme.brewless.eu/*' => $answer]);

    runJob(new PublishToEdge(['/blog/hello']))->assertReleased(delay: 10)->assertNotFailed();
    runJob(new PublishToEdge(['/blog/hello']), attempt: 3)->assertReleased(delay: 300);
})->with([
    '503' => fn () => static fn () => Http::response(['message' => 'down'], 503),
    '429' => fn () => static fn () => Http::response(['message' => 'slow down'], 429),
    'no connection' => fn () => static fn () => throw new ConnectionException('refused'),
]);

test('on its last try the job fails with the reason', function (): void {
    Sleep::fake();
    Http::fake(['acme.brewless.eu/*' => Http::response([], 503)]);

    expect(fn () => runJob(new PublishToEdge(['/blog/hello']), attempt: 5))->toThrow(EdgeUnreachable::class);
});

test('a refusal fails the job without trying again, with a warning that holds no key', function (int $status, array $answer): void {
    Log::spy();
    Http::fake(['acme.brewless.eu/*' => Http::response($answer, $status)]);

    runJob(new PublishToEdge(['/blog/hello']))->assertFailed()->assertNotReleased();

    Http::assertSentCount(1);
    Log::shouldHaveReceived('warning')->once()->withArgs(static fn (string $message, array $context): bool => (str_contains($message, '('.$status.')') || str_contains($message, 'switched off'))
        && ! str_contains($message.json_encode($context), EDGE_KEY)
        && $context === ['paths' => 1, 'first_path' => '/blog/hello']);
})->with([
    'switched off' => [403, ['message' => 'Publishing to the edge is off for this environment.']],
    'invalid' => [422, ['message' => 'The paths.0 field is invalid.', 'errors' => ['paths.0' => ['Not a hostname of this environment.']]]],
    'signature' => [401, ['message' => 'Refused.']],
    'blocked' => [423, ['message' => 'Blocked.']],
]);

test('the synchronous variants say what kind of no it was', function (): void {
    Http::fake(['acme.brewless.eu/*' => Http::sequence()
        ->push(['message' => 'Off.'], 403)
        ->push(['message' => 'Invalid.', 'errors' => ['paths.0' => ['No query strings.']]], 422)]);

    expect(fn () => Edge::publishNow('/a'))->toThrow(fn (EdgeUnavailable $exception) => expect($exception->switchedOff)->toBeTrue()->and($exception->getMessage())->toContain('Off.'));
    expect(fn () => Edge::publishNow('/a'))->toThrow(fn (EdgeRefused $exception) => expect($exception->isInvalid())->toBeTrue()->and($exception->errors)->toBe(['paths.0' => ['No query strings.']]));
});

test('a redirects job sends the rules it was given, also a large set', function (): void {
    Http::fake(['acme.brewless.eu/*' => Http::response(edgeOperation(['redirects' => 10000]), 202)]);
    $rules = array_map(static fn (int $i): array => ['from' => '/old/page-'.$i, 'to' => '/new/page-'.$i, 'status' => 301], range(1, 10000));
    $job = new PublishRedirects($rules);

    // A message at Scaleway Queues holds at most 256 KB.
    expect(strlen(serialize($job)))->toBeLessThan(256 * 1024)
        ->and($job->rules())->toBe($rules);

    runJob($job)->assertNotFailed();

    Http::assertSent(static fn (Request $request): bool => count($request->data()['redirects']) === 10000);
});

test('a redirects job tries again later and fails on a refusal', function (): void {
    Sleep::fake();
    Log::spy();
    Http::fake(['acme.brewless.eu/*' => Http::sequence()->push([], 503)->push([], 503)->push([], 503)->push([], 503)->push(['message' => 'Too many.'], 422)]);

    runJob(new PublishRedirects([]))->assertReleased(delay: 10);
    runJob(new PublishRedirects([]))->assertFailed();

    Log::shouldHaveReceived('warning')->once()->withArgs(static fn (string $message, array $context): bool => $context === ['redirects' => 0]);
});

test('redirects are taken in short and in full form', function (): void {
    Queue::fake();

    Edge::redirects(['/old' => '/new', ['from' => '/docs/*', 'to' => 'https://docs.example.com/', 'status' => '308'], ['from' => '/tmp', 'to' => '/here', 'status' => 302]]);

    Queue::assertPushed(PublishRedirects::class, static fn (PublishRedirects $job): bool => $job->rules() === [
        ['from' => '/old', 'to' => '/new', 'status' => 301],
        ['from' => '/docs/*', 'to' => 'https://docs.example.com/', 'status' => 308],
        ['from' => '/tmp', 'to' => '/here', 'status' => 302],
    ]);
});

test('an empty set of redirects is sent, to remove them all', function (): void {
    Queue::fake();

    Edge::redirects([]);

    Queue::assertPushed(PublishRedirects::class, static fn (PublishRedirects $job): bool => $job->rules() === []);
});

test('a redirect brewless would never take is refused before anything is queued', function (array $rules, string $message): void {
    Queue::fake();

    expect(fn () => Edge::redirects($rules))->toThrow(EdgeException::class, $message);

    Queue::assertNothingPushed();
})->with([
    'from without slash' => [['old' => '/new'], '`from`'],
    'to over http' => [['/old' => 'http://elsewhere.example/'], '`to`'],
    'to protocol-relative' => [['/old' => '//elsewhere.example/'], '`to`'],
    'status' => [[['from' => '/old', 'to' => '/new', 'status' => 303]], '`status`'],
    'no to' => [[['from' => '/old']], '`to`'],
    'neither form' => [['/old'], "'/old' => '/new'"],
    'position named' => [['/a' => '/b', '/c' => 'nope'], 'at position 2'],
]);

test('more than 10,000 redirects are refused', function (): void {
    $rules = array_fill_keys(array_map(static fn (int $i): string => '/'.$i, range(1, 10001)), '/');

    expect(fn () => Edge::redirects($rules))->toThrow(EdgeException::class, 'at most 10000');
});

test('redirects are read from a CSV file', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'redirects');
    file_put_contents($file, "\u{FEFF}from,to,status\n/old,/new\n\n# moved for good\n/docs/*,https://docs.example.com/,308\n\"/with,comma\",/plain, 302 \n");

    try {
        expect(RedirectsCsv::read($file))->toBe([
            ['from' => '/old', 'to' => '/new', 'status' => 301],
            ['from' => '/docs/*', 'to' => 'https://docs.example.com/', 'status' => 308],
            ['from' => '/with,comma', 'to' => '/plain', 'status' => 302],
        ]);
    } finally {
        unlink($file);
    }
});

test('a broken line stops the whole file, naming the line', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'redirects');
    file_put_contents($file, "/old,/new\n/fine,/also-fine\n/broken\n");

    try {
        expect(fn () => RedirectsCsv::read($file))->toThrow(EdgeException::class, 'on line 3 of '.basename($file));
    } finally {
        unlink($file);
    }

    expect(fn () => RedirectsCsv::read('/nowhere/redirects.csv'))->toThrow(EdgeException::class, 'does not exist');
});

test('the fake keeps what was published and asserts it', function (): void {
    $fake = Edge::fake();

    Edge::publish(['/blog/hello?x=1', '/blog'], 'entry.saved');
    resolve(EdgeApi::class)->publish('https://shop.example/sitemap.xml');

    expect($fake)->toBeInstanceOf(FakeEdge::class)
        ->and(Edge::publishNow('/now'))->toBe('fake-operation-3');

    $fake->assertPublished('/blog/hello');
    $fake->assertPublished(['/blog', 'https://shop.example/sitemap.xml', '/now']);
    $fake->assertPublished(static fn (array $paths, ?string $reason): bool => $reason === 'entry.saved' && in_array('/blog', $paths, true));
    $fake->assertNotPublished('/elsewhere');

    expect(fn () => $fake->assertPublished('/elsewhere'))->toThrow(AssertionFailedError::class)
        ->and(fn () => $fake->assertNothingPublished())->toThrow(AssertionFailedError::class)
        ->and(fn () => $fake->assertPublished(static fn (): bool => false))->toThrow(AssertionFailedError::class);

    Http::assertNothingSent();
});

test('the fake asserts nothing published and the redirects sent', function (): void {
    $fake = Edge::fake();

    $fake->assertNothingPublished();
    $fake->assertNoRedirects();
    expect(fn () => $fake->assertRedirects([]))->toThrow(AssertionFailedError::class);

    Edge::redirects(['/old' => '/new']);

    $fake->assertRedirects([['from' => '/old', 'to' => '/new', 'status' => 301]]);
    $fake->assertRedirects(['/old' => '/new']);
    $fake->assertRedirects(static fn (array $rules): bool => $rules[0]['to'] === '/new');

    expect(fn () => $fake->assertRedirects(['/old' => '/other']))->toThrow(AssertionFailedError::class)
        ->and(fn () => $fake->assertNoRedirects())->toThrow(AssertionFailedError::class)
        ->and(fn () => Edge::redirects(['old' => '/new']))->toThrow(EdgeException::class);
});

/**
 * @return array{data: array<string, mixed>}
 */
function edgeStatusAnswer(array $changes = []): array
{
    return ['data' => [...[
        'publish' => true,
        'keep_pages' => true,
        'search' => false,
        'redirects' => 12,
        'waiting' => 1,
        'last' => ['at' => '2026-11-30T18:00:00+00:00', 'status' => 'succeeded', 'published' => 3, 'removed' => 1, 'not_kept' => 0, 'failed' => 0],
        'recent' => [
            ['path' => '/blog/new', 'outcome' => null, 'reason' => 'post.saved', 'at' => '2026-11-30T18:01:00+00:00'],
            ['path' => '/blog/old', 'outcome' => 'removed', 'reason' => 'post.saved', 'at' => '2026-11-30T18:00:00+00:00'],
        ],
    ], ...$changes]];
}

test('the status is a signed GET over an empty body', function (): void {
    Carbon::setTestNow(CarbonImmutable::createFromTimestamp(1793000000));
    Http::fake(['acme.brewless.eu/*' => Http::response(edgeStatusAnswer())]);

    Edge::status();

    Http::assertSent(static function (Request $request): bool {
        $expected = hash_hmac('sha256', "GET\n/api/runtime/edge/status\n1793000000\n".hash('sha256', ''), EDGE_KEY);

        return $request->method() === 'GET'
            && $request->url() === 'https://acme.brewless.eu/api/runtime/edge/status'
            && $request->body() === ''
            && $request->header('Accept') === ['application/json']
            && $request->header('X-Brewless-Environment') === [EDGE_ENVIRONMENT]
            && $request->header('X-Brewless-Timestamp') === ['1793000000']
            && $request->header('X-Brewless-Signature') === [$expected]
            && ! str_contains(json_encode($request->headers()), EDGE_KEY);
    });
});

test('the status is read into objects', function (): void {
    Http::fake(['acme.brewless.eu/*' => Http::response(edgeStatusAnswer())]);

    $status = Edge::status();

    expect($status)->toBeInstanceOf(EdgeStatus::class)
        ->and($status->publish)->toBeTrue()
        ->and($status->keepPages)->toBeTrue()
        ->and($status->search)->toBeFalse()
        ->and($status->redirects)->toBe(12)
        ->and($status->waiting)->toBe(1)
        ->and($status->last)->toBeInstanceOf(EdgeLastPublish::class)
        ->and($status->last->at?->toIso8601String())->toBe('2026-11-30T18:00:00+00:00')
        ->and($status->last->status)->toBe(EdgeLastPublish::SUCCEEDED)
        ->and($status->last->isRunning())->toBeFalse()
        ->and([$status->last->published, $status->last->removed, $status->last->notKept, $status->last->failed])->toBe([3, 1, 0, 0])
        ->and($status->recent)->toHaveCount(2)
        ->and($status->recent[0])->toBeInstanceOf(EdgePublication::class)
        ->and($status->recent[0]->path)->toBe('/blog/new')
        ->and($status->recent[0]->isWaiting())->toBeTrue()
        ->and($status->recent[0]->reason)->toBe('post.saved')
        ->and($status->recent[1]->outcome)->toBe(EdgePublication::REMOVED)
        ->and($status->toArray())->toBe(edgeStatusAnswer()['data']);
});

test('an environment that never published has no last publish', function (): void {
    Http::fake(['acme.brewless.eu/*' => Http::response(edgeStatusAnswer(['publish' => false, 'last' => null, 'recent' => [], 'redirects' => 0]))]);

    $status = Edge::status();

    expect($status->publish)->toBeFalse()
        ->and($status->last)->toBeNull()
        ->and($status->recent)->toBe([]);
});

test('without the edge key the status is null and nothing is sent', function (): void {
    config(['brewless.edge_publish.key' => null]);

    expect(Edge::status())->toBeNull();

    Http::assertNothingSent();
});

test('the status is kept for 30 seconds per environment, as an array', function (): void {
    Carbon::setTestNow(CarbonImmutable::createFromTimestamp(1793000000));
    Http::fake(['acme.brewless.eu/*' => Http::sequence()
        ->push(edgeStatusAnswer(['redirects' => 1]))
        ->push(edgeStatusAnswer(['redirects' => 2]))
        ->push(edgeStatusAnswer(['redirects' => 3]))]);

    expect(Edge::status()->redirects)->toBe(1)
        ->and(Edge::status()->redirects)->toBe(1)
        ->and(Cache::get('brewless:edge-status:'.EDGE_ENVIRONMENT))->toBeArray();

    Http::assertSentCount(1);

    Carbon::setTestNow(CarbonImmutable::createFromTimestamp(1793000031));

    expect(Edge::status()->redirects)->toBe(2);

    config(['brewless.edge_publish.environment' => '01k9otherenvironment0000001']);

    expect(resolve(EdgeApi::class)->status()->redirects)->toBe(3);

    Http::assertSentCount(3);
});

test('a status Brewless refuses throws, and nothing is kept', function (int $status, string $exception): void {
    Sleep::fake();
    Http::fake(['acme.brewless.eu/*' => Http::response(['message' => 'No.'], $status)]);

    expect(fn () => Edge::status())->toThrow($exception);
    expect(Cache::has('brewless:edge-status:'.EDGE_ENVIRONMENT))->toBeFalse();
})->with([
    'signature' => [401, EdgeRefused::class],
    'switched off' => [403, EdgeUnavailable::class],
    'throttled' => [429, EdgeUnreachable::class],
    'down' => [503, EdgeUnreachable::class],
]);

test('Brewless busy is asked again before the status gives up', function (): void {
    Sleep::fake();
    Http::fake(['acme.brewless.eu/*' => Http::sequence()->push([], 503)->push([], 429)->push(edgeStatusAnswer())]);

    expect(Edge::status()->redirects)->toBe(12);

    Http::assertSentCount(3);
});

test('an answer without the status is not taken', function (): void {
    Http::fake(['acme.brewless.eu/*' => Http::response(['data' => ['redirects' => 1]])]);

    expect(fn () => Edge::status())->toThrow(EdgeException::class, 'without');
});

test('the fake gives the status it was told', function (): void {
    $fake = Edge::fake();

    expect(Edge::status())->toBeInstanceOf(EdgeStatus::class)
        ->and(Edge::status()->publish)->toBeTrue()
        ->and(Edge::status()->last)->toBeNull();

    $fake->withStatus(edgeStatusAnswer(['waiting' => 4])['data']);

    expect(Edge::status()->waiting)->toBe(4)
        ->and($fake->withStatus(new EdgeStatus(false, false, false, 0, 0, null, []))->status()->publish)->toBeFalse();

    Http::assertNothingSent();
});
