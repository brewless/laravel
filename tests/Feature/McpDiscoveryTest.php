<?php

declare(strict_types=1);

use Brewless\Laravel\Tests\Mcp\AdminServer;
use Brewless\Laravel\Tests\Mcp\BigServer;
use Brewless\Laravel\Tests\Mcp\BrokenServer;
use Brewless\Laravel\Tests\Mcp\LogsCalls;
use Brewless\Laravel\Tests\Mcp\LongServer;
use Brewless\Laravel\Tests\Mcp\PickyServer;
use Brewless\Laravel\Tests\Mcp\ShopServer;
use Brewless\Laravel\Tests\Mcp\SkilledServer;
use Brewless\Laravel\Tests\TestCase;
use Composer\InstalledVersions;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Sleep;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\McpServiceProvider;

uses(TestCase::class);

const MCP_PUBLIC_KEY = "-----BEGIN PUBLIC KEY-----\nMIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAtestkeyforbrewless\n-----END PUBLIC KEY-----";

beforeEach(function (): void {
    $this->app->register(McpServiceProvider::class);

    config([
        'brewless.edge_publish.url' => 'https://acme.brewless.eu',
        'brewless.edge_publish.environment' => '01k9edgeenvironment00000001',
        'brewless.edge_publish.key' => 'edge-key-for-command-tests',
        'auth.guards.api' => ['driver' => 'passport', 'provider' => 'users'],
        'auth.guards.sanctum' => ['driver' => 'sanctum', 'provider' => null],
    ]);

    Http::preventStrayRequests();
    Http::fake(['acme.brewless.eu/*' => Http::response(['data' => ['operation' => '01k9mcp', 'status' => 'pending']], 202)]);
});

/** Brewless answers with this from now on, in the place of the operation beforeEach() fakes. */
function brewlessAnswers(mixed $response): void
{
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(['acme.brewless.eu/*' => $response]);
}

/**
 * The servers sent to Brewless, decoded with objects kept objects.
 *
 * @return list<stdClass>
 */
function sentMcpServers(): array
{
    $recorded = Http::recorded();

    expect($recorded)->toHaveCount(1);

    return json_decode($recorded[0][0]->body(), false, 512, JSON_THROW_ON_ERROR)->servers;
}

/**
 * @return array<string, stdClass>
 */
function sentMcpServersByPath(): array
{
    $servers = [];

    foreach (sentMcpServers() as $server) {
        $servers[$server->path] = $server;
    }

    return $servers;
}

test('brewless:mcp sends exactly what the server answers for its tool, prompt and resource', function (): void {
    Mcp::web('/mcp', ShopServer::class);

    $this->artisan('brewless:mcp')
        ->expectsOutputToContain('none, 1 tool, 1 prompt, 1 resource')
        ->expectsOutputToContain('Brewless lets the edge answer the discovery of 1 MCP server: operation 01k9mcp.')
        ->assertExitCode(0);

    Http::assertSent(static fn (Request $request): bool => $request->method() === 'PUT'
        && $request->url() === 'https://acme.brewless.eu/api/runtime/edge/mcp'
        && $request->hasHeader('X-Brewless-Signature')
        && $request->header('X-Brewless-Environment') === ['01k9edgeenvironment00000001']
        && str_starts_with($request->body(), '{"servers":[{'
            .'"path":"/mcp",'
            .'"auth":"none",'
            .'"protocol_versions":["2025-11-25","2025-06-18","2025-03-26"],'
            .'"initialize":{"capabilities":{"tools":{"listChanged":false},"resources":{"listChanged":false},"prompts":{"listChanged":false}},"serverInfo":{"name":"Shop","version":"1.2.0"},"instructions":"Search the shop and greet its customers."},'
            .'"results":{'
            .'"tools/list":{"tools":[{"name":"search-products","title":"Search Products","description":"Search the products by keyword.","inputSchema":{"properties":{"q":{"description":"Keywords","type":"string"}},"type":"object","required":["q"]},"annotations":{"title":"Search Products"}}]},'
            .'"prompts/list":{"prompts":[{"name":"greeting","title":"Greeting","description":"Greets a customer by name.","arguments":[{"name":"name","description":"Who to greet","required":true}]}]},'
            .'"resources/list":{"resources":[{"name":"catalogue","title":"Catalogue","description":"Every product of the shop.","mimeType":"text/markdown","uri":"shop://catalogue"}]},'
            .'"resources/templates/list":{"resourceTemplates":[]}'
            .'},'
            .'"stateless":{'
            .'"discover":{"resultType":"complete","ttlMs":0,"cacheScope":"private","supportedVersions":["2026-07-28"],"capabilities":{"tools":{"listChanged":false},"resources":{"listChanged":false},"prompts":{"listChanged":false}},"instructions":"Search the shop and greet its customers.","_meta":{"io.modelcontextprotocol/serverInfo":{"name":"Shop","version":"1.2.0"}}},'
            .'"results":{"tools/list":{"resultType":"complete","ttlMs":0,"cacheScope":"private","tools":[{"name":"search-products",'));
})->skip(
    // The answers are laravel/mcp's own and change with it (1.0 to 1.2 add resultType, cache hints and
    // _meta for every client). The test below holds for every version: it asks the server over HTTP.
    version_compare((string) InstalledVersions::getVersion('laravel/mcp'), '1.3', '<') || version_compare((string) InstalledVersions::getVersion('laravel/mcp'), '2', '>='),
    'The exact answers are those of laravel/mcp 1.3.',
);

test('what the edge answers is what the server answers over HTTP', function (): void {
    Mcp::web('/mcp', ShopServer::class);

    $this->artisan('brewless:mcp')->assertExitCode(0);

    $server = sentMcpServers()[0];
    $version = $server->protocol_versions[0];
    $ask = function (string $method, ?array $params = null): stdClass {
        $response = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 7, 'method' => $method] + ($params === null ? [] : ['params' => $params]), ['Accept' => 'application/json, text/event-stream']);
        $response->assertOk();

        return json_decode((string) $response->getContent(), false, 512, JSON_THROW_ON_ERROR)->result;
    };

    $initialize = $ask('initialize', ['protocolVersion' => $version, 'capabilities' => new stdClass, 'clientInfo' => ['name' => 'claude', 'version' => '1']]);
    expect($initialize->protocolVersion)->toBe($version);
    unset($initialize->protocolVersion);

    expect(json_encode($server->initialize))->toBe(json_encode($initialize))
        ->and(array_keys((array) $server->results))->toBe(['tools/list', 'prompts/list', 'resources/list', 'resources/templates/list']);

    foreach ((array) $server->results as $method => $result) {
        expect(json_encode($result))->toBe(json_encode($ask($method)), $method);
    }

    // Each version the edge names is one the server takes.
    foreach ($server->protocol_versions as $supported) {
        expect($ask('initialize', ['protocolVersion' => $supported, 'capabilities' => new stdClass])->protocolVersion)->toBe($supported);
    }
});

/** Whether the laravel/mcp under test speaks the stateless protocol (from 1.0). */
function mcpIsStateless(): bool
{
    return class_exists('Laravel\\Mcp\\Server\\Methods\\Discover');
}

/**
 * A request of the stateless protocol to /mcp over HTTP, as a client sends it.
 *
 * @param  array<string, mixed>  $meta
 */
function statelessMcp(string $method, string $version, array $meta = []): stdClass
{
    $response = test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 7, 'method' => $method, 'params' => ['_meta' => [
        'io.modelcontextprotocol/protocolVersion' => $version,
        'io.modelcontextprotocol/clientCapabilities' => new stdClass,
        ...$meta,
    ]]], ['Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => $version, 'Mcp-Method' => $method]);
    $response->assertOk();

    return json_decode((string) $response->getContent(), false, 512, JSON_THROW_ON_ERROR)->result;
}

test('server/discover and the lists of the stateless protocol are what the server answers over HTTP', function (): void {
    Mcp::web('/mcp', ShopServer::class);

    $this->artisan('brewless:mcp')->assertExitCode(0);

    $stateless = sentMcpServers()[0]->stateless;
    $info = ['io.modelcontextprotocol/clientInfo' => ['name' => 'shop-client', 'version' => '1']];

    expect($stateless->discover->supportedVersions)->not->toBeEmpty()
        ->and(array_keys((array) $stateless->results))->toBe(['tools/list', 'prompts/list', 'resources/list', 'resources/templates/list']);

    foreach ($stateless->discover->supportedVersions as $version) {
        expect(json_encode($stateless->discover))->toBe(json_encode(statelessMcp('server/discover', $version, $info)));

        foreach ((array) $stateless->results as $method => $result) {
            expect(json_encode($result))->toBe(json_encode(statelessMcp($method, $version, $info)), $method);
        }
    }
})->skip(fn (): bool => ! mcpIsStateless(), 'laravel/mcp before 1.0 has no stateless protocol.');

test('a server that does not speak the stateless protocol sends nothing for it, without a word', function (): void {
    Mcp::web('/mcp', ShopServer::class);

    $this->artisan('brewless:mcp')->doesntExpectOutputToContain('stateless')->assertExitCode(0);

    expect(sentMcpServers()[0])->not->toHaveProperty('stateless');
})->skip(mcpIsStateless(...), 'laravel/mcp 1.0 and up speaks it.');

test('stateless answers that depend on the client stay with the container, the others go to the edge', function (): void {
    Mcp::web('/mcp', PickyServer::class);

    $this->artisan('brewless:mcp')
        ->expectsOutputToContain('the stateless protocol is left to the container: its answers depend on the client that asks')
        ->assertExitCode(0);

    expect(sentMcpServers()[0])->not->toHaveProperty('stateless')->toHaveProperty('results');
})->skip(fn (): bool => ! mcpIsStateless(), 'laravel/mcp before 1.0 has no stateless protocol.');

test('answers too large to go along twice are sent without those of the stateless protocol', function (): void {
    Mcp::web('/mcp', LongServer::class);

    $this->artisan('brewless:mcp')
        ->expectsOutputToContain('more than 512 KB together')
        ->assertExitCode(0);

    expect(sentMcpServers()[0])->not->toHaveProperty('stateless')->toHaveProperty('initialize');
})->skip(fn (): bool => ! mcpIsStateless(), 'laravel/mcp before 1.0 has no stateless protocol.');

test('a server with a skill that decides per request whether it is there is left out', function (): void {
    Mcp::web('/skills', SkilledServer::class);

    $this->artisan('brewless:mcp')
        ->expectsOutputToContain('SometimesSkill decides per request whether it is there (shouldRegister)')
        ->assertExitCode(0);

    expect(sentMcpServers())->toBe([]);
})->skip(fn (): bool => ! class_exists('Laravel\\Mcp\\Server\\Skill'), 'laravel/mcp before 1.3 has no skills.');

test('a route without authentication is none, sanctum or middleware it does not know is bearer, passport is jwt with the public key', function (): void {
    config(['passport.public_key' => str_replace("\n", '\\n', MCP_PUBLIC_KEY)]);

    Mcp::web('/open', ShopServer::class)->middleware('throttle:60,1');
    Mcp::web('/sanctum', ShopServer::class)->middleware('auth:sanctum');
    Mcp::web('/logged', ShopServer::class)->middleware(LogsCalls::class);
    Mcp::web('/passport', ShopServer::class)->middleware(['auth:api', 'throttle:60,1']);
    Mcp::web('/either', ShopServer::class)->middleware('auth:api,sanctum');

    $this->artisan('brewless:mcp')
        ->expectsOutputToContain('jwt, 1 tool')
        ->assertExitCode(0);

    $servers = sentMcpServersByPath();

    expect($servers['/open']->auth)->toBe('none')
        ->and($servers['/sanctum']->auth)->toBe('bearer')
        ->and($servers['/logged']->auth)->toBe('bearer')
        ->and($servers['/either']->auth)->toBe('bearer')
        ->and($servers['/passport']->auth)->toBe('jwt')
        ->and($servers['/passport']->public_key)->toBe(MCP_PUBLIC_KEY."\n")
        ->and(property_exists($servers['/open'], 'public_key'))->toBeFalse()
        ->and(property_exists($servers['/sanctum'], 'public_key'))->toBeFalse();
});

test('passport is read from oauth-public.key, and a server is left out without a public key or with a private one', function (): void {
    Mcp::web('/passport', ShopServer::class)->middleware('auth:api');

    $this->artisan('brewless:mcp')
        ->expectsOutputToContain('the Passport public key is not there')
        ->assertExitCode(0);

    file_put_contents(storage_path('oauth-public.key'), MCP_PUBLIC_KEY."\n");

    try {
        $this->artisan('brewless:mcp')->assertExitCode(0);
    } finally {
        unlink(storage_path('oauth-public.key'));
    }

    config(['passport.public_key' => "-----BEGIN PRIVATE KEY-----\nMIIE\n-----END PRIVATE KEY-----\n-----BEGIN PUBLIC KEY-----\nMIIB\n-----END PUBLIC KEY-----"]);

    $this->artisan('brewless:mcp')
        ->expectsOutputToContain('the Passport public key is not there')
        ->assertExitCode(0);

    $sent = array_map(static fn (array $call): array => json_decode($call[0]->body(), false)->servers, Http::recorded()->all());

    expect($sent[0])->toBe([])
        ->and($sent[1][0]->public_key)->toBe(MCP_PUBLIC_KEY."\n")
        ->and($sent[2])->toBe([]);
});

test('a route parameter is one path segment, *', function (): void {
    Mcp::web('/mcp/{tenant}/shop', ShopServer::class);

    $this->artisan('brewless:mcp')->assertExitCode(0);

    expect(sentMcpServers()[0]->path)->toBe('/mcp/*/shop');
});

test('a parameter that is not exactly one segment is left out', function (string $uri, string $pattern): void {
    $route = Mcp::web($uri, ShopServer::class);

    if ($pattern !== '') {
        $route->where('rest', $pattern);
    }

    $this->artisan('brewless:mcp')
        ->expectsOutputToContain('is not exactly one path segment')
        ->assertExitCode(0);

    expect(sentMcpServers())->toBe([]);
})->with([
    'optional' => ['/mcp/{rest?}', ''],
    'part of a segment' => ['/mcp/shop-{rest}', ''],
    'may hold a slash' => ['/mcp/{rest}', '.*'],
]);

test('a path with * that another POST route may answer on is left out; an exact path the router gives the server first is not', function (): void {
    Mcp::web('/shop/{tenant}', ShopServer::class)->where('tenant', '(?!admin$)[a-z]+');
    Mcp::web('/shop/admin', ShopServer::class);
    Mcp::web('/store/{tenant}', ShopServer::class);
    Mcp::web('/store/admin', ShopServer::class);
    Mcp::web('/api', ShopServer::class);
    Route::any('/{anything}', static fn (): string => 'caught')->where('anything', '.*');

    $this->artisan('brewless:mcp')
        ->expectsOutputToContain('POST /shop/admin may answer there too')
        ->expectsOutputToContain('POST /store/{tenant} may answer there too')
        ->assertExitCode(0);

    expect(array_keys(sentMcpServersByPath()))->toBe(['/api', '/shop/admin']);
});

test('a server with a tool that decides per request whether it is there is left out', function (): void {
    Mcp::web('/admin', AdminServer::class)->middleware('auth:sanctum');
    Mcp::web('/mcp', ShopServer::class);

    $this->artisan('brewless:mcp')
        ->expectsOutputToContain('AdminTool decides per request whether it is there (shouldRegister)')
        ->assertExitCode(0);

    expect(array_keys(sentMcpServersByPath()))->toBe(['/mcp']);
});

test('a server whose answers throw is left out, and the others are sent', function (): void {
    Mcp::web('/broken', BrokenServer::class);
    Mcp::web('/mcp', ShopServer::class);

    $this->artisan('brewless:mcp')
        ->expectsOutputToContain('/broken left out')
        ->assertExitCode(0);

    expect(array_keys(sentMcpServersByPath()))->toBe(['/mcp']);
});

test('every tool is on the one page the edge answers', function (): void {
    Mcp::web('/big', BigServer::class);

    $this->artisan('brewless:mcp')
        ->expectsOutputToContain('40 tools')
        ->assertExitCode(0);

    $tools = sentMcpServers()[0]->results->{'tools/list'};

    expect($tools->tools)->toHaveCount(40)
        ->and($tools->tools[39]->name)->toBe('tool-40')
        ->and(property_exists($tools, 'nextCursor'))->toBeFalse();
});

test('the same path on several hostnames is one server; different servers or authentication on it are left out', function (): void {
    Route::domain('shop.example')->group(static fn () => Mcp::web('/mcp', ShopServer::class));
    Route::domain('www.shop.example')->group(static fn () => Mcp::web('/mcp', ShopServer::class));
    Route::domain('shop.example')->group(static fn () => Mcp::web('/other', ShopServer::class));
    Route::domain('www.shop.example')->group(static fn () => Mcp::web('/other', BigServer::class));
    Route::domain('shop.example')->group(static fn () => Mcp::web('/guarded', ShopServer::class));
    Route::domain('www.shop.example')->group(static fn () => Mcp::web('/guarded', ShopServer::class)->middleware('auth:sanctum'));

    $this->artisan('brewless:mcp')
        ->expectsOutputToContain('its hostnames have different servers')
        ->expectsOutputToContain('its hostnames ask for different authentication (none, bearer)')
        ->assertExitCode(0);

    expect(array_keys(sentMcpServersByPath()))->toBe(['/mcp']);
});

test('--auth sets what the edge asks on a path and --except leaves one out', function (): void {
    Mcp::web('/mcp', ShopServer::class)->middleware(LogsCalls::class);
    Mcp::web('/mcp/{tenant}/admin', ShopServer::class);
    Mcp::web('/internal', ShopServer::class);

    $this->artisan('brewless:mcp', ['--auth' => ['/mcp=none', '/mcp/{tenant}/admin=bearer'], '--except' => ['/internal', '/gone']])
        ->expectsOutputToContain('left out with --except')
        ->expectsOutputToContain('No MCP server of this application answers on /gone')
        ->assertExitCode(0);

    $servers = sentMcpServersByPath();

    expect(array_keys($servers))->toBe(['/mcp', '/mcp/*/admin'])
        ->and($servers['/mcp']->auth)->toBe('none')
        ->and($servers['/mcp/*/admin']->auth)->toBe('bearer');
});

test('--auth must name a path and none, bearer or jwt', function (string $auth): void {
    Mcp::web('/mcp', ShopServer::class);

    $this->artisan('brewless:mcp', ['--auth' => [$auth]])
        ->expectsOutputToContain('Give --auth as a path and none, bearer or jwt')
        ->assertExitCode(1);

    Http::assertNothingSent();
})->with(['/mcp', '/mcp=open', '/mcp=']);

test('no MCP server sends an empty list, which clears the edge', function (): void {
    $this->artisan('brewless:mcp')
        ->expectsOutputToContain('This application has no MCP server on the web.')
        ->expectsOutputToContain('Brewless removes every MCP server from the edge: operation 01k9mcp.')
        ->assertExitCode(0);

    Http::assertSent(static fn (Request $request): bool => $request->body() === '{"servers":[]}');
});

test('a local server has no address and is not sent', function (): void {
    Mcp::local('shop', ShopServer::class);

    $this->artisan('brewless:mcp')->assertExitCode(0);

    expect(sentMcpServers())->toBe([]);
});

test('the edge takes 20 servers; the rest is left out with a warning', function (): void {
    foreach (range(10, 30) as $number) {
        Mcp::web('/mcp'.$number, ShopServer::class);
    }

    $this->artisan('brewless:mcp')
        ->expectsOutputToContain('left out: /mcp30.')
        ->assertExitCode(0);

    expect(sentMcpServers())->toHaveCount(20);
});

test('without the edge key the servers are rendered, nothing is sent and the command ends well', function (): void {
    config(['brewless.edge_publish.key' => null]);
    Mcp::web('/mcp', ShopServer::class);
    Mcp::web('/admin', AdminServer::class);

    $this->artisan('brewless:mcp')
        ->expectsOutputToContain('none, 1 tool, 1 prompt, 1 resource')
        ->expectsOutputToContain('/admin left out')
        ->expectsOutputToContain('no edge key (BREWLESS_EDGE_KEY)')
        ->assertExitCode(0);

    Http::assertNothingSent();
});

test('a refusal fails the command', function (): void {
    brewlessAnswers(Http::response(['message' => 'The given data was invalid.', 'errors' => ['servers.0.auth' => ['The selected auth is invalid.']]], 422));
    Mcp::web('/mcp', ShopServer::class);

    $this->artisan('brewless:mcp')
        ->expectsOutputToContain('The selected auth is invalid.')
        ->assertExitCode(1);
});

test('Brewless out of reach fails the command', function (): void {
    Sleep::fake();
    brewlessAnswers(Http::response([], 502));
    Mcp::web('/mcp', ShopServer::class);

    $this->artisan('brewless:mcp')
        ->expectsOutputToContain('could not be reached')
        ->assertExitCode(1);
});

test('the servers are found in a route cache, where routes/ai.php is not loaded', function (): void {
    Mcp::web('/mcp/{tenant}', ShopServer::class);

    // What `route:cache` does with every route: the closure becomes a serialized string.
    foreach (app('router')->getRoutes()->getRoutes() as $route) {
        $route->prepareForSerialization();
    }

    expect(collect(app('router')->getRoutes()->getRoutes())->first(fn (RoutingRoute $route): bool => $route->uri() === 'mcp/{tenant}' && in_array('POST', $route->methods(), true))->getAction('uses'))->toBeString();

    $this->artisan('brewless:mcp')->assertExitCode(0);

    expect(sentMcpServers()[0]->path)->toBe('/mcp/*');
});

test('brewless:mcp runs as a release command over the ops route', function (): void {
    Mcp::web('/mcp', ShopServer::class);

    $this->postJson('/_ops/command', ['command' => 'brewless:mcp'], ['X-Brewless-Ops' => TestCase::OPS_SECRET])
        ->assertOk()
        ->assertJsonPath('exit_code', 0);

    expect(sentMcpServers()[0]->path)->toBe('/mcp');
});
