<?php

declare(strict_types=1);

namespace Brewless\Laravel\Edge;

use Closure;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteAction;
use Illuminate\Routing\Router;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Event;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Contracts\Transport;
use Laravel\Mcp\Server\Registrar;
use ReflectionFunction;
use ReflectionProperty;
use stdClass;
use Throwable;
use UnexpectedValueException;

/**
 * What the edge may answer for the application's MCP servers, so a client's
 * `initialize`, `notifications/initialized` and `tools/list` at the start of
 * every chat do not wake the container. One entry per path of a web server
 * registered with `Mcp::web()` (laravel/mcp 0.5 and up); local servers have
 * no address.
 *
 * Nothing is built by hand: each server gets a JSON-RPC `initialize` and
 * each list method through its own handler, in this process, without HTTP
 * and without middleware, and what it sends back is what the edge answers.
 * A server that also speaks the stateless protocol of MCP (2026-07-28), where a
 * client asks `server/discover` instead of `initialize`, is asked that and the
 * lists in that form as well (STATELESS_CLIENTS).
 *
 * Its page size is raised for that (PAGE), so every list fits on the one page
 * the edge answers; a server would otherwise give 15 and a cursor, and the
 * client would wake the container for the rest.
 *
 * A server is left out, with the reason, when its answers can differ per
 * request or per hostname: a tool, prompt or resource with `shouldRegister()`,
 * different servers or authentication on the same path, another POST route
 * that may answer on the path, or answers that throw, fail or still have a
 * next page. Better no answer at the edge than a wrong one.
 *
 * The routes are read from the router, not from laravel/mcp's registrar, so
 * a route cache (where `routes/ai.php` is not loaded) works as well.
 */
final readonly class McpDiscovery
{
    /** The list methods the edge answers, when the server has them. */
    public const array LIST_METHODS = ['tools/list', 'prompts/list', 'resources/list', 'resources/templates/list'];

    /** What the edge asks of a caller before it answers. */
    public const array AUTH = ['none', 'bearer', 'jwt'];

    /** The protocol versions of MCP tried in an `initialize`, besides any laravel/mcp names itself. */
    public const array PROTOCOL_VERSIONS = ['2024-11-05', '2025-03-26', '2025-06-18', '2025-11-25', '2026-07-28'];

    /** The page size a server gets while its lists are rendered. */
    public const int PAGE = 10_000;

    /** What a client of the stateless protocol asks first, in the place of `initialize`. */
    private const string DISCOVER = 'server/discover';

    /**
     * What the clients that ask in the stateless protocol say of themselves. Every request carries it there,
     * so an answer may depend on it: a server that does not answer all of these the same is left to the container.
     */
    private const array STATELESS_CLIENTS = [
        ['capabilities' => [], 'info' => null],
        [
            'capabilities' => ['roots' => ['listChanged' => true], 'sampling' => ['tools' => []], 'elicitation' => ['form' => [], 'url' => []], 'extensions' => ['io.modelcontextprotocol/ui' => ['mimeTypes' => ['text/html;profile=mcp-app']]]],
            'info' => ['name' => 'brewless:mcp', 'version' => '1.0.0'],
        ],
    ];

    /** JSON-RPC's "method not found": the server does not have the list. */
    private const int METHOD_NOT_FOUND = -32601;

    /**
     * Route middleware that decides nothing about who calls: a route with only these is public. A class
     * (or a subclass of it), or a namespace ending in a backslash. Anything else counts as authentication.
     */
    private const array PUBLIC_MIDDLEWARE = [
        'Laravel\\Mcp\\',
        'Illuminate\\Routing\\Middleware\\ThrottleRequests',
        'Illuminate\\Routing\\Middleware\\SubstituteBindings',
        'Illuminate\\Http\\Middleware\\HandleCors',
        'Illuminate\\Http\\Middleware\\TrustProxies',
        'Illuminate\\Http\\Middleware\\TrustHosts',
        'Illuminate\\Http\\Middleware\\SetCacheHeaders',
        'Illuminate\\Http\\Middleware\\ValidatePostSize',
        'Illuminate\\Http\\Middleware\\AddLinkHeadersForPreloadedAssets',
        'Illuminate\\Foundation\\Http\\Middleware\\ConvertEmptyStringsToNull',
        'Illuminate\\Foundation\\Http\\Middleware\\TrimStrings',
        'Illuminate\\Foundation\\Http\\Middleware\\ValidatePostSize',
        'Illuminate\\Foundation\\Http\\Middleware\\PreventRequestsDuringMaintenance',
        'Illuminate\\Foundation\\Http\\Middleware\\HandlePrecognitiveRequests',
        'Illuminate\\Foundation\\Http\\Middleware\\InvokeDeferredCallbacks',
        'Illuminate\\Foundation\\Http\\Middleware\\ValidateCsrfToken',
        'Illuminate\\Foundation\\Http\\Middleware\\VerifyCsrfToken',
        'Illuminate\\Foundation\\Http\\Middleware\\PreventRequestForgery',
        'Illuminate\\Session\\Middleware\\StartSession',
        'Illuminate\\View\\Middleware\\ShareErrorsFromSession',
        'Illuminate\\Cookie\\Middleware\\EncryptCookies',
        'Illuminate\\Cookie\\Middleware\\AddQueuedCookiesToResponse',
        'Laravel\\Passport\\Http\\Middleware\\CreateFreshApiToken',
    ];

    public function __construct(private Router $router, private Container $container, private Repository $config) {}

    /**
     * Every web MCP server of the application, one per path, ordered by path. `server` is what is sent
     * to Brewless for it; null when it is left out, and `skipped` says why.
     *
     * @param  array<string, string>  $auth  path => none, bearer or jwt, over what the route's middleware says
     * @param  list<string>  $except  paths to leave out
     * @return list<array{path: string, auth: string|null, server: array<string, mixed>|null, counts: array{tools: int, prompts: int, resources: int}, skipped: string|null, stateless_skipped: string|null}>
     */
    public function discover(array $auth = [], array $except = []): array
    {
        if (! class_exists(Server::class) || ! interface_exists(Transport::class)) {
            return [];
        }

        // Laravel puts its middleware aliases and groups on the router when the HTTP kernel is made.
        if ($this->container->bound(HttpKernel::class)) {
            $this->container->make(HttpKernel::class);
        }

        /** @var list<Route> $posts */
        $posts = array_values(array_filter($this->router->getRoutes()->getRoutes(), static fn (Route $route): bool => in_array('POST', $route->methods(), true)));
        $groups = [];
        $found = [];
        $identified = [];

        foreach ($posts as $route) {
            $server = self::serverOf($route);

            if ($server === null) {
                continue;
            }

            $identified[] = $route;
            $path = self::path($route);

            if ($path === null) {
                $uri = '/'.ltrim($route->uri(), '/');
                $found[$uri] = self::skipped($uri, 'a parameter of its address is not exactly one path segment (optional, part of a segment, or one that may hold a /)');

                continue;
            }

            $groups[$path][] = ['route' => $route, 'server' => $server];
        }

        // A route laravel/mcp registered whose server cannot be read: its path is left out, also on other hostnames.
        foreach ($this->registeredRoutes() as $route) {
            if (! in_array($route, $identified, true)) {
                $path = self::path($route) ?? '/'.ltrim($route->uri(), '/');
                $found[$path] = self::skipped($path, 'which server answers it cannot be read from its route');
            }
        }

        foreach ($groups as $path => $routes) {
            $found[$path] ??= $this->entry($path, $routes, $posts, $auth[$path] ?? null, in_array($path, $except, true));
        }

        ksort($found, SORT_STRING);

        return array_values($found);
    }

    /**
     * The path of a route as the edge matches it: each parameter `*`, exactly one segment. Null for an
     * address `*` cannot say: an optional parameter, one in part of a segment, or one that may hold a /.
     */
    private static function path(Route $route): ?string
    {
        $uri = trim($route->uri(), '/');

        if ($uri === '') {
            return '/';
        }

        $path = [];

        foreach (explode('/', $uri) as $segment) {
            if (preg_match('/^\{(\w+)\}$/', $segment, $match) === 1) {
                if (self::spansSegments($route->wheres[$match[1]] ?? null)) {
                    return null;
                }

                $path[] = '*';

                continue;
            }

            if ($segment === '' || str_contains($segment, '{') || str_contains($segment, '}') || str_contains($segment, '*')) {
                return null;
            }

            $path[] = $segment;
        }

        return '/'.implode('/', $path);
    }

    /**
     * @param  list<array{route: Route, server: class-string<Server>}>  $routes
     * @param  list<Route>  $posts
     * @return array{path: string, auth: string|null, server: array<string, mixed>|null, counts: array{tools: int, prompts: int, resources: int}, skipped: string|null, stateless_skipped: string|null}
     */
    private function entry(string $path, array $routes, array $posts, ?string $auth, bool $except): array
    {
        if ($except) {
            return self::skipped($path, 'left out with --except');
        }

        $servers = array_values(array_unique(array_column($routes, 'server')));

        if (count($servers) > 1) {
            return self::skipped($path, 'its hostnames have different servers ('.implode(', ', $servers).')');
        }

        $own = array_column($routes, 'route');
        $other = $this->otherRoute($path, $own, $posts);

        if ($other !== null) {
            return self::skipped($path, 'POST /'.ltrim($other->uri(), '/').' may answer there too');
        }

        if ($auth === null) {
            $kinds = array_values(array_unique(array_map($this->auth(...), $own)));

            if (count($kinds) > 1) {
                return self::skipped($path, 'its hostnames ask for different authentication ('.implode(', ', $kinds).'); choose one with --auth='.$path.'=bearer');
            }

            $auth = $kinds[0];
        }

        $publicKey = null;

        if ($auth === 'jwt' && ($publicKey = $this->passportPublicKey()) === null) {
            return self::skipped($path, 'it takes Passport tokens, and the Passport public key is not there (PASSPORT_PUBLIC_KEY, or oauth-public.key in the key path)', $auth);
        }

        try {
            $answers = $this->render($servers[0]);
        } catch (UnexpectedValueException $exception) {
            return self::skipped($path, $exception->getMessage(), $auth);
        } catch (Throwable $exception) {
            return self::skipped($path, 'rendering it threw '.$exception::class.': '.$exception->getMessage(), $auth);
        }

        $server = ['path' => $path, 'auth' => $auth];

        if ($publicKey !== null) {
            $server['public_key'] = $publicKey;
        }

        $server['protocol_versions'] = $answers['protocol_versions'];
        $server['initialize'] = $answers['initialize'];
        $server['results'] = (object) $answers['results'];

        if ($answers['stateless'] !== null) {
            $server['stateless'] = $answers['stateless'];
        }

        return [
            'path' => $path,
            'auth' => $auth,
            'server' => $server,
            'counts' => [
                'tools' => self::count($answers['results'], 'tools/list', 'tools'),
                'prompts' => self::count($answers['results'], 'prompts/list', 'prompts'),
                'resources' => self::count($answers['results'], 'resources/list', 'resources') + self::count($answers['results'], 'resources/templates/list', 'resourceTemplates'),
            ],
            'skipped' => null,
            'stateless_skipped' => $answers['stateless_skipped'],
        ];
    }

    /**
     * The MCP server class a route runs, when laravel/mcp's `Mcp::web()` made it: the route's closure
     * comes from its registrar and holds the class. Also from a route cache, where the closure is serialized.
     *
     * @return class-string<Server>|null
     */
    private static function serverOf(Route $route): ?string
    {
        try {
            $uses = $route->getAction('uses');

            if (is_string($uses) && RouteAction::containsSerializedClosure($route->getAction())) {
                $uses = unserialize($uses)->getClosure();
            }

            if (! $uses instanceof Closure) {
                return null;
            }

            $function = new ReflectionFunction($uses);
            $scope = $function->getClosureScopeClass();

            if ($scope === null || ! ($scope->getName() === Registrar::class || $scope->isSubclassOf(Registrar::class))) {
                return null;
            }

            $server = $function->getClosureUsedVariables()['serverClass'] ?? null;

            return is_string($server) && is_subclass_of($server, Server::class) ? $server : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The web routes laravel/mcp's registrar knows of, to name one whose server cannot be read.
     *
     * @return list<Route>
     */
    private function registeredRoutes(): array
    {
        if (! $this->container->bound(Registrar::class)) {
            return [];
        }

        $registrar = $this->container->make(Registrar::class);

        if (! is_object($registrar) || ! method_exists($registrar, 'servers')) {
            return [];
        }

        return array_values(array_filter((array) $registrar->servers(), static fn (mixed $server): bool => $server instanceof Route));
    }

    /**
     * Another POST route that may answer on the path, which the edge would then answer for. An exact path
     * stays the server's for a route that is tried after one of the server's routes without a hostname:
     * that one answers first on every hostname. A path with `*` is broader than the server's route, so any
     * other route that may answer on it counts.
     *
     * @param  list<Route>  $own
     * @param  list<Route>  $posts
     */
    private function otherRoute(string $path, array $own, array $posts): ?Route
    {
        $segments = $path === '/' ? [] : explode('/', ltrim($path, '/'));
        $wildcard = in_array('*', $segments, true);
        $firstEverywhere = null;

        foreach ($own as $route) {
            $position = array_search($route, $posts, true);

            if ($route->getDomain() === null && is_int($position) && ($firstEverywhere === null || $position < $firstEverywhere)) {
                $firstEverywhere = $position;
            }
        }

        foreach ($posts as $position => $route) {
            if (in_array($route, $own, true) || ! self::mayAnswer($route, $segments)) {
                continue;
            }

            if (! $wildcard && $firstEverywhere !== null && $position > $firstEverywhere) {
                continue;
            }

            return $route;
        }

        return null;
    }

    /**
     * Whether the route may match a path the segments match (`*` being any one segment).
     *
     * @param  list<string>  $segments
     */
    private static function mayAnswer(Route $route, array $segments): bool
    {
        $uri = trim($route->uri(), '/');
        $all = $uri === '' ? [] : explode('/', $uri);
        $required = count($all);

        // Optional parameters come last: the route matches with or without each of them.
        foreach ($all as $index => $segment) {
            if (preg_match('/\{\w+\?\}/', $segment) === 1) {
                $required = $index;

                break;
            }
        }

        for ($length = $required; $length <= count($all); $length++) {
            if (self::segmentsMatch($route, array_slice($all, 0, $length), $segments)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $route  the route's segments, with their parameters
     * @param  list<string>  $segments  the path's segments, `*` for any one
     */
    private static function segmentsMatch(Route $owner, array $route, array $segments): bool
    {
        foreach ($route as $index => $segment) {
            $parts = preg_split('/(\{\w+\??\})/', $segment, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [$segment];
            $regex = '';
            $parameter = false;

            foreach ($parts as $part) {
                if (preg_match('/^\{(\w+)\??\}$/', $part, $match) === 1) {
                    $where = $owner->wheres[$match[1]] ?? null;

                    // A parameter that may hold a / may take every segment from here on.
                    if (self::spansSegments($where)) {
                        return true;
                    }

                    $regex .= '(?:'.(is_string($where) ? $where : '[^/]+').')';
                    $parameter = true;
                } else {
                    $regex .= preg_quote($part, '}');
                }
            }

            if (! array_key_exists($index, $segments)) {
                return false;
            }

            if ($segments[$index] === '*') {
                continue;
            }

            if (! $parameter) {
                if ($segment !== $segments[$index]) {
                    return false;
                }

                continue;
            }

            // A pattern that does not compile may match anything.
            if (@preg_match('{^'.$regex.'$}u', $segments[$index]) === 0) {
                return false;
            }
        }

        return count($route) === count($segments);
    }

    private static function spansSegments(mixed $where): bool
    {
        return is_string($where) && @preg_match('{^(?:'.$where.')$}u', 'a/b') !== 0;
    }

    /**
     * What the edge asks of a caller for this route, from its middleware: `jwt` when it takes Passport
     * tokens only, `bearer` for any other authentication and for middleware this does not know, `none`
     * when every middleware is one of PUBLIC_MIDDLEWARE.
     */
    private function auth(Route $route): string
    {
        $passport = false;
        $otherGuard = false;
        $unknown = false;

        foreach ($this->router->gatherRouteMiddleware($route) as $middleware) {
            if (! is_string($middleware)) {
                $unknown = true;

                continue;
            }

            [$name, $parameters] = array_pad(explode(':', $middleware, 2), 2, '');

            if ($name === 'auth' || is_a($name, Authenticate::class, true)) {
                $guards = $parameters === '' ? [$this->config->get('auth.defaults.guard')] : explode(',', $parameters);

                foreach ($guards as $guard) {
                    if (is_string($guard) && $this->config->get('auth.guards.'.trim($guard).'.driver') === 'passport') {
                        $passport = true;
                    } else {
                        $otherGuard = true;
                    }
                }

                continue;
            }

            if (str_starts_with($name, 'Laravel\\Passport\\Http\\Middleware\\Check') || $name === 'Laravel\\Passport\\Http\\Middleware\\EnsureClientIsResourceOwner') {
                $passport = true;

                continue;
            }

            if (! self::isPublic($name)) {
                $unknown = true;
            }
        }

        return match (true) {
            $passport && ! $otherGuard => 'jwt',
            $passport || $otherGuard || $unknown => 'bearer',
            default => 'none',
        };
    }

    private static function isPublic(string $middleware): bool
    {
        foreach (self::PUBLIC_MIDDLEWARE as $public) {
            if (str_ends_with($public, '\\') ? str_starts_with($middleware, $public) : is_a($middleware, $public, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The public key Passport checks its tokens with, read as Passport reads it: `passport.public_key`
     * (PASSPORT_PUBLIC_KEY), else `oauth-public.key` in Passport's key path. Null when it is not there,
     * and never a private key.
     */
    private function passportPublicKey(): ?string
    {
        $key = $this->config->get('passport.public_key');
        $key = is_string($key) ? trim(str_replace('\\n', "\n", $key)) : '';

        if ($key === '') {
            $passport = 'Laravel\\Passport\\Passport';
            $file = class_exists($passport) ? $passport::keyPath('oauth-public.key') : storage_path('oauth-public.key');
            $key = is_string($file) && is_file($file) && is_readable($file) ? trim((string) file_get_contents($file)) : '';
        }

        if (! str_contains($key, '-----BEGIN PUBLIC KEY-----') || str_contains($key, 'PRIVATE KEY')) {
            return null;
        }

        return $key."\n";
    }

    /**
     * The server's own answers. laravel/mcp up to 0.9 fires SessionInitialized for every `initialize`;
     * the application's listeners do not hear these.
     *
     * @param  class-string<Server>  $class
     * @return array{protocol_versions: list<string>, initialize: stdClass, results: array<string, stdClass>, stateless: stdClass|null, stateless_skipped: string|null}
     */
    private function render(string $class): array
    {
        $event = 'Laravel\\Mcp\\Events\\SessionInitialized';

        if (! class_exists($event)) {
            return $this->answers($class);
        }

        return Event::fakeFor(fn (): array => $this->answers($class), [$event]);
    }

    /**
     * @param  class-string<Server>  $class
     * @return array{protocol_versions: list<string>, initialize: stdClass, results: array<string, stdClass>, stateless: stdClass|null, stateless_skipped: string|null}
     */
    private function answers(string $class): array
    {
        $transport = new McpTransport;

        // As laravel/mcp's registrar makes it for a request, with this transport in the place of HttpTransport.
        $server = $this->container->make($class, ['transport' => $transport]);

        if (! $server instanceof Server) {
            throw new UnexpectedValueException($class.' is not an MCP server');
        }

        $server->start();
        self::refuseWhatVaries($server);

        foreach (['defaultPaginationLength', 'maxPaginationLength'] as $property) {
            if (property_exists($server, $property)) {
                $server->{$property} = self::PAGE;
            }
        }

        [$versions, $initialize] = self::initialize($server, $transport);
        $results = self::lists($transport);

        // Without the answers to the stateless protocol the edge still answers every other client.
        try {
            $stateless = self::stateless($server, $transport);
            $skipped = null;
        } catch (Throwable $exception) {
            $stateless = null;
            $skipped = $exception instanceof UnexpectedValueException ? $exception->getMessage() : 'it threw '.$exception::class.': '.$exception->getMessage();
        }

        return ['protocol_versions' => $versions, 'initialize' => $initialize, 'results' => $results, 'stateless' => $stateless, 'stateless_skipped' => $skipped];
    }

    /**
     * The result of every list the server has, each on one page.
     *
     * @param  array<string, mixed>|null  $params
     * @return array<string, stdClass>
     */
    private static function lists(McpTransport $transport, ?array $params = null): array
    {
        $results = [];

        foreach (self::LIST_METHODS as $method) {
            $answer = self::ask($transport, $method, $params);

            if (isset($answer->error) && $answer->error instanceof stdClass) {
                if (($answer->error->code ?? null) === self::METHOD_NOT_FOUND) {
                    continue;
                }

                throw new UnexpectedValueException('it answers '.$method.' with an error: '.self::message($answer->error));
            }

            if (! isset($answer->result) || ! $answer->result instanceof stdClass) {
                throw new UnexpectedValueException('it gives no result for '.$method);
            }

            if (property_exists($answer->result, 'nextCursor')) {
                throw new UnexpectedValueException($method.' has more than one page, also at '.self::PAGE.' per page');
            }

            $results[$method] = $answer->result;
        }

        return $results;
    }

    /**
     * What the server answers in the stateless protocol: `discover`, its result for `server/discover`, and
     * `results`, the lists as that protocol has them (with `resultType` and the cache hints). Null for a server
     * that does not speak it (laravel/mcp before 1.0). Asked once per version the server takes and per client of
     * STATELESS_CLIENTS, and only when every answer is the same is it one the edge may give anybody.
     */
    private static function stateless(Server $server, McpTransport $transport): ?stdClass
    {
        $versions = method_exists($server, 'createContext') ? array_filter((array) $server->createContext()->supportedProtocolVersions, is_string(...)) : [];
        $answers = [];

        foreach ($versions as $version) {
            foreach (self::STATELESS_CLIENTS as $client) {
                $answers[] = self::statelessAnswers($transport, $version, $client['capabilities'], $client['info']);
            }
        }

        if (count(array_unique(array_map(json_encode(...), $answers))) > 1) {
            throw new UnexpectedValueException('its answers depend on the client that asks');
        }

        return $answers[0] ?? null;
    }

    /**
     * @param  array<string, mixed>  $capabilities
     * @param  array<string, string>|null  $info
     */
    private static function statelessAnswers(McpTransport $transport, string $version, array $capabilities, ?array $info): ?stdClass
    {
        $params = ['_meta' => [
            'io.modelcontextprotocol/protocolVersion' => $version,
            'io.modelcontextprotocol/clientCapabilities' => (object) $capabilities,
        ] + ($info === null ? [] : ['io.modelcontextprotocol/clientInfo' => $info])];

        $answer = self::ask($transport, self::DISCOVER, $params);

        if (isset($answer->error) && $answer->error instanceof stdClass) {
            if (($answer->error->code ?? null) === self::METHOD_NOT_FOUND) {
                return null;
            }

            throw new UnexpectedValueException('it answers '.self::DISCOVER.' with an error: '.self::message($answer->error));
        }

        $discover = $answer->result ?? null;

        if (! $discover instanceof stdClass || ! is_array($discover->supportedVersions ?? null) || ! in_array($version, $discover->supportedVersions, true)) {
            throw new UnexpectedValueException('its answer to '.self::DISCOVER.' does not name '.$version.' in supportedVersions');
        }

        return (object) ['discover' => $discover, 'results' => (object) self::lists($transport, $params)];
    }

    /**
     * A tool, prompt, resource or skill that decides per request whether it is there makes the lists differ per
     * request, and the edge would give one caller's list to every caller.
     */
    private static function refuseWhatVaries(Server $server): void
    {
        foreach (['tools', 'prompts', 'resources', 'skills'] as $property) {
            if (! property_exists($server, $property)) {
                continue;
            }

            foreach (Arr::flatten((array) (new ReflectionProperty($server, $property))->getValue($server)) as $primitive) {
                if ((is_object($primitive) || is_string($primitive)) && method_exists($primitive, 'shouldRegister')) {
                    throw new UnexpectedValueException((is_object($primitive) ? $primitive::class : $primitive).' decides per request whether it is there (shouldRegister)');
                }
            }
        }
    }

    /**
     * The protocol versions the server takes in an `initialize`, newest first, each tried as a client asks
     * for it, and its answer to the newest without `protocolVersion`, which the edge fills in.
     *
     * @return array{0: list<string>, 1: stdClass}
     */
    private static function initialize(Server $server, McpTransport $transport): array
    {
        $candidates = self::PROTOCOL_VERSIONS;
        $enum = 'Laravel\\Mcp\\Enums\\ProtocolVersion';

        if (enum_exists($enum)) {
            foreach ($enum::cases() as $case) {
                $candidates[] = $case->value;
            }
        }

        if (method_exists($server, 'createContext')) {
            $candidates = [...$candidates, ...(array) $server->createContext()->supportedProtocolVersions];
        }

        $candidates = array_values(array_unique(array_filter($candidates, is_string(...))));
        rsort($candidates, SORT_STRING);

        $versions = [];
        $initialize = null;
        $refusal = null;

        foreach ($candidates as $version) {
            $answer = self::ask($transport, 'initialize', [
                'protocolVersion' => $version,
                'capabilities' => new stdClass,
                'clientInfo' => ['name' => 'brewless:mcp', 'version' => '1.0.0'],
            ]);

            if (isset($answer->error) && $answer->error instanceof stdClass) {
                $refusal = self::message($answer->error);

                continue;
            }

            if (! isset($answer->result) || ! $answer->result instanceof stdClass || ($answer->result->protocolVersion ?? null) !== $version) {
                continue;
            }

            $versions[] = $version;
            $initialize ??= clone $answer->result;
        }

        if ($initialize === null) {
            throw new UnexpectedValueException('it takes none of the protocol versions '.implode(', ', $candidates).' in an initialize'.($refusal !== null ? ' ('.$refusal.')' : ''));
        }

        unset($initialize->protocolVersion);

        return [$versions, $initialize];
    }

    /**
     * One JSON-RPC request through the server's own handler, and its answer, decoded with objects kept
     * objects: `{}` stays `{}` when it is sent on.
     *
     * @param  array<string, mixed>|null  $params
     */
    private static function ask(McpTransport $transport, string $method, ?array $params = null): ?stdClass
    {
        $request = ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method] + ($params === null ? [] : ['params' => $params]);

        foreach ($transport->ask(json_encode($request, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) as $sent) {
            $answer = json_decode($sent, false, 512, JSON_THROW_ON_ERROR);

            if ($answer instanceof stdClass && ($answer->id ?? null) === 1) {
                return $answer;
            }
        }

        return null;
    }

    private static function message(stdClass $error): string
    {
        return isset($error->message) && is_string($error->message) ? $error->message : 'code '.json_encode($error->code ?? null);
    }

    /**
     * @param  array<string, stdClass>  $results
     */
    private static function count(array $results, string $method, string $key): int
    {
        $items = isset($results[$method]) ? ($results[$method]->{$key} ?? []) : [];

        return is_array($items) ? count($items) : 0;
    }

    /**
     * @return array{path: string, auth: string|null, server: null, counts: array{tools: int, prompts: int, resources: int}, skipped: string}
     */
    private static function skipped(string $path, string $reason, ?string $auth = null): array
    {
        return ['path' => $path, 'auth' => $auth, 'server' => null, 'counts' => ['tools' => 0, 'prompts' => 0, 'resources' => 0], 'skipped' => $reason, 'stateless_skipped' => null];
    }
}
