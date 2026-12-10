<?php

declare(strict_types=1);

namespace Brewless\Laravel;

use Brewless\Laravel\Cache\LockingStorageStore;
use Brewless\Laravel\Capacity\CapacityApi;
use Brewless\Laravel\Capacity\CapacityClient;
use Brewless\Laravel\Console\EdgeDataCommand;
use Brewless\Laravel\Console\McpCommand;
use Brewless\Laravel\Console\PublishCommand;
use Brewless\Laravel\Console\RedirectsCommand;
use Brewless\Laravel\Console\SleepCommand;
use Brewless\Laravel\Console\TinkerLineCommand;
use Brewless\Laravel\Database\MySqlConnection;
use Brewless\Laravel\Database\PersistentConnections;
use Brewless\Laravel\Database\PostgresConnection;
use Brewless\Laravel\Databases\DatabaseClient;
use Brewless\Laravel\Edge\Edge;
use Brewless\Laravel\Edge\EdgeApi;
use Brewless\Laravel\Edge\EdgeClient;
use Brewless\Laravel\Edge\EdgeData;
use Brewless\Laravel\Edge\EdgeSql;
use Brewless\Laravel\Http\Controllers\MailEventsController;
use Brewless\Laravel\Http\Controllers\MalwareFindingsController;
use Brewless\Laravel\Http\Controllers\OpsController;
use Brewless\Laravel\Http\Controllers\SecurityTxtController;
use Brewless\Laravel\Http\Middleware\CacheAtEdge;
use Brewless\Laravel\Http\Middleware\EnsureOpsSecret;
use Brewless\Laravel\Http\Middleware\LeaveContainerAddress;
use Brewless\Laravel\Http\Middleware\PreviewHost;
use Brewless\Laravel\Http\Middleware\StartSessionWhenNeeded;
use Brewless\Laravel\Http\Middleware\TrustEdgeHost;
use Brewless\Laravel\Mail\MailCopies;
use Brewless\Laravel\Malware\Antivirus;
use Brewless\Laravel\Malware\AntivirusApi;
use Brewless\Laravel\Malware\ScanRequests;
use Brewless\Laravel\Queue\SignedDatabaseConnector;
use Brewless\Laravel\Queue\SignedSqsConnector;
use Brewless\Laravel\Realtime\AllowedOrigins;
use Brewless\Laravel\WebMcp\WebMcp;
use Closure;
use Illuminate\Cache\CacheManager;
use Illuminate\Cache\Repository;
use Illuminate\Cache\StorageStore;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Filesystem\Factory as Filesystems;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Http\Client\Factory;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Queue\QueueManager;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Laravel\Tinker\Console\TinkerCommand;
use PDO;

final class BrewlessServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/brewless.php', 'brewless');
        $this->app->singleton(WebMcp::class);
        $this->fillInDefaults();

        // The schedule runs in Amsterdam time unless the application chose a zone for it itself.
        if (config('app.schedule_timezone') === null && is_string(config('brewless.schedule_timezone')) && config('brewless.schedule_timezone') !== '') {
            config(['app.schedule_timezone' => config('brewless.schedule_timezone')]);
        }

        // Before anything asks for the queue: the sqs connection gets the queue's own key.
        if (is_string(config('brewless.queue.key')) && config('brewless.queue.key') !== '') {
            config(['queue.connections.sqs' => array_filter((array) config('brewless.queue'), is_string(...)) + (array) config('queue.connections.sqs', [])]);
        }

        $this->trustRedisCertificate();
        $this->keepNoFailedJobsWithoutDatabase();

        // Once every provider has registered, so Reverb's own configuration is there: only the
        // environment's hostnames may connect to the realtime server.
        $this->app->booting(AllowedOrigins::limit(...));

        if (config('brewless.database.persistent') === true) {
            config(['database.connections' => PersistentConnections::configure((array) config('database.connections', []))]);
        }

        $this->retryLostConnections();

        // Laravel's StartSession, which leaves out the session of a guest whose page does not need one (see
        // StartSessionWhenNeeded). Bound over the framework's own binding, so the `web` group, withoutMiddleware()
        // and everything else that names StartSession keep working as they did.
        $this->app->singleton(StartSession::class, static fn (Application $app): StartSession => new StartSessionWhenNeeded(
            $app->make(SessionManager::class),
            static fn (): CacheFactory => $app->make(CacheFactory::class),
        ));

        // Read when it is asked for, so a test or a command can set the settings first.
        $this->app->bind(DatabaseClient::class, static fn (Application $app): DatabaseClient => new DatabaseClient(
            $app->make(Factory::class),
            self::setting('brewless.databases.url'),
            self::setting('brewless.databases.environment'),
            self::setting('brewless.databases.key'),
            (int) config('brewless.databases.timeout', 15),
            (int) config('brewless.databases.connect_timeout', 5),
        ));

        $this->app->bind(CapacityClient::class, static fn (Application $app): CapacityClient => new CapacityClient(
            $app->make(Factory::class),
            self::setting('brewless.capacity.url'),
            self::setting('brewless.capacity.environment'),
            self::setting('brewless.capacity.key'),
            (int) config('brewless.capacity.timeout', 10),
            (int) config('brewless.capacity.connect_timeout', 5),
            array_values(array_map(intval(...), (array) config('brewless.capacity.retry_milliseconds', [500, 1000, 2000]))),
        ));
        $this->app->bind(CapacityApi::class, CapacityClient::class);

        // Malware Protection for the application's disks, behind the Antivirus facade. Read when it is asked for.
        $this->app->bind(ScanRequests::class, static fn (Application $app): ScanRequests => new ScanRequests(
            $app->make(Factory::class),
            self::setting('brewless.malware.url'),
            self::setting('brewless.malware.environment'),
            self::setting('brewless.malware.key'),
            (int) config('brewless.malware.timeout', 10),
            (int) config('brewless.malware.connect_timeout', 5),
            array_values(array_map(intval(...), (array) config('brewless.malware.retry_milliseconds', [500, 1000, 2000]))),
        ));
        $this->app->bind(AntivirusApi::class, static fn (Application $app): Antivirus => new Antivirus(
            $app->make(Filesystems::class),
            $app->make(ScanRequests::class),
            self::setting('brewless.malware.staging_prefix') ?? 'incoming/',
        ));

        // Publishing to the edge, behind the Edge facade. Read when it is asked for.
        $this->app->bind(EdgeClient::class, static fn (Application $app): EdgeClient => new EdgeClient(
            $app->make(Factory::class),
            self::setting('brewless.edge_publish.url'),
            self::setting('brewless.edge_publish.environment'),
            self::setting('brewless.edge_publish.key'),
            (int) config('brewless.edge_publish.timeout', 10),
            (int) config('brewless.edge_publish.connect_timeout', 5),
            array_values(array_map(intval(...), (array) config('brewless.edge_publish.retry_milliseconds', [500, 1000, 2000]))),
        ));
        $this->app->bind(EdgeApi::class, static fn (Application $app): Edge => new Edge(
            $app->make(EdgeClient::class),
            $app->make(Dispatcher::class),
            $app->make(CacheRepository::class),
            $app->make(EdgeData::class),
        ));

        // The database at the edge (`edge.data`): rows go through the outbox and are sent with a token
        // Brewless hands out, so without the edge key nothing is written or sent.
        $this->app->bind(EdgeSql::class, static fn (Application $app): EdgeSql => new EdgeSql($app->make(Factory::class)));
        $this->app->bind(EdgeData::class, static fn (Application $app): EdgeData => new EdgeData(
            $app->make('db'),
            $app->make(Dispatcher::class),
            $app->make(EdgeClient::class)->configured(),
        ));
    }

    /**
     * Laravel keeps failed jobs in a table, and where the application names
     * no database it looks for that table in a SQLite file. An application
     * without a database has neither: counting its failed jobs, or keeping
     * one, fails on a file that is not there (seen on refero-ict, at the
     * status check of every deploy). Such an application keeps no failed jobs.
     */
    private function keepNoFailedJobsWithoutDatabase(): void
    {
        if (! in_array(config('queue.failed.driver'), ['database', 'database-uuids'], true)) {
            return;
        }

        $name = config('queue.failed.database') ?? config('database.default');
        $connection = is_string($name) ? config('database.connections.'.$name) : null;

        if (! is_array($connection) || ($connection['driver'] ?? null) !== 'sqlite' || ! empty($connection['url'])) {
            return;
        }

        $file = $connection['database'] ?? null;

        if (! is_string($file) || $file === '' || str_contains($file, ':memory:') || str_contains($file, 'mode=memory') || file_exists($file)) {
            return;
        }

        config(['queue.failed.driver' => 'null']);
    }

    /**
     * The redis connections speak TLS to the cache of the environment and
     * trust only the certificate of its cluster. The host is an address on
     * the Private Network, which no certificate names, so the name is not
     * checked; the certificate itself is.
     */
    private function trustRedisCertificate(): void
    {
        $encoded = self::setting('brewless.redis.ca');
        $pem = $encoded === null ? false : base64_decode($encoded, true);

        if (! is_string($pem) || ! str_contains($pem, 'BEGIN CERTIFICATE')) {
            return;
        }

        // Written once per certificate: a container keeps its files between requests while it runs.
        $file = sys_get_temp_dir().'/brewless-redis-'.substr(hash('sha256', $pem), 0, 16).'.pem';

        if (! is_file($file)) {
            file_put_contents($file, $pem, LOCK_EX);
        }

        $context = ['stream' => ['cafile' => $file, 'verify_peer' => true, 'verify_peer_name' => false]];
        $nodes = self::redisNodes();

        foreach ((array) config('brewless.redis.connections') as $connection) {
            if (! is_string($connection) || ! is_array($single = config('database.redis.'.$connection))) {
                continue;
            }

            if ($nodes === []) {
                config(['database.redis.'.$connection.'.scheme' => 'tls', 'database.redis.'.$connection.'.context' => $context]);

                continue;
            }

            // A cache in cluster mode: the connection becomes a cluster of every node, with the
            // connection's own user and password. Laravel takes a name from `clusters` once it is
            // gone from the single connections.
            config([
                'database.redis.clusters.'.$connection => [
                    ...array_map(static fn (array $node): array => ['host' => $node['host'], 'port' => $node['port'], 'scheme' => 'tls'], $nodes),
                    'options' => array_filter([
                        'username' => $single['username'] ?? null,
                        'password' => $single['password'] ?? null,
                        'context' => $context,
                    ], static fn (mixed $value): bool => $value !== null && $value !== ''),
                ],
                'database.redis.options.cluster' => 'redis',
            ]);

            $connections = (array) config('database.redis');
            unset($connections[$connection]);
            config(['database.redis' => $connections]);
        }
    }

    /**
     * The nodes of a cache in cluster mode, from `BREWLESS_REDIS_NODES`.
     *
     * @return list<array{host: string, port: int}>
     */
    private static function redisNodes(): array
    {
        $nodes = [];

        foreach (explode(',', (string) config('brewless.redis.nodes', '')) as $node) {
            [$host, $port] = array_pad(explode(':', trim($node), 2), 2, '6379');

            if ($host !== '' && ctype_digit($port)) {
                $nodes[] = ['host' => $host, 'port' => (int) $port];
            }
        }

        return $nodes;
    }

    /**
     * The middleware a page without a session goes without: the session, the errors it carries, and the
     * CSRF check, by the name it has in Laravel 13 (PreventRequestForgery) and 12 (ValidateCsrfToken).
     *
     * @return list<class-string>
     */
    public static function sessionMiddleware(): array
    {
        return array_values(array_filter([
            StartSession::class,
            ShareErrorsFromSession::class,
            'Illuminate\\Foundation\\Http\\Middleware\\PreventRequestForgery',
            'Illuminate\\Foundation\\Http\\Middleware\\ValidateCsrfToken',
        ], class_exists(...)));
    }

    /**
     * PostgreSQL and MySQL connections try a query again for a while after
     * their connection went away (see RetriesLostConnections). An application
     * that made a connection class of its own for a driver keeps it.
     */
    private function retryLostConnections(): void
    {
        foreach (['pgsql' => PostgresConnection::class, 'mysql' => MySqlConnection::class] as $driver => $class) {
            if (Connection::getResolver($driver) === null) {
                Connection::resolverFor($driver, static fn (mixed $pdo, string $database, string $prefix, array $config): Connection => new $class(self::handedOver($pdo, $config), $database, $prefix, $config));
            }
        }
    }

    /**
     * A persistent connection is checked for a transaction an earlier request
     * left open, when it is first used (see PersistentConnections).
     *
     * @param  array<array-key, mixed>  $config
     */
    private static function handedOver(mixed $pdo, array $config): mixed
    {
        if (($config['options'][PDO::ATTR_PERSISTENT] ?? false) !== true) {
            return $pdo;
        }

        if ($pdo instanceof PDO) {
            return PersistentConnections::fresh($pdo);
        }

        return $pdo instanceof Closure ? static fn (): PDO => PersistentConnections::fresh($pdo()) : $pdo;
    }

    private static function setting(string $key): ?string
    {
        $value = config($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * An application with a `config/brewless.php` of its own names only what
     * it changes: every setting it leaves out keeps the value from this package.
     */
    private function fillInDefaults(): void
    {
        $defaults = require __DIR__.'/../config/brewless.php';

        foreach (['ops', 'edge', 'preview', 'queue', 'redis', 'databases', 'capacity', 'malware', 'edge_publish', 'edge_data', 'database', 'mail'] as $section) {
            config(['brewless.'.$section => array_replace($defaults[$section], (array) config('brewless.'.$section))]);
        }
    }

    public function boot(): void
    {
        $this->publishes([__DIR__.'/../config/brewless.php' => config_path('brewless.php')], 'brewless-config');

        // Not behind runningInConsole(): `brewless command` runs a command over HTTP, on the
        // ops route, where that is false. Registering only tells Artisan the name; the command
        // itself is built when it runs.
        // The same goes for brewless:redirects, brewless:publish and brewless:mcp, which run as release commands.
        $this->commands([SleepCommand::class, PublishCommand::class, RedirectsCommand::class, McpCommand::class, EdgeDataCommand::class]);

        // The outbox of the database at the edge, for an application that publishes rows to it:
        // `php artisan vendor:publish --tag=brewless-edge-data`.
        $this->publishesMigrations([__DIR__.'/../database/migrations/create_brewless_edge_outbox_table.php.stub' => database_path('migrations/'.date('Y_m_d_His').'_create_brewless_edge_outbox_table.php')], 'brewless-edge-data');

        // The tinker `brewless tinker` runs: the value of the last expression is printed. Only with laravel/tinker.
        if (class_exists(TinkerCommand::class)) {
            $this->commands([TinkerLineCommand::class]);
        }

        // `@webmcp` in a layout: the WebMCP tools of WebMcp, and the script that registers them.
        // Only where the application renders Blade.
        $this->callAfterResolving('blade.compiler', static function (object $blade): void {
            if (method_exists($blade, 'directive')) {
                $blade->directive('webmcp', static fn (): string => '<?php echo app(\\'.WebMcp::class.'::class)->render(); ?>');
            }
        });

        // The agent skills of resources/boost/skills, for a project without Laravel Boost (which finds them
        // by itself): .agents/skills is read by Codex, Amp, OpenCode, Zed and others, .claude/skills by Claude Code.
        $skills = __DIR__.'/../resources/boost/skills';
        $this->publishes([$skills => base_path('.agents/skills')], 'brewless-skills');
        $this->publishes([$skills => base_path('.claude/skills')], 'brewless-skills-claude');

        // Every job this application queues is signed with a key derived from the
        // application key (JobSignature::key()), so a queue trigger of the provider
        // can run it without a secret of its own. Every container has that key,
        // also the one that serves visitors and has no ops secret.
        $this->app->afterResolving('queue', function (QueueManager $queues): void {
            $queues->extend('sqs', static fn (): SignedSqsConnector => new SignedSqsConnector);
            $queues->extend('database', fn (): SignedDatabaseConnector => new SignedDatabaseConnector($this->app['db']));
        });

        // The `storage` cache keeps its values in a bucket; this one takes locks too, on the container's own disk.
        // Laravel 13 brought that cache; Laravel 12 has no StorageStore, so nothing to extend there.
        $this->app->afterResolving('cache', function (CacheManager $cache): void {
            if (! class_exists(StorageStore::class)) {
                return;
            }

            $cache->extend('storage', function (Application $app, array $config): Repository {
                /** @var CacheManager $this */
                return $this->repository(new LockingStorageStore(
                    $app['filesystem']->disk($config['disk'] ?? null),
                    (string) ($config['path'] ?? ''),
                    $this->getPrefix($config),
                    (string) ($config['lock_path'] ?? storage_path('framework/cache/locks')),
                    $this->getSerializableClasses($config),
                ), $config);
            });
        });

        // A copy of every mail sent, when the environment keeps them.
        if (MailCopies::configured()) {
            Event::listen(MessageSent::class, [MailCopies::class, 'keep']);
        }

        // First of all middleware: the host decides a lot further down, so it is put back before anything reads it.
        // Prepended in reverse: the edge's hostname first, then crawlers sent away from the addresses outside the
        // edge (it needs to know whether the edge secret held, and the test address as it arrived), then the test address.
        // Before those, and so outside every middleware of the application: the edge cache looks at the
        // answer as it leaves, with every cookie and header the application gave it.
        $kernel = $this->app->make(Kernel::class);
        $kernel->prependMiddleware(CacheAtEdge::class);
        $kernel->prependMiddleware(PreviewHost::class);
        $kernel->prependMiddleware(LeaveContainerAddress::class);
        $kernel->prependMiddleware(TrustEdgeHost::class);

        // Routes that go without a session: Route::withoutSession(fn () => ...) around a group, or
        // ->withoutSession() on one route. The edge may keep what they answer.
        Router::macro('withoutSession', function (Closure|array|string $routes): void {
            /** @var Router $this */
            $this->withoutMiddleware(BrewlessServiceProvider::sessionMiddleware())->group($routes);
        });
        RoutingRoute::macro('withoutSession', function (): RoutingRoute {
            /** @var RoutingRoute $this */
            return $this->withoutMiddleware(BrewlessServiceProvider::sessionMiddleware());
        });

        // What became of each mail, from the provider's topic. Believed on its signature, not on a secret:
        // the container that serves visitors, which this reaches, has none.
        if (is_string(config('brewless.mail.events.topic')) && config('brewless.mail.events.topic') !== '') {
            Route::post('/_ops/mail-events', MailEventsController::class)->name('brewless.ops.mail-events');
        }

        // Where a vulnerability is reported. A route or a file of the application's own comes first: its
        // routes load after this one and take the same address over, and public/ is served before Laravel.
        Route::get('/.well-known/security.txt', SecurityTxtController::class)
            ->withoutMiddleware(BrewlessServiceProvider::sessionMiddleware())
            ->name('brewless.security-txt');

        // Machine traffic from a release and from the provider's triggers: no
        // session, no CSRF, no domain. Without the secret they do not exist.
        Route::middleware(EnsureOpsSecret::class)->group(function (): void {
            Route::post('/_ops/migrate', [OpsController::class, 'release'])->name('brewless.ops.release');
            Route::post('/_ops/schedule', [OpsController::class, 'schedule'])->name('brewless.ops.schedule');
            Route::post('/_ops/queue', [OpsController::class, 'queue'])->name('brewless.ops.queue');
            Route::post('/_ops/queue/retry', [OpsController::class, 'retryFailed'])->name('brewless.ops.queue.retry');
            Route::post('/_ops/command', [OpsController::class, 'command'])->name('brewless.ops.command');
            Route::get('/_ops/status', [OpsController::class, 'status'])->name('brewless.ops.status');
            // What the scanner of Malware Protection found in the application's buckets, forwarded by Brewless.
            Route::post('/_ops/malware', MalwareFindingsController::class)->name('brewless.ops.malware');
            // A trigger of the provider can only post a body to the root of a container.
            Route::post('/', [OpsController::class, 'trigger'])->name('brewless.ops.trigger');
        });
    }
}
