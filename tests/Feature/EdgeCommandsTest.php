<?php

declare(strict_types=1);

use Brewless\Laravel\Tests\TestCase;
use Illuminate\Console\Application as ConsoleApplication;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

uses(TestCase::class);

beforeEach(function (): void {
    config([
        'brewless.edge_publish.url' => 'https://acme.brewless.eu',
        'brewless.edge_publish.environment' => '01k9edgeenvironment00000001',
        'brewless.edge_publish.key' => 'edge-key-for-command-tests',
    ]);

    Http::preventStrayRequests();
});

test('brewless:publish publishes now and prints the operation', function (): void {
    Http::fake(['acme.brewless.eu/*' => Http::response(['data' => ['operation' => '01k9op', 'status' => 'pending', 'paths' => 2]], 202)]);

    $this->artisan('brewless:publish', ['paths' => ['/blog/hello', '/blog?page=2'], '--reason' => 'by hand'])
        ->expectsOutputToContain('Brewless publishes 2 paths to the edge: operation 01k9op.')
        ->assertExitCode(0);

    Http::assertSent(static fn (Request $request): bool => $request->data() === ['paths' => ['/blog/hello', '/blog'], 'reason' => 'by hand']);
});

test('brewless:publish says so and fails when publishing is switched off', function (): void {
    Http::fake(['acme.brewless.eu/*' => Http::response(['message' => 'Publishing is off.'], 403)]);

    $this->artisan('brewless:publish', ['paths' => ['/']])
        ->expectsOutputToContain('switched off for this environment')
        ->assertExitCode(1);
});

test('brewless:publish fails when Brewless cannot be reached', function (): void {
    Sleep::fake();
    Http::fake(['acme.brewless.eu/*' => Http::response([], 502)]);

    $this->artisan('brewless:publish', ['paths' => ['/']])
        ->expectsOutputToContain('could not be reached')
        ->assertExitCode(1);
});

test('brewless:publish without the edge key says so, sends nothing and ends well', function (): void {
    config(['brewless.edge_publish.key' => null]);

    $this->artisan('brewless:publish', ['paths' => ['/']])
        ->expectsOutputToContain('no edge key (BREWLESS_EDGE_KEY)')
        ->assertExitCode(0);

    Http::assertNothingSent();
});

test('brewless:publish refuses something that is not a path', function (): void {
    $this->artisan('brewless:publish', ['paths' => ['ftp://shop.example/x']])->assertExitCode(1);

    Http::assertNothingSent();
});

test('brewless:redirects sends the file relative to the base path', function (): void {
    file_put_contents(base_path('redirects-edge-test.csv'), "from,to,status\n/old,/new\n/docs/*,https://docs.example.com/,308\n");
    Http::fake(['acme.brewless.eu/*' => Http::response(['data' => ['operation' => '01k9redirects', 'status' => 'pending', 'redirects' => 2]], 202)]);

    try {
        $this->artisan('brewless:redirects', ['--from' => 'redirects-edge-test.csv'])
            ->expectsOutputToContain('with 2 rules: operation 01k9redirects.')
            ->assertExitCode(0);
    } finally {
        unlink(base_path('redirects-edge-test.csv'));
    }

    Http::assertSent(static fn (Request $request): bool => $request->method() === 'PUT' && $request->data() === ['redirects' => [
        ['from' => '/old', 'to' => '/new', 'status' => 301],
        ['from' => '/docs/*', 'to' => 'https://docs.example.com/', 'status' => 308],
    ]]);
});

test('brewless:redirects --clear removes every redirect', function (): void {
    Http::fake(['acme.brewless.eu/*' => Http::response(['data' => ['operation' => '01k9clear', 'status' => 'pending', 'redirects' => 0]], 202)]);

    $this->artisan('brewless:redirects', ['--clear' => true])
        ->expectsOutputToContain('removes every redirect at the edge: operation 01k9clear.')
        ->assertExitCode(0);

    Http::assertSent(static fn (Request $request): bool => $request->data() === ['redirects' => []]);
});

test('brewless:redirects wants either a file or --clear', function (array $options): void {
    $this->artisan('brewless:redirects', $options)
        ->expectsOutputToContain('Give either --from=<file> or --clear.')
        ->assertExitCode(1);
})->with([
    'neither' => [[]],
    'both' => [['--from' => 'redirects.csv', '--clear' => true]],
]);

test('brewless:redirects checks the file also without the edge key, and then sends nothing', function (): void {
    config(['brewless.edge_publish.key' => null]);
    file_put_contents(base_path('redirects-edge-test.csv'), "/old,/new\n/broken,/fine,303\n");

    try {
        $this->artisan('brewless:redirects', ['--from' => 'redirects-edge-test.csv'])
            ->expectsOutputToContain('on line 2')
            ->assertExitCode(1);

        file_put_contents(base_path('redirects-edge-test.csv'), "/old,/new\n");

        $this->artisan('brewless:redirects', ['--from' => 'redirects-edge-test.csv'])
            ->expectsOutputToContain('no edge key')
            ->assertExitCode(0);
    } finally {
        unlink(base_path('redirects-edge-test.csv'));
    }

    $this->artisan('brewless:redirects', ['--from' => 'missing.csv'])->assertExitCode(1);

    Http::assertNothingSent();
});

test('the commands are there when nothing runs in the console, where release commands run', function (): void {
    // Release commands arrive over HTTP, on the ops route, where runningInConsole() is false. A command
    // registered behind it is undefined there, and the release fails (BL-276).
    putenv('APP_RUNNING_IN_CONSOLE=false');

    try {
        ConsoleApplication::forgetBootstrappers();

        $app = $this->createApplication();

        expect($app->runningInConsole())->toBeFalse()
            ->and(array_keys($app->make(Kernel::class)->all()))->toContain('brewless:publish', 'brewless:redirects', 'brewless:mcp');
    } finally {
        putenv('APP_RUNNING_IN_CONSOLE');
    }
});

test('brewless:redirects runs as a release command over the ops route', function (): void {
    Http::fake(['acme.brewless.eu/*' => Http::response(['data' => ['operation' => '01k9clear', 'status' => 'pending', 'redirects' => 0]], 202)]);

    $this->postJson('/_ops/command', ['command' => 'brewless:redirects --clear'], ['X-Brewless-Ops' => TestCase::OPS_SECRET])
        ->assertOk()
        ->assertJsonPath('exit_code', 0);
});
