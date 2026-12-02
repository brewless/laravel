<?php

declare(strict_types=1);

use Brewless\Laravel\BrewlessServiceProvider;
use Brewless\Laravel\Ops\Heartbeat;
use Brewless\Laravel\Ops\ReleaseFailed;
use Brewless\Laravel\Tests\TestCase;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Tinker\TinkerServiceProvider;

uses(TestCase::class);

/**
 * A failed job as the queue leaves it behind.
 */
function failedJob(string $name): string
{
    $uuid = (string) Str::uuid();

    DB::table('failed_jobs')->insert([
        'uuid' => $uuid,
        'connection' => 'database',
        'queue' => 'default',
        'payload' => json_encode(['uuid' => $uuid, 'displayName' => $name, 'job' => 'Illuminate\Queue\CallQueuedHandler@call', 'data' => ['password' => 'do-not-show'], 'attempts' => 0]),
        'exception' => 'RuntimeException: card 4111 was declined',
        'failed_at' => now(),
    ]);

    return $uuid;
}

test('without the secret none of the routes exist', function (string $method, string $path): void {
    $this->json($method, $path)->assertNotFound();
    $this->json($method, $path, [], ['X-Brewless-Ops' => 'wrong'])->assertNotFound();
})->with([
    ['POST', '/_ops/migrate'],
    ['POST', '/_ops/schedule'],
    ['POST', '/_ops/queue'],
    ['POST', '/_ops/queue/retry'],
    ['POST', '/_ops/command'],
    ['GET', '/_ops/status'],
    ['POST', '/'],
]);

test('a request with the secret may run longer than the 30 seconds php gives a web request, one without it may not', function (): void {
    $limit = ini_get('max_execution_time');

    try {
        ini_set('max_execution_time', '30');
        $this->postJson('/_ops/command', ['command' => 'nothing'])->assertNotFound();
        expect(ini_get('max_execution_time'))->toBe('30');

        $this->postJson('/_ops/command', ['command' => 'about'], $this->ops())->assertOk();
        expect(ini_get('max_execution_time'))->toBe('900');

        // A longer limit, or none, is never shortened.
        ini_set('max_execution_time', '1200');
        $this->postJson('/_ops/command', ['command' => 'about'], $this->ops())->assertOk();
        expect(ini_get('max_execution_time'))->toBe('1200');
    } finally {
        ini_set('max_execution_time', (string) $limit);
    }
});

test('a container that was given no secret has no ops routes at all', function (): void {
    config(['brewless.ops.secret' => null]);

    $this->postJson('/_ops/migrate', [], ['X-Brewless-Ops' => ''])->assertNotFound();
    $this->postJson('/', ['secret' => '', 'task' => 'tick'])->assertNotFound();
});

test('a release runs the release commands and answers with what they printed', function (): void {
    $this->postJson('/_ops/migrate', [], $this->ops())
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonStructure(['migrate', 'seconds']);
});

test('a release command that fails answers 500 naming the command, so the release does not go live', function (): void {
    Exceptions::fake();
    config(['brewless.ops.release_commands' => ['migrate --force', 'this:does-not-exist']]);

    $this->postJson('/_ops/migrate', [], $this->ops())
        ->assertStatus(500)
        ->assertExactJson(['ok' => false, 'error' => 'Release command "this:does-not-exist" failed.']);

    // Why it failed is the application's own error, which may quote data: it goes to the log.
    Exceptions::assertReported(fn (ReleaseFailed $exception): bool => str_contains((string) $exception->getPrevious()?->getMessage(), 'this:does-not-exist'));
});

test('a release command that ends with an exit code says what it printed, so the deploy shows why (BL-421)', function (): void {
    Exceptions::fake();
    // A closure command cannot end with an exit code of its own, so a command class.
    Artisan::registerCommand(new class extends Command
    {
        protected $signature = 'shop:refuse';

        public function handle(): int
        {
            $this->components->error('Give either --from=<file> or --clear.');

            return self::FAILURE;
        }
    });
    $this->postJson('/_ops/migrate', ['commands' => ['shop:refuse']], $this->ops())
        ->assertStatus(500)
        ->assertJsonPath('error', 'Release command "shop:refuse" ended with exit code 1. It said: ERROR Give either --from=<file> or --clear.');
});

test('an operation that breaks answers 500 without the reason, which is reported instead', function (): void {
    Exceptions::fake();
    config(['brewless.ops.heartbeat_store' => 'a-store-that-does-not-exist']);

    $this->postJson('/_ops/schedule', [], $this->ops())
        ->assertStatus(500)
        ->assertExactJson(['ok' => false]);

    Exceptions::assertReported(InvalidArgumentException::class);
});

test('a tick plans and works, and leaves a sign of life outside the database', function (): void {
    $this->postJson('/', ['secret' => TestCase::OPS_SECRET, 'task' => 'tick'])
        ->assertOk()
        ->assertJsonStructure(['schedule' => ['output', 'seconds'], 'queue' => ['output', 'seconds']]);

    expect(Heartbeat::last(Heartbeat::SCHEDULE))->not->toBeNull()
        ->and(Heartbeat::last(Heartbeat::QUEUE))->not->toBeNull();

    $this->postJson('/', ['secret' => TestCase::OPS_SECRET, 'task' => 'something-else'])->assertUnprocessable();
});

test('the status says how the schedule and the queue are doing, and which jobs failed but not why', function (): void {
    $uuid = failedJob('App\Jobs\ChargeCard');
    DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => now()->timestamp, 'created_at' => now()->timestamp]);

    $response = $this->getJson('/_ops/status', $this->ops())
        ->assertOk()
        ->assertJsonPath('release', 'registry.example/shop:abc123')
        ->assertJsonPath('jobs_waiting', 1)
        ->assertJsonPath('jobs_failed', 1)
        ->assertJsonPath('failed.0.id', $uuid)
        ->assertJsonPath('failed.0.name', 'App\Jobs\ChargeCard')
        ->assertJsonPath('schedule_heartbeat', null)
        ->assertJsonPath('edge_secrets', 1);

    expect($response->getContent())->not->toContain('4111')->not->toContain('do-not-show');
});

test('failed jobs go back on the queue', function (): void {
    failedJob('App\Jobs\ChargeCard');
    failedJob('App\Jobs\SendReceipt');

    $this->postJson('/_ops/queue/retry', [], $this->ops())->assertOk()->assertJsonPath('retried', 2);

    expect(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(2);
});

test('one command runs and answers with its output and exit code', function (): void {
    Artisan::command('shop:greet {name}', function (string $name): int {
        $this->line('Hello '.$name);

        return 3;
    });

    $this->postJson('/_ops/command', ['command' => 'shop:greet Ada'], $this->ops())
        ->assertOk()
        ->assertJsonPath('exit_code', 3)
        ->assertJsonPath('refused', false)
        ->assertJsonPath('output', "Hello Ada\n");
});

test('a command that never ends, is unknown or is not one line does not run', function (): void {
    $this->postJson('/_ops/command', ['command' => 'queue:work --daemon'], $this->ops())->assertOk()->assertJsonPath('refused', true);
    $this->postJson('/_ops/command', ['command' => 'nope:nothing'], $this->ops())->assertOk()->assertJsonPath('exit_code', 1)->assertJsonPath('refused', false);
    $this->postJson('/_ops/command', ['command' => "about\nmigrate:fresh"], $this->ops())->assertUnprocessable();
    $this->postJson('/_ops/command', [], $this->ops())->assertUnprocessable();
});

test('tinker runs the code it is given and ends, an interactive tinker is refused with what to do instead', function (): void {
    // An application has tinker from laravel/tinker; the test application gets it here.
    $this->app->register(TinkerServiceProvider::class);
    // Tinker reads the class map from the application's vendor directory; the test application keeps it in the package's.
    putenv('COMPOSER_VENDOR_DIR='.dirname(__DIR__, 2).'/vendor');

    $this->postJson('/_ops/command', ['command' => 'tinker --execute="echo config(\'app.name\').\'-\'.(6 * 7);"'], $this->ops())
        ->assertOk()
        ->assertJsonPath('refused', false)
        ->assertJsonPath('exit_code', 0)
        ->assertSee('Laravel-42');

    // The value of the last expression is printed, as at tinker's prompt.
    $this->postJson('/_ops/command', ['command' => 'tinker --execute="$order = [\'paid\' => false]; 6 * 7"'], $this->ops())
        ->assertOk()
        ->assertJsonPath('exit_code', 0)
        ->assertJsonPath('output', "= 42\n");

    $this->postJson('/_ops/command', ['command' => 'tinker --execute="throw new RuntimeException(\'out of coffee\');"'], $this->ops())
        ->assertOk()
        ->assertJsonPath('exit_code', 1)
        ->assertSee('out of coffee');

    foreach (['tinker', 'tinker --execute', 'tinker --execute=', 'tinker app.php', 'brewless:tinker', 'brewless:tinker --execute='] as $interactive) {
        $this->postJson('/_ops/command', ['command' => $interactive], $this->ops())
            ->assertOk()
            ->assertJsonPath('refused', true)
            ->assertSee('brewless tinker');
    }

    putenv('COMPOSER_VENDOR_DIR');
});

test('an address that keeps guessing gets the same 404, and the guesses are counted', function (): void {
    Log::spy();

    foreach (range(1, 12) as $guess) {
        $this->getJson('/_ops/status', ['X-Brewless-Ops' => 'guess-'.$guess])->assertNotFound();
    }

    expect(RateLimiter::attempts('brewless-ops-secret:127.0.0.1'))->toBe(12);

    // Said once, when the address reaches the limit; never what it sent.
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'brewless: an address keeps giving a wrong ops secret'
        && $context === ['ip' => '127.0.0.1'])->once();
});

test('the right secret always passes, also from an address that guessed wrong too often', function (): void {
    // Behind the provider's front end many callers may share one address. Someone
    // guessing there must not shut Brewless out of its own release, tick or queue.
    foreach (range(1, 15) as $guess) {
        $this->getJson('/_ops/status', ['X-Brewless-Ops' => 'guess-'.$guess])->assertNotFound();
    }

    $this->getJson('/_ops/status', $this->ops())->assertOk();
    $this->postJson('/', ['secret' => TestCase::OPS_SECRET, 'task' => 'tick'])->assertOk();
    $this->postJson('/_ops/migrate', [], $this->ops())->assertOk();

    // A right secret is not counted as a guess.
    expect(RateLimiter::attempts('brewless-ops-secret:127.0.0.1'))->toBe(15);

    // And a wrong one still gets nothing.
    $this->getJson('/_ops/status', ['X-Brewless-Ops' => 'guess-16'])->assertNotFound();
});

test('on a database without tables yet, the right secret still runs the release commands that make them', function (): void {
    // The cache lives in the database, and its table is one of those the release makes.
    config(['cache.default' => 'database']);
    Schema::dropIfExists('cache');

    $this->getJson('/_ops/status', ['X-Brewless-Ops' => 'wrong'])->assertNotFound();
    $this->postJson('/_ops/migrate', [], $this->ops())->assertOk()->assertJsonPath('ok', true);
});

test('a command that throws data away does not run over http', function (): void {
    foreach (['db:wipe --force', 'migrate:fresh --force', 'migrate:reset', 'migrate:rollback --step=1'] as $destructive) {
        $this->postJson('/_ops/command', ['command' => $destructive], $this->ops())
            ->assertOk()
            ->assertJsonPath('refused', true)
            ->assertJsonPath('exit_code', 1)
            ->assertSee('throws data away');
    }

    config(['brewless.ops.destructive' => ['shop:purge']]);

    $this->postJson('/_ops/command', ['command' => 'shop:purge'], $this->ops())->assertJsonPath('refused', true);
});

test('a job that is due is worked in the tick, one that is not due does not start a worker', function (): void {
    dispatch(function (): void {
        Cache::put('ran-too-early', true);
    })->delay(now()->addMinutes(10));

    $this->postJson('/', ['secret' => TestCase::OPS_SECRET, 'task' => 'tick'])->assertOk()->assertJsonPath('queue.output', '');

    expect(Cache::get('ran-too-early'))->toBeNull();

    $this->travel(11)->minutes();
    $this->postJson('/', ['secret' => TestCase::OPS_SECRET, 'task' => 'tick'])->assertOk();

    expect(Cache::get('ran-too-early'))->toBeTrue();
});

test('an application names only the settings it changes', function (): void {
    config(['brewless.ops' => ['release_commands' => ['migrate --force', 'shop:warm']]]);

    (new BrewlessServiceProvider($this->app))->register();

    expect(config('brewless.ops.release_commands'))->toBe(['migrate --force', 'shop:warm'])
        ->and(config('brewless.ops.secret_header'))->toBe('X-Brewless-Ops')
        ->and(config('brewless.ops.never_ending'))->toContain('tinker')
        ->and(config('brewless.edge.host_header'))->toBe('Cdn-Host');
});

test('release commands sent along run instead of the application\'s own, and are named in the answer', function (): void {
    config(['brewless.ops.release_commands' => ['this:does-not-exist']]);

    $this->postJson('/_ops/migrate', ['commands' => ['migrate --force', 'about']], $this->ops())
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonStructure(['commands' => ['migrate --force', 'about'], 'seconds']);
});

test('a release command sent along that fails, never ends or throws data away stops the release', function (array $commands): void {
    $this->postJson('/_ops/migrate', ['commands' => $commands], $this->ops())
        ->assertStatus(500)
        ->assertJsonPath('ok', false);
})->with([
    'unknown' => [['this:does-not-exist']],
    'never ends' => [['migrate --force', 'queue:work']],
    'throws data away' => [['migrate:fresh']],
]);

test('release commands that are not a list of single lines are refused', function (mixed $commands): void {
    $this->postJson('/_ops/migrate', ['commands' => $commands], $this->ops())->assertUnprocessable();
})->with([
    'not a list' => ['migrate --force'],
    'two lines' => [["migrate --force\nabout"]],
]);

test('an empty list of release commands runs nothing, and the release goes on', function (): void {
    $this->postJson('/_ops/migrate', ['commands' => []], $this->ops())
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('commands', []);
});

test('a tick works only the queues it names, the first first', function (): void {
    dispatch(function (): void {
        Cache::put('ran-on-other', true);
    })->onQueue('other');

    // Only a job on another queue is due: no worker starts, and it stays.
    $this->postJson('/', ['secret' => TestCase::OPS_SECRET, 'task' => 'queue', 'queues' => ['mail', 'default']])
        ->assertOk()
        ->assertJsonPath('output', '');

    expect(Cache::get('ran-on-other'))->toBeNull();

    $this->postJson('/', ['secret' => TestCase::OPS_SECRET, 'task' => 'tick', 'queues' => ['mail', 'other']])->assertOk();

    expect(Cache::get('ran-on-other'))->toBeTrue();

    $this->postJson('/', ['secret' => TestCase::OPS_SECRET, 'task' => 'tick', 'queues' => 'mail'])->assertUnprocessable();
    $this->postJson('/', ['secret' => TestCase::OPS_SECRET, 'task' => 'queue', 'queues' => ['bad name']])->assertUnprocessable();
});

test('the status says how many edge secrets the container holds, never which', function (): void {
    config(['brewless.edge.previous_secret' => 'the-one-before']);

    $response = $this->getJson('/_ops/status', $this->ops())->assertOk()->assertJsonPath('edge_secrets', 2);

    expect($response->getContent())->not->toContain('the-one-before')->not->toContain(TestCase::EDGE_SECRET);
});
