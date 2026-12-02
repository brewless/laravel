<?php

declare(strict_types=1);

use Brewless\Laravel\Tests\TestCase;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Route;

uses(TestCase::class);

const EDGE_CACHE = 'max-age=0, public, s-maxage=3600';

beforeEach(function (): void {
    config(['session.driver' => 'array']);

    Route::get('/page', fn (): string => 'the same for everybody');
    Route::get('/moved', fn () => redirect('/page', 301));
    Route::get('/found', fn () => redirect('/page'));
    Route::get('/gone', fn () => response('gone', 410));
    Route::get('/broken', fn () => response('broken', 500));
    Route::get('/chosen', fn () => response('mine')->header('Cache-Control', 'no-cache'));
    Route::get('/private', fn () => response('mine')->header('Cache-Control', 'private'));
    Route::get('/timed', fn () => response('mine')->header('Cache-Control', 'public, max-age=60'));
    Route::get('/cookie', fn () => response('crumbs')->cookie('flavour', 'oat'));
    Route::get('/negotiated', fn () => response('either')->header('Vary', 'Accept'));
    Route::get('/compressed', fn () => response('either')->header('Vary', 'Accept-Encoding'));
    // A page that put something in its session keeps it (a page that did not loses it, see StatelessGuestsTest).
    Route::middleware('web')->get('/session', function (): string {
        session()->put('seen', true);

        return 'with a session';
    });
    Route::post('/form', fn (): string => 'posted');
});

test('an answer that is the same for everybody may be kept at the edge, not in the browser', function (string $path): void {
    $this->get($path)->assertHeader('Cache-Control', EDGE_CACHE);
})->with(['/page', '/moved', '/gone', '/compressed']);

test('a 404 is kept a minute at most: an address that is not there yet may be there a minute later', function (): void {
    $this->get('/nothing-here')->assertNotFound()->assertHeader('Cache-Control', 'max-age=0, public, s-maxage=60');

    config(['brewless.edge.cache' => 30]);
    $this->get('/nothing-here')->assertHeader('Cache-Control', 'max-age=0, public, s-maxage=30');
});

test('an answer that is not kept and says nothing itself says no-cache, private', function (string $path, array $headers): void {
    $this->withHeaders($headers)->get($path)->assertHeader('Cache-Control', 'no-cache, private');
})->with([
    'a redirect that may differ' => ['/found', []],
    'an error' => ['/broken', []],
    'a caller with a key' => ['/page', ['X-Api-Key' => 'k']],
]);

test('a HEAD is answered the same way', function (): void {
    $this->call('HEAD', '/page')->assertHeader('Cache-Control', EDGE_CACHE);
});

test('a request that says who is asking is never kept', function (array $headers): void {
    $this->withHeaders($headers)->get('/page')->assertHeader('Cache-Control', 'no-cache, private');
})->with([
    'a cookie' => [['Cookie' => 'theme=dark']],
    'credentials' => [['Authorization' => 'Bearer token']],
    'credentials for a proxy' => [['Proxy-Authorization' => 'Basic eA==']],
    'a key of the application' => [['X-Api-Key' => 'key-of-one-customer']],
    'a key spelled another way' => [['X-APIKEY' => 'key-of-one-customer']],
    'a token of the application' => [['X-Auth-Token' => 'token-of-one-customer']],
    'a session id' => [['X-Session-Id' => 's1']],
    'a CSRF token' => [['X-XSRF-TOKEN' => 'x']],
    'a tenant' => [['X-Tenant' => 'acme']],
    'a signed call' => [['X-Signature' => 'abc']],
    'a secret' => [['X-Client-Secret' => 'abc']],
    'a script asking for data' => [['X-Requested-With' => 'XMLHttpRequest']],
    'an Inertia visit' => [['X-Inertia' => 'true']],
]);

test('headers that name nobody leave an answer public', function (array $headers): void {
    $this->withHeaders($headers)->get('/page')->assertHeader('Cache-Control', EDGE_CACHE);
})->with([
    'a language' => [['Accept-Language' => 'nl']],
    'the edge\'s own proof' => [['X-Brewless-Edge' => 'edge-secret']],
    'a referrer' => [['Referer' => 'https://example.com/']],
]);

test('an answer that may differ per visitor is never kept', function (string $path): void {
    expect($this->get($path)->headers->get('Cache-Control'))->not->toContain('public');
})->with(['/found', '/broken', '/cookie', '/negotiated', '/session']);

test('a Cache-Control the application chose stays as it is', function (string $path, string $chosen): void {
    $this->get($path)->assertHeader('Cache-Control', $chosen);
})->with([
    ['/chosen', 'no-cache, private'],
    ['/private', 'private'],
    ['/timed', 'max-age=60, public'],
]);

test('only a GET or a HEAD is kept', function (): void {
    expect($this->post('/form')->headers->get('Cache-Control'))->not->toContain('public');
});

test('the routes of the package are never kept, with or without the secret', function (): void {
    expect($this->getJson('/_ops/status', $this->ops())->assertOk()->headers->get('Cache-Control'))->not->toContain('public');
    expect($this->get('/_ops/status')->assertNotFound()->headers->get('Cache-Control'))->not->toContain('public');
});

test('the seconds are the edge cache setting, and 0 keeps nothing', function (): void {
    config(['brewless.edge.cache' => 3600]);
    $this->get('/page')->assertHeader('Cache-Control', 'max-age=0, public, s-maxage=3600');

    config(['brewless.edge.cache' => 0]);
    $this->get('/page')->assertHeader('Cache-Control', 'no-cache, private');
});

test('a page that asked who is signed in is never kept: the edge would give it to a signed-in visitor too', function (): void {
    config(['auth.defaults.guard' => 'web', 'auth.guards.web' => ['driver' => 'session', 'provider' => 'users'], 'auth.providers.users' => ['driver' => 'eloquent', 'model' => User::class]]);
    Route::get('/greeting', fn (): string => auth()->check() ? 'welcome back' : 'hello');
    app()->forgetInstance('auth');

    expect($this->get('/greeting')->assertOk()->headers->get('Cache-Control'))->not->toContain('public');
});
