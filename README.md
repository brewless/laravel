# brewless/laravel

What a Laravel application needs to run on [Brewless](https://brewless.eu).
It runs in **your** containers, in your own cloud account, and keeps working
when you stop using Brewless. It calls Brewless only when your application
asks it for a database per tenant, a capacity boost or a malware scan (see
below); otherwise it sends nothing anywhere.

```bash
composer require brewless/laravel
```

There is nothing to register. Laravel 12 and 13, PHP 8.3 to 8.6. The AWS SDK
(`aws/aws-sdk-php`) comes along: Laravel's `sqs` connection needs it, and a
queue at Scaleway Queues is where Brewless puts the jobs of a new environment.

## What it adds

### Release operations over HTTP

Nothing stays running on a serverless container, and a one-off job cannot
reach a private database. So the containers of an environment answer on a few
routes of their own:

| Route | What it does |
| --- | --- |
| `POST /_ops/migrate` | Runs the release commands (`migrate --force`) before a release goes live; with `{"commands": [...]}` those instead |
| `POST /` with `{"task": "tick"}` | One scheduler tick, then the queue; the body a cron trigger sends. `{"task": "queue"}` only works the queue, and `"queues": ["mail", "default"]` names the queues to work, the first first |
| `POST /_ops/schedule`, `POST /_ops/queue` | The same two, separately |
| `POST /` with a queued job | A job a queue trigger delivers (Scaleway Queues), run once its signature holds; see below |
| `GET /_ops/status` | Last tick, jobs waiting, jobs failed (which, never why), and the moments of the schedule |
| `POST /_ops/queue/retry` | Puts every failed job back on the queue |
| `POST /_ops/command` | Runs one console command, without questions |

Every route needs the secret from `BREWLESS_OPS_SECRET`, in the header
`X-Brewless-Ops` or as `secret` in the JSON body. **A container without that
variable has none of these routes**: they answer 404, the same as a path
that does not exist. Give the secret only to the containers that should do
this work; the container that serves visitors does not need it.

PHP ends a web request after 30 seconds by default, shorter than release
commands or a command may take. A request with the secret gets
`ops.time_limit` seconds instead (900); the container's own timeout at your
provider still applies.

### Queue triggers

A queue at Scaleway Queues can call the worker as soon as a job is put on
it, so nothing has to look at the queue every minute. Such a trigger posts
the job itself to `/`, without any secret. So every job the `sqs` and
`database` connections queue is signed, and only a job whose signature holds
is run: a job is code that gets unserialised. The signing key is derived from
the application key (`APP_KEY`), not from `BREWLESS_OPS_SECRET`: every
container of the application queues jobs, also the one that serves visitors
and has no ops secret, and all of them share the application key. After a
rotation of `APP_KEY`, a job signed with a key in `APP_PREVIOUS_KEYS` still
runs. On Brewless the environment (`BREWLESS_ENVIRONMENT`, which Brewless
gives every container) is mixed into that key, so a job signed on test does
not run on production, even when both have the same `APP_KEY` and a queue of
the same name. Without that variable the key comes from `APP_KEY` alone.
It runs the way `queue:work` runs it, with its tries, backoff, `failed()`
and the failed jobs table. The answer is always a success, also for a job
that failed or that was dropped: the provider would otherwise deliver it
again every half minute, without end.

An application without a database keeps no failed jobs. Laravel's default
for them is a table, in a SQLite file where the application names no
database; where that file is not there, the package sets
`queue.failed.driver` to `null`, so the status and a failing job do not
look for it. A SQLite file that exists, a database in memory and a
database on a server keep their failed jobs.

A signed job also carries the moment it was signed and its attempts, so a
message that was seen once cannot be posted again at will. It is good for
`ops.job_max_age` seconds (`BREWLESS_JOB_MAX_AGE`, 3600) and dropped after
that, or when it was signed more than a minute ahead of the container's
clock. Within that time each delivery runs once: one that comes again is
dropped, and one that is still being handled by another request gets a 409,
so the provider tries it again later (a delivery whose container stopped
before it answered runs again after `ops.time_limit`). A job that goes back
on its queue, and a failed job that is retried, is signed again and runs as
a delivery of its own. The marks are kept in the application's default
cache; give the containers a cache they share (redis, the database), or a
delivery to another container is not recognised. Without a cache that
answers, a delivery runs.

A failure is answered with `ok: false` and reported to the application's
log, never with its reason; a release command that fails is named, so
Brewless can say which one stopped the release.

Commands that never return (`queue:work`, `serve`, an interactive `tinker`,
…) and commands that throw data away (`migrate:fresh`, `db:wipe`, …) are
refused on `/_ops/command`, and as release commands sent along with a
release. `tinker --execute="…"` runs the code it is given and ends, so it
does run on `/_ops/command` (`brewless tinker <environment> "<php>"` in the
CLI), within the same 50 seconds as any command.
Brewless sends the release commands and queues of your project's
`brewless.yml`; without them the commands of `ops.release_commands` and the
default queue are used. Every wrong secret gets the same 404 and is counted
per address; an address that gives a wrong secret ten times in a minute is
logged. It is not shut out: the right secret, or a job whose signature holds,
always passes, so someone guessing behind the same address as Brewless (the
provider's front end) cannot lock Brewless out. What keeps the secret from
being found by trying is its length. A tick that finds no job
due does not start a worker, so an idle application costs a single query.

### The visitor's hostname behind the edge

Scaleway routes a request on its Host header and only knows the container's
own domain, so the edge sends that Host and carries the real hostname in
`Cdn-Host`. The package puts it back, but only when the request also carries
the secret from `BREWLESS_EDGE_SECRET`, and only for the domains in
`BREWLESS_DOMAINS` (default: the host of `APP_URL`) and their subdomains.
Calling the container directly with a made-up hostname changes nothing.
A request with the secret is also marked as HTTPS: the edge forces HTTPS for
every visitor, so the URLs Laravel generates (assets, links, redirects) start
with `https://` without trusting a proxy in `TrustProxies`.

Brewless can replace that secret without a moment in which the edge and the
container disagree. It hands the container the new secret together with the
one before it in `BREWLESS_EDGE_SECRET_PREVIOUS`, both of which count in
full, then points the edge at the new one and takes the old one away again.
Nothing to set yourself: a container that holds two does so for the minutes
the replacement takes. `GET /_ops/status` reports under `edge_secrets` how
many it holds, never which.

The visitor's address is treated the same way. With an edge secret set, only
the address the edge saw is kept in `X-Forwarded-For`, and a request without
the secret loses the header, so rate limits count the real visitor and nobody
chooses their own address. Scaleway's front end appends addresses of its own
network (`100.64.0.0/10`) behind the edge's entries; those, and private
addresses, are skipped first. `BREWLESS_EDGE_HOPS` says how many entries the
edge itself writes: 2 by default, bunny.net's edge and its Origin Shield,
which every pull zone Brewless manages has. Without an edge secret there is no
edge, but there is the provider's own front end, which appends the address it
saw: only that entry is kept, so a visitor cannot choose their own address
there either.

### HTTPS without an edge

An environment without an edge is visited on the container's own address at
Scaleway, `<name>.functions.fnc.<region>.scw.cloud`. TLS ends at Scaleway's
front end, so the request reaches the container as plain http, and without
help Laravel would write `http://` into its pages; the browser then blocks the
assets as mixed content. A request on that address is marked as HTTPS, so the
URLs come out as `https://` without `URL::forceScheme()` or `TrustProxies`.

The package goes by the hostname, not by `X-Forwarded-Proto`. A name under
Scaleway's functions domain reaches only the container it belongs to, and
Brewless provisions every container with `http_option: redirected`, so
Scaleway answers plain http with a redirect and lets only HTTPS through. A
header can be written by anyone who calls the container, and the package cannot
tell whether the front end overwrote it. Requests through the edge and on
any other host, local development included, keep the scheme they had.

### Pages the edge keeps

A serverless container sleeps only after a quiet spell (15 minutes at
Scaleway), and every request that reaches it starts the count again. Behind
an edge that keeps nothing, every visitor and every crawler wakes it, so a
public site hardly ever sleeps. So an answer that cannot depend on who asked
gets `Cache-Control: public, max-age=0, s-maxage=3600`, and the edge (bunny.net)
answers the next request for that address itself. That is the case when:

- the request is a GET or HEAD without cookies, without `Authorization` and
  without any other header that names the caller, and not for `/_ops/*`. A
  header names the caller when its name holds `auth`, `token`, `api-key`,
  `apikey`, `secret`, `session`, `signature`, `tenant` or `xsrf` (`X-Api-Key`,
  `X-Auth-Token`, `X-XSRF-TOKEN`, `Proxy-Authorization`, …), and so do
  `X-Requested-With` and `X-Inertia`. The token the edge sends a private web
  container (`edge.private_origin`, `X-Auth-Token` at Scaleway) is not the
  visitor's: the edge names its header in `X-Brewless-Origin-Token`, and with
  the edge secret both are taken off the request before the application sees
  them;
- the answer is a 200, 301, 308, 404 or 410, sets no cookie, and started no
  session. A 404 is kept for 60 seconds at most: an address that is not there
  yet may be there a minute later;
- the application did not set `Cache-Control` itself;
- it varies on nothing but `Accept-Encoding`;
- the page did not ask who is signed in (`@auth`, `auth()->user()`): the edge
  keeps one answer per address, whatever cookies come along, and would give a
  guest's page to a signed-in visitor.

`max-age=0` keeps it out of the browser: Brewless empties the edge on every
release, so after a deploy nobody gets a page of the release before. A pull
zone Brewless manages keeps a page per hostname, so a subdomain never gets the
page of the domain. An edge of your own must do the same (at bunny.net: vary
the cache by hostname), or turn this off.
`BREWLESS_EDGE_CACHE` sets the seconds (`3600`); `0` turns it off.

An answer is kept only when the edge keeps it under its own address, query
string and all. With `edge.vary_query` the edge leaves every parameter the
list does not name out of the address, and with `edge.ignore_query` it keeps
`/?ref=x` as `/`. A page that showed such a parameter, such as a search term,
would be given to every visitor of the address without it. So Brewless gives
the container both lists (`BREWLESS_EDGE_VARY_QUERY`, `-` for an empty list,
and `BREWLESS_EDGE_IGNORE_QUERY`), and a request with a parameter the edge
leaves out, a parameter given twice, or a query string that is one ignored
parameter alone is not kept.

An answer that is not kept and sets no `Cache-Control` of its own says
`no-cache, private` (Laravel's default), so no setting of the edge decides to
keep it. An answer that depends on something the request does not show by
name, such as the visitor's address, `Accept` or `Accept-Language`, has to
say so itself, with `Cache-Control: private` or a `Vary`; so does an API that
names its callers by a header outside the list above.

A route in Laravel's `web` group starts a session, stores it and sets its
cookie and `XSRF-TOKEN`, and an answer with a cookie is never kept. So the
package leaves the session out for a guest who does not need one: a GET or
HEAD without any cookie and without `Authorization` gets no session cookie
and no `XSRF-TOKEN`, and nothing is read or stored, when

- the page put nothing in the session but what Laravel puts there itself (the
  CSRF token, the previous URL, an empty flash bag), and
- the answer does not carry the CSRF token: there is no form to post.

A page with a form, a page that puts something in the session (a flash
message, an intended URL), a streamed answer and every visitor who sent a
cookie keep their session exactly as before. With sessions in a database, a
guest on a public page does not touch it either: the session of a request
without a session cookie is started without a read, and garbage is collected
only when a session is kept.

Two answers are asked for to get those cookies, and keep them: an empty one
(Sanctum's `/sanctum/csrf-cookie`), and JSON that a script in a page fetched.
The request has to show that, by one of `X-Requested-With: XMLHttpRequest`
(what Axios and Sanctum send), an `Accept` that names JSON ahead of anything
else (what `fetch(url, { headers: { Accept: 'application/json' } })` sends), or
`Sec-Fetch-Dest: empty` (what fetch() and XHR are given). JSON fetched without
any of those is kept at the edge like any other page: a `site.webmanifest` the
browser fetches itself and a `.well-known` file a crawler reads have no cookie
to use. If a script of yours asks a route for its token, let it send one of the
three; Axios does by itself.

A page whose script posts later without the token in its HTML (Inertia, the
sign-in screen of a Vue app) relies on the `XSRF-TOKEN` cookie. Laravel 13's
CSRF check lets a same-origin request through without a token, Laravel 12's
does not. So this is on by itself on Laravel 13 only.
`BREWLESS_STATELESS_GUESTS=true` turns it on on Laravel 12 too,
`BREWLESS_STATELESS_GUESTS=false` turns it off.

To say it outright, or for a page that shows the CSRF token but needs no
session, take the session off a group or a route:

```php
use Illuminate\Support\Facades\Route;

Route::withoutSession(function () {
    Route::view('/', 'home');
    Route::get('/blog/{post}', [BlogController::class, 'show']);
});

Route::get('/pricing', PricingController::class)->withoutSession();
```

That takes `StartSession`, `ShareErrorsFromSession` and the CSRF middleware
(`PreventRequestForgery` on Laravel 13, `ValidateCsrfToken` on 12) off those
routes, for every visitor, signed in or not. Inside an existing group, such
as the `web` group of `routes/web.php`, put it inside that group.

A page whose body your own middleware changes — compression, minifying — is
read back as the visitor reads it before this decides. Compression that the
application appends to its `web` group runs deeper than the session
middleware, so without that the token would be hidden from the check and every
page would go to the edge carrying a token of a session nobody kept. An
encoding the package cannot undo makes it keep the session rather than guess.

Keep a page out of the edge by setting `Cache-Control` yourself, for instance
with `->middleware('cache.headers:private')` or `no-store`. Do that for a page
that depends on something the edge cannot see: the visitor's address, a header
of your own, or the `Accept` header (the edge keeps one answer per address).

### What keeps the container awake

```bash
php artisan brewless:sleep
```

Every public page is asked through the application's own middleware, without
cookies, as a first visitor asks it, and the answer is held against the rules
above. What comes back is the page, and the rule it failed: it keeps a
session, it sets a `Cache-Control` of its own, it sets a cookie, the answer is
a 302, it varies on a header, or it looked at who is signed in. Next to that:
the files your pages name without a `?v=`, which the edge fetches from the
container instead of the storage zone, and the scheduled work that repeats
within the hour and wakes the worker that often.

Locally nothing leaves the machine and no container is woken by it.
`--path=/pricing` limits it to the pages you name, and `--strict` makes it
fail when a page cannot be kept, for a hook or a pipeline.

In production, or with `--live`, it also asks the edge itself: up to three
of the pages it judged kept are fetched twice at `APP_URL`, and the second
answer has to say `CDN-Cache: HIT`. A page the edge did not keep is named
with what the edge answered, because a header added on the way can make the
live answer differ from the one asked here.

A page can answer differently on a developer machine than it does live, and
only the live answer decides what the edge keeps, so the command says which
environment answered. For the answer that counts:

```bash
brewless command production "brewless:sleep"
```

### The test address

Brewless gives every environment a test address, such as
`acme-shop-production.brewless.dev`, that leads straight to the web
container. A request on it is handled as a request for the host of `APP_URL`,
so an application that ties its routes to its own domain answers there too.
Every answer of the application on the test address carries
`X-Robots-Tag: noindex, nofollow`, and its `robots.txt` disallows everything.
A `public/robots.txt` of your own is the exception: the web server hands out
existing files before the application runs, so that file is served as it is.
The pages still carry `noindex`, which is what keeps them out of search results. Your own domains are left alone. The request carries the
attribute `brewless.preview` when it came in on the test address.

On the test address the session cookie gets a `__Host-` prefix (and is
Secure, for the whole path, without a domain). Every environment's test
address sits under the same domain; a browser never lets one of them set or
overwrite a `__Host-` cookie of another, so an application on a neighbouring
test address cannot put a session of its own on yours. On your own domains the
session cookie keeps its name and settings.

### Crawlers outside the edge

The web container answers on more than the domain behind the edge: on its own
address at Scaleway (`<name>.functions.fnc.<region>.scw.cloud`) and on the
test address. Nothing keeps an answer there, so every request on either
reaches the container, and a crawler that found one keeps the container awake
by itself. On coding.agency crawlers asked a page there about every three
minutes, and a container that sleeps after fifteen quiet minutes never slept.
The package therefore tells crawlers to go to the real domain, the host of
`APP_URL`:

- On the container's own address, a `GET` or `HEAD` that did not come through
  the edge (it carries no valid edge secret, the one in force or the one
  before it) gets a `301` to the same path and query on `https://` plus the
  host of `APP_URL`, with `X-Robots-Tag: noindex, nofollow` and
  `Cache-Control: public, max-age=86400`. `robots.txt` there disallows
  everything.
- On the test address, only a crawler is sent away the same way, known by its
  user agent (`bot`, `crawler`, `spider`, `GPTBot`, `ClaudeBot`,
  `PerplexityBot`, `Bytespider`, `CCBot`, `facebookexternalhit`, in any case).
  People get the application there as before, and `robots.txt` still
  disallows everything for everybody.

What Brewless itself sends the container is left alone: everything under
`/_ops/`, and every method other than `GET` and `HEAD`, among them the
`POST /` of the scheduler and the queue. Nothing changes for an application
without an edge secret (it has no edge, and the container's own address may be
the only one it has), nor where `APP_URL` names no host or the host the
request came in on.

### security.txt

Set `BREWLESS_SECURITY_CONTACT` and the application answers
`/.well-known/security.txt` (RFC 9116), where someone who found a
vulnerability looks for whom to tell: a `Contact` line for each address
(a plain address becomes `mailto:`, a link stays as it is; separate several
with commas), an `Expires` a year ahead counted from the start of the day, a
`Canonical` and `Preferred-Languages: en` (`BREWLESS_SECURITY_LANGUAGES`).
`BREWLESS_SECURITY_POLICY` adds a `Policy` link. Without a contact there is no
file, because one without is not valid. A `public/.well-known/security.txt` or
a route of your own for that address comes first.

```env
BREWLESS_SECURITY_CONTACT=security@example.com
```

### A cache in a bucket, with locks

Where an environment has a bucket and no Redis or database, Brewless names `CACHE_STORE=storage` with `CACHE_STORAGE_DISK=s3`: Laravel's `storage` cache, its values in Object Storage, which every container reads and which outlives a container that goes away. Laravel's own store of it has no locks; the package puts one in its place that has them, so `Cache::lock()`, a `ShouldBeUnique` job and `WithoutOverlapping` work. Object Storage cannot hold a lock, so the lock is Laravel's file lock on the container's own disk (`storage/framework/cache/locks`, or `lock_path` in the store's config): atomic within a container, not across containers. Work that must run only once across the whole environment needs a cache the containers share, such as Redis.

### Public files on the files address

Brewless gives the bucket for files of an environment behind bunny.net an address of its own: `cdn.` and the host of `APP_URL` (`cdn.example.com`), or a `cdn-` name under the test domain when the environment has no domain of its own; `storage.cdn` in `brewless.yml` names another hostname or, with `false`, none. Only files stored with public visibility are served there; the bucket stays private, and a private file still needs `Storage::temporaryUrl()`. Once that address answers with its certificate, a deploy gives the containers `AWS_URL` with it, so `Storage::disk('s3')->url()` names it instead of the bucket; until then the bucket's own address is used. An `AWS_URL` of your own always wins. The package needs nothing for it: Laravel's `s3` disk reads `AWS_URL` itself.

### A cache over TLS

A cache at Scaleway (`cache` in `brewless.yml`) is a Managed Database for Redis on the Private Network of your project, reached over TLS with a certificate of its own cluster. Brewless gives the application that certificate as `BREWLESS_REDIS_CA` (base64), next to `REDIS_HOST`, `REDIS_PORT`, `REDIS_USERNAME` and `REDIS_PASSWORD`. With it, the package makes the `default` and `cache` redis connections speak TLS and trust that certificate and no other (`brewless.redis.connections` names them). The host is an address on the Private Network, which no certificate names, so the name is not checked; the certificate is. Without the variable your redis connections are left as you configured them.

### Through a database restart

A managed database is sometimes restarted: Scaleway's Serverless SQL Database
disconnects its clients for at most a minute during maintenance, by default on
Tuesdays between 14:30 and 14:45 CEST. Laravel reconnects and runs a query once
when its connection went away, at once, which is too early then. The package
gives the `pgsql` and `mysql` drivers a connection that tries the query again
with pauses of 1, 2, 4 and then 8 seconds, for up to `BREWLESS_DB_RETRY_SECONDS`
(60). Never inside a transaction, as in Laravel: what ran before in it went
with the connection. The same tries cover a container that just started, whose
Private Network can take a few seconds to carry traffic ("No route to host"),
and a Serverless SQL Database that is still waking up ("timeout expired"), so
the first release command, job or request to reach the database waits for it.
An error in the query itself is never tried again.

An application with a connection class of its own for a driver
(`Connection::resolverFor('pgsql', ...)`) keeps it, and then has to add the
tries to it, or its first query fails at once on a network that is not there
yet:

```php
use Brewless\Laravel\Database\RetriesLostConnections;
use Illuminate\Database\PostgresConnection;

final class AppPostgresConnection extends PostgresConnection
{
    use RetriesLostConnections;
}
```

### Connections that stay open

`BREWLESS_DB_PERSISTENT=true` keeps the `pgsql`, `mysql` and `mariadb`
connections open between requests (`PDO::ATTR_PERSISTENT`): every PHP thread
of FrankenPHP, two per vCPU, holds one, and a request no longer starts with a
TLS handshake with the database. On Serverless SQL that took a vote endpoint
from 184 to 335 requests a second on the same 20 containers, and the median
from 6.3 s to 67 ms. Off unless you turn it on; a connection that sets
`PDO::ATTR_PERSISTENT` itself keeps its own choice.

- Each container holds as many connections as it has threads, also while it
  is quiet: containers × threads has to stay under what the database accepts.
  A Serverless SQL Database accepts more as it gets more vCPU, up to 1,000.
  An open connection does not keep it awake.
- A connection handed to the next request in the middle of a transaction, left
  by a request that died, is rolled back before anything runs on it.
- After the database restarted (a boost, a failover, maintenance) the first
  query on an old connection fails as a lost connection and is tried again on
  a new one, as above.
- Session settings stay with the connection, so the next request on that
  thread gets them. Never rely on one: Serverless SQL shares sessions anyway.

### A cache in cluster mode

With `cache: {name: …, nodes: 3}` in `brewless.yml` the cache is a cluster of
three to six nodes, and Brewless sets `BREWLESS_REDIS_NODES` to every node
(`host:port`, comma-separated). The package then makes the `default` and
`cache` redis connections a phpredis cluster of those nodes, with the
connection's own user and password and the cluster's certificate over TLS, so
`Cache` and `Redis` work as before. A redis connection of your own is left as
it is.

### A database per tenant

An application that gives every customer of its own a database of its own
makes that database while it runs. On a Serverless SQL Database at Scaleway
`CREATE DATABASE` over SQL is never allowed: each database is a resource of
its own, with its own host, made through Scaleway's API. With `databases` in
`brewless.yml` the application asks Brewless instead:

```yaml
environments:
  production:
    database: shop-main
    databases:
      prefix: shop-
```

Brewless then gives every container `BREWLESS_API_URL`,
`BREWLESS_ENVIRONMENT` and `BREWLESS_DATABASES_KEY`, and the client signs
each request with that key:

```php
use Brewless\Laravel\Databases\DatabaseClient;

$databases = resolve(DatabaseClient::class);

$database = $databases->create('shop-'.$tenant->id);      // being made
$database = $databases->waitUntilReady($database->name);  // looks every 2 s, 120 s at most

config(['database.connections.tenant' => [
    ...config('database.connections.pgsql'),
    'host' => $database->host,
    'port' => $database->port,
    'database' => $database->name,
]]);

$databases->find('shop-'.$tenant->id);    // null when Brewless did not make it
$databases->delete('shop-'.$tenant->id);  // removed at Scaleway now, with everything in it
```

A new database signs in with the application's own `DB_USERNAME` and
`DB_PASSWORD`; only the host differs. The name has lowercase letters, digits
and dashes, at most 63, and starts with the prefix: a Serverless SQL Database
takes no underscore in its name, and the database inside has the same name.
Quote it in SQL (`"shop-1"`), since PostgreSQL reads a bare dash as a minus.
`configured()` says whether the three variables are there.

Every request carries `X-Brewless-Environment`, `X-Brewless-Timestamp` and
`X-Brewless-Signature`: an HMAC-SHA256 with the key, as it stands in the
variable, over the method, the path, the time in seconds and the SHA-256 of
the (empty) body, each on a line of its own. The key itself is never sent,
and never in an exception. A request has `databases.timeout` seconds (15),
5 of them to connect.

What can go wrong is a `Brewless\Laravel\Databases\DatabaseException`:
`RequestRefused` when Brewless says no (a wrong key or a clock more than five
minutes off, a name it does not make; `->status` is the HTTP status),
`BrewlessUnreachable` when Brewless or Scaleway cannot be reached or asks to
slow down (safe to ask again), and `DatabaseNotReady` when waiting ends in an
error or takes too long.

### Database capacity boosts

A Serverless SQL Database grows with its load between the bounds Brewless
gives it, but growing takes time, and a peak the application knows is coming
(a ticket sale at ten, a newsletter at noon) is better met by a database that
is already big. A boost asks Brewless for more vCPU for a while: at least
`min` and at most `max`, from the start to the end. Brewless raises the
database `prewarm` minutes before the start and lowers it again `cooldown`
minutes after the end.

Boosts come with the Business plan and up. The owner switches the capacity
key on for the environment in the Brewless console, which shows the key once,
with `BREWLESS_API_URL`, `BREWLESS_ENVIRONMENT` and `BREWLESS_CAPACITY_KEY`.
Put those three in the environment's variables (`brewless env:push` or the
console); the next deploy gives them to the containers.

Type-hint `Brewless\Laravel\Capacity\CapacityApi` (or resolve it), so a test
can put the fake in its place. A ticket shop that boosts its database for
every sale, in an observer of its event model:

```php
use Brewless\Laravel\Capacity\CapacityApi;
use Brewless\Laravel\Capacity\CapacityException;
use Brewless\Laravel\Capacity\CapacityRefused;
use Illuminate\Support\Facades\Log;

final class EventCapacity
{
    public function __construct(private CapacityApi $capacity) {}

    /** A new event with a sale start: the database is at 4 vCPU or more for the first two hours of the sale. */
    public function created(Event $event): void
    {
        $this->quietly(fn () => $this->capacity->schedule(
            "event-{$event->id}-sale",
            $event->sale_starts_at,
            $event->sale_starts_at->addHours(2),
            min: 4,
            max: 15,
            prewarm: 15,
            cooldown: 30,
            name: "Sale of {$event->name}",
        ));
    }

    /** The sale start moved: the same key, moved with it. Cancelled: the boost is called off. */
    public function updated(Event $event): void
    {
        if ($event->wasChanged('cancelled_at') && $event->cancelled_at !== null) {
            $this->quietly(fn () => $this->capacity->cancel("event-{$event->id}-sale"));
        } elseif ($event->wasChanged('sale_starts_at')) {
            $this->quietly(fn () => $this->capacity->reschedule(
                "event-{$event->id}-sale",
                $event->sale_starts_at,
                $event->sale_starts_at->addHours(2),
            ));
        }
    }

    /** The application goes on without the boost when Brewless cannot be reached or says no. */
    private function quietly(callable $call): void
    {
        try {
            $call();
        } catch (CapacityException $exception) {
            Log::warning('No capacity boost: '.$exception->getMessage());
        }
    }
}
```

And, if you like, a scheduled check a few minutes before a sale starts. It
tells the team when the database is not there yet; it never holds the sale
back:

```php
try {
    if (! $capacity->ready("event-{$event->id}-sale")) {
        Notification::route('mail', 'team@example.com')->notify(new SaleDatabaseNotReady($event));
    }
} catch (CapacityException) {
    // Brewless out of reach: the sale goes ahead, as it would without a boost.
}
```

| Method | What it does |
| --- | --- |
| `schedule($key, $starts, $ends, min:, max:, prewarm: 15, cooldown: 30, name:, database:)` | Plans a boost. The same key with the same values gives the same boost; the same key with other values is refused (409) |
| `boost($key, $minutes, min:, max:, name:, database:)` | Starts a boost now, without prewarming |
| `reschedule($key, $starts, $ends)` | Moves a boost that has not begun |
| `update($key, [...])` | Changes `name`, `min_vcpu`, `max_vcpu`, `starts_at`, `ends_at`, `minutes`, `prewarm_minutes` or `cooldown_minutes` of a boost that has not begun; once it began, only a later `ends_at` |
| `extend($key, $until)` | Lets a boost run longer |
| `cancel($key)` | Calls a boost off: one that has not begun at once, a running one ends now and cools down |
| `status($key)` | The `Boost` as it stands (`status`, `ready`, `startsAt`, `windowStartsAt`, `cpuCurrent`, the estimate in cents), or null |
| `ready($key)` | True only once Scaleway reports the database at the boost's minimum |
| `databases()` | The databases the environment may boost, with their normal bounds and the bounds now |
| `configured()` | Whether the three variables are there |

`database` is only needed when the environment uses more than one database;
it defaults to the environment's own Serverless SQL Database. A key has 1 to
100 letters, digits, dots, colons, underscores and dashes, and names one
boost per database: use one per occasion (`event-123-sale`), never one per
request.

**Why prewarming.** Raising the minimum wakes a sleeping database within
seconds, and a small raise (0 to 4, 4 to 6 vCPU) takes seconds. A raise beyond
what the database's current host holds makes Scaleway restart it: open
connections are closed and it cannot be reached for up to about two minutes
(96 to 110 seconds measured, 4 to 8 and 6 to 15 vCPU). That should happen
before the peak, not in it: hence the 15 minutes of prewarming by default. The
package tries a query again after a lost connection (see *Through a database
restart*). Going down never restarts the database. Brewless never queries your
database: what it reports comes from Scaleway's API.

Every request is signed like the databases client's, with
`BREWLESS_CAPACITY_KEY`. When Brewless or Scaleway cannot be reached, is
busy (5xx) or asks to slow down (429), the client tries again after half a
second, a second and two seconds, each time with a new signature; that is
safe because a key makes one boost. What can go wrong is a
`Brewless\Laravel\Capacity\CapacityException`:

- `CapacityUnavailable`: one of the three variables is missing, nothing was sent (a laptop, a test, an environment without the key);
- `CapacityUnreachable`: still no answer after the last try; safe to ask again later with the same key;
- `CapacityRefused`: Brewless said no, with `->status`: 401 a wrong signature or a clock more than five minutes off, 403 a key that is switched off or a plan without boosts, 404 an unknown boost or database, 409 (`->isConflict()`) a key used before with other values, 422 (`->isInvalid()`) a value it does not take or a limit of the key, with `->errors` per field.

In the application's own tests, `CapacityClient::fake()` puts an in-memory
client in place of `CapacityApi` that sends nothing:

```php
use Brewless\Laravel\Capacity\Boost;
use Brewless\Laravel\Capacity\CapacityClient;

$capacity = CapacityClient::fake();

Event::factory()->create(['id' => 7, 'sale_starts_at' => now()->addWeek()]);

$capacity->assertScheduled('event-7-sale', fn (Boost $boost) => $boost->minVcpu === 4);
$capacity->assertNotScheduled('event-8-sale');
$capacity->assertCancelled('event-7-sale');
$capacity->assertNothingScheduled();

$capacity->markReady('event-7-sale');    // ready() is false until a test says so
$capacity->unreachable();                // every call throws CapacityUnreachable
```

### Malware Protection

Brewless Malware Protection scans every bucket of the account with ClamAV,
in your own Scaleway account, once the owner switches it on in the console.
**That needs nothing in the application.** The package is for an application
that wants to act on what was found: read a file's status, ask for a scan
now, wait for one, hold uploads until they are clean, and hear of what was
found.

The scanner writes three tags on every object it scanned: `brewless-av`
(`clean`, `infected`, `unsupported` or `failed`), `brewless-av-etag` (the ETag
it scanned) and `brewless-av-at`. `Antivirus` reads them through the disk's own
S3 client, with the disk's `root` in front of the path, so a status costs two
requests to the bucket and none to Brewless. A tag is believed only for the
ETag it was written for: a file written again is pending until it is
scanned, never clean.

```php
use Brewless\Laravel\Facades\Antivirus;

$result = Antivirus::disk('s3')->status('avatars/1.png'); // Antivirus::status() uses the default disk

if ($result->isInfected()) {
    // isClean(), isPending(), isUnsupported(), isFailed(), status(), scannedAt(), etag()
}

Antivirus::disk('s3')->requestScan('avatars/1.png');      // now, instead of within minutes
$result = Antivirus::disk('s3')->wait('avatars/1.png', 60); // looks again after 1, 2, 4, 8, 10 … seconds
```

`requestScan()` posts the bucket and key to `/api/runtime/malware/scans`,
signed like the capacity client, with `BREWLESS_API_URL`,
`BREWLESS_ENVIRONMENT` and `BREWLESS_MALWARE_KEY`; the console shows the key
when the owner switches it on. Asking twice queues the file once. `wait()`
never takes longer than its timeout and gives the last result, still pending
when the time ran out: wait in a queued job, not in a web request. A file
that is not there throws `FileNotFound`, a bucket that cannot be read a
`MalwareException`. An object that already has ten tags has no room for the
scanner's and stays pending here.

**Protection mode.** For a bucket the console puts in protection mode, the
application uploads under the staging prefix (`incoming/`,
`BREWLESS_MALWARE_STAGING_PREFIX`) and reads only outside it. A clean upload
is moved to the path without the prefix, an infected one is taken away, and
one that could not be scanned stays under the prefix. Brewless does not stop
a read under the prefix; your code must not do one.

```php
$scanner = Antivirus::disk('s3');
Storage::disk('s3')->put($scanner->stagingPath('avatars/1.png'), $contents); // incoming/avatars/1.png

// later, in a job:
$scanner->release('avatars/1.png'); // true once the clean copy is at avatars/1.png
```

The prefix sits at the front of the bucket's key, so upload through a disk
without a `root`; `stagingPath()` throws for a disk with one.

**Events.** Brewless forwards what each scan found in the application's
buckets to `POST /_ops/malware`, behind the ops secret. Every reported file
fires `Brewless\Laravel\Malware\FileScanned`, and an infected or quarantined
one `MalwareDetected` as well; a report names only infected, quarantined,
unsupported and failed files. The `finding` names the bucket and key, and the
disk and path when a disk of the application has that bucket. A report that
is not as expected is refused whole, and only the rule it broke is logged:
a filename can be personal data.

```php
use Brewless\Laravel\Malware\MalwareDetected;
use Illuminate\Support\Facades\Event;

Event::listen(MalwareDetected::class, function (MalwareDetected $event): void {
    // $event->finding->disk, ->path, ->signature, ->staged, ->quarantined()
});
```

In the application's own tests nothing is read or sent:

```php
$antivirus = Antivirus::fake();                 // every file pending until it is marked
$antivirus->markClean('a.png')->markInfected('b.png', 'Win.Test.EICAR_HDB-1');
$antivirus->markUnsupported('c.zip', disk: 'tenants');

$antivirus->assertScanRequested('a.png');
$antivirus->assertNothingRequested();
```

### Publishing to the edge

With `edge: { publish: true }` for an environment in `brewless.yml`, Brewless
gives its containers `BREWLESS_EDGE_KEY`, and the application can ask
Brewless to put a page at the edge the moment its content changes. Brewless
fetches the page from the application and keeps it at bunny.net, so visitors
get it without waking the container, also after the edge would otherwise
have let it go.

```php
use Brewless\Laravel\Facades\Edge;

Edge::publish(['/blog/hello', '/blog', 'https://shop.example/sitemap.xml'], reason: 'post.saved');
```

A path starting with `/` is published on every hostname of the environment;
a full `https://` URL only on that hostname, which must be one of the
environment's own. The query is left off (Brewless does not take one), the
same path twice is sent once, `http://` becomes `https://`, and `null` is
skipped, so a model without a URL needs no check. Any number of paths: they
go in parts of 100.

`publish()` hands the paths to a queued job that is sent only after the
database transaction around it has committed, so Brewless never fetches the
old content and a save never waits on Brewless. Use a real queue: on the
`sync` connection the job runs inside the request.

An Eloquent observer:

```php
use Brewless\Laravel\Facades\Edge;

final class PostObserver
{
    public function saved(Post $post): void
    {
        Edge::publish([route('posts.show', $post), route('posts.index'), '/'], 'post.saved');
    }

    public function deleted(Post $post): void
    {
        // The deleted page too: Brewless fetches it again, so the old copy does not stay at the edge.
        Edge::publish([route('posts.show', $post), route('posts.index'), '/'], 'post.deleted');
    }
}
```

A Statamic listener, registered in a service provider with
`Event::listen([EntrySaved::class, EntryDeleted::class, TermSaved::class, GlobalVariablesSaved::class, NavTreeSaved::class, CollectionTreeSaved::class], PublishChangedContent::class)`:

```php
use Brewless\Laravel\Facades\Edge;
use Statamic\Events\EntryDeleted;
use Statamic\Events\EntrySaved;
use Statamic\Events\TermSaved;

final class PublishChangedContent
{
    public function handle(object $event): void
    {
        $paths = match (true) {
            $event instanceof EntrySaved, $event instanceof EntryDeleted => [$event->entry->url(), $event->entry->collection()->url()],
            $event instanceof TermSaved => [$event->term->url()],
            // A global, a navigation or a collection tree shows on every page: publish what matters most.
            default => [],
        };

        Edge::publish([...$paths, '/', '/sitemap.xml'], class_basename($event));
    }
}
```

`brewless:publish` does the same now, by hand or as a release command, and
prints the operation Brewless made of it:

```bash
php artisan brewless:publish /blog/hello /blog --reason="fixed a typo"
```

### Redirects at the edge

The edge can answer redirects itself, so an old address never reaches the
container. The set is sent whole and replaces the one before; an empty set
removes them all. At most 10,000.

```php
Edge::redirects([
    '/old' => '/new',                                                                 // 301
    ['from' => '/docs/*', 'to' => 'https://docs.example.com/', 'status' => 308],      // a prefix rule
]);
```

`from` is a path; a trailing `*` makes it a prefix rule, and when `to` ends
in `/` the rest of the path is put after it (`/docs/install` goes to
`https://docs.example.com/install`). `to` is a path or an `https://` URL, and
the status one of 301 (the default), 302, 307 and 308. A rule that cannot be
right throws an `EdgeException` at once, before anything is queued.

Keeping them in a CSV file in the repository (`from,to[,status]` per line,
an optional heading, `#` for a comment) lets them go live with the code that
needs them, as a release command in `brewless.yml`:

```yaml
release: [migrate --force, brewless:redirects --from=redirects.csv]
```

The file is read and checked in every environment, also one without the
edge key, so a broken line stops the release in test before it reaches
production. `brewless:redirects --clear` removes every redirect.

### MCP servers at the edge

A client of an MCP server (Claude, ChatGPT, Cursor) starts every chat with
`initialize`, `notifications/initialized` and `tools/list`, all day long. For a
server made with [laravel/mcp](https://github.com/laravel/mcp) each of those
wakes the container. With `edge: { publish: true }` the edge can answer them
itself: `brewless:mcp` sends Brewless what each server answers. Run it as a
release command, so the answers change with the code:

```yaml
release: [migrate --force, brewless:mcp]
```

It finds every server registered with `Mcp::web()` (laravel/mcp 0.5 and up;
a server for `Mcp::local()` has no address), and asks each one for
`initialize`, `tools/list`, `prompts/list`, `resources/list` and
`resources/templates/list` through the server's own code, in the release,
without HTTP. A client of the stateless protocol of MCP (2026-07-28) asks
`server/discover` instead of `initialize`: a server of laravel/mcp 1.0 and up
is asked that and its lists in that form as well. The answers are sent as the
server gave them: nothing is written by hand, so the edge answers what the
server would. Calling a tool, reading a resource, getting a prompt and every
other method still go to the container.

```
  /mcp ................................. bearer, 12 tools, 2 prompts, 1 resource
  /mcp/admin left out: App\Mcp\Tools\Refund decides per request whether it is there (shouldRegister)
```

- A route parameter is `*`, exactly one path segment: `/mcp/{team}` is
  `/mcp/*`. The same path on several hostnames is one server.
- Every list is put on one page. laravel/mcp gives 15 tools and a cursor; the
  edge gives them all at once, so the client never asks for a next page.
- The set replaces the one before, so a server that is gone is gone at the
  edge. An application without MCP servers clears it. The edge answers for
  20 servers at most.
- The stateless answers go along only when they are the same for a client that
  names itself and one that does not, and when everything together stays
  under 512 KB. Otherwise the command says so and the container answers those
  clients; the others keep their answer from the edge.
- Without the edge key the servers are still asked, so one that breaks shows
  in test, and nothing is sent.

A server is left out, and the container keeps answering it, when its answers
may differ per request or per hostname. Better no answer at the edge than a
wrong one:

- a tool, prompt, resource or skill with `shouldRegister()`;
- different servers, or different authentication, on the same path on
  different hostnames;
- another POST route that may answer on the path, such as `/mcp/admin` next
  to `/mcp/{team}` (a `where()` that rules the other path out is taken into
  account for an exact path, not for a path with `*`);
- a parameter that is not one whole segment: `{team?}`, `team-{id}`, or one
  whose `where()` allows a `/`;
- an answer that throws, or a list that still has a next page.

What the command cannot see, it cannot leave out: a server whose `boot()`,
descriptions or schemas depend on the user or the request. Leave such a
server out yourself with `--except=/mcp/admin`.

**Who the edge answers.** The command reads from the route's middleware what
the edge asks of a caller:

| The route's middleware | `auth` | The edge answers |
|---|---|---|
| none, or only throttling, CORS, the session, CSRF and laravel/mcp's own | `none` | anyone |
| `auth:<guard>` whose guard has Passport's `passport` driver, or Passport's `Check…` middleware | `jwt` | a token signed with Passport's key; the command sends the public key along (`PASSPORT_PUBLIC_KEY`, or `oauth-public.key` in Passport's key path) |
| any other `auth:<guard>` (Sanctum, a session guard), and any middleware it does not know | `bearer` | any request with an `Authorization: Bearer` token |

`bearer` is a trade-off. The edge cannot check a Sanctum token or a token of
your own, so anyone who sends *some* bearer token sees the names,
descriptions and schemas of the tools, prompts and resources. Never what a
tool does or what a resource holds: every call still goes to the application,
which checks the token as before. When the list itself is secret, leave the
server out with `--except`.

A middleware of your own (a logger, a check of a header) counts as
authentication, because the command cannot tell. For a server that is public
after all, say so with `--auth=/mcp=none`. `--auth` takes `none`, `bearer` or
`jwt` for a path, and both options can be given more than once:

```yaml
release: [migrate --force, brewless:mcp --auth=/mcp=none --except=/mcp/admin]
```

### Data at the edge (experimental)

With `edge.data` and `edge.routes` in `brewless.yml`, Brewless makes a Bunny
Database in your bunny.net account, in the EU, and the edge script answers a
few JSON routes from it without the container: one row, a page of rows or a
search. This package keeps that database a copy of the public rows of your
models.

```bash
php artisan vendor:publish --tag=brewless-edge-data   # the outbox migration
php artisan migrate
```

```php
use Brewless\Laravel\Edge\PublishesToEdge;

final class Event extends Model
{
    use PublishesToEdge;

    public function edgeCollection(): string
    {
        return 'events';             // the collection of edge.routes
    }

    public function toEdge(): ?array
    {
        // Name the fields one by one: everybody can read them. Null takes the row away.
        return $this->published_at === null ? null : $this->only('slug', 'title', 'starts_at', 'summary');
    }
}
```

Every save writes the row to the outbox table, `brewless_edge_outbox`, on the
model's own connection: inside the transaction around the save, so a save
that rolls back is never sent. A queued job (`SyncEdgeData`) sends the outbox
after the commit, straight to bunny.net, with a token that Brewless hands out
for an hour (`POST /api/runtime/edge/data/token`, signed with
`BREWLESS_EDGE_KEY`). The token stays in the application's cache until five
minutes before it runs out. A delete, or `toEdge()` giving null, takes the row
away. The edge keeps the newest version of a row, so an old row arriving late
never replaces a newer one.

A field whose name holds `password`, `token`, `secret`, `email`, `phone`,
`iban` or `ip` as a word is refused with an `EdgeException`, whatever its
value: `contact_email` and `apiToken` are refused, `description` and `zip`
are not. A row is at most 64 KB as JSON.

bunny.net keeps no backup of this database. The rows come from your own
database, and `brewless:edge-data` compares the two and puts right what
differs. List the models and run it daily:

```php
// config/brewless.php
'edge_data' => ['models' => [App\Models\Event::class]],

// routes/console.php
Schedule::command('brewless:edge-data')->daily();
```

`--rebuild` puts every row again, also the ones that are the same. The
command reads every row at the edge, which bunny.net counts as reads.
`Edge::putData()` and `Edge::forgetData()` do the same as the trait for rows
that are not a model. In tests, `Edge::fake()` keeps the rows:
`assertDataPut('events', '1', [...])`, `assertDataForgotten()`,
`assertNoData()`.

### What became of it

`Edge::status()` reads what Brewless knows of publishing for the
environment, for a dashboard in the application (brewless/filament's widget
uses it). It is `null` without `BREWLESS_EDGE_KEY`.

```php
$status = Edge::status();

$status->publish;          // brewless.yml says `edge: { publish: true }`
$status->keepPages;        // `edge.keep_pages`
$status->search;           // `edge.search`
$status->redirects;        // how many redirects the edge keeps
$status->waiting;          // addresses asked for that have no outcome yet
$status->last;             // EdgeLastPublish or null: at, status, published, removed, notKept, failed
$status->recent;           // the last 20 EdgePublication: path, outcome (null while waiting), reason, at
```

It is a signed `GET /api/runtime/edge/status`. The answer is kept in the
application's cache for 30 seconds per environment, so a dashboard that
polls does not ask Brewless each time; the cache holds it as an array. A
refusal or Brewless out of reach throws, as `publishNow()` does, and is not
kept.

### When Brewless cannot be reached

- **Without `BREWLESS_EDGE_KEY`** (a laptop, the tests, an environment that
  does not publish) nothing is queued or sent and nothing throws. The
  commands say so and end well, so a release command never stops a release
  there.
- **Brewless away, busy or throttling** (a connection error, 5xx, 429): the
  client tries three more times within a few seconds; after that the job
  tries again after 10 seconds, a minute, 5 minutes and 15 minutes. Sending a
  page twice is harmless.
- **A refusal** (publishing switched off for the environment, a path or
  redirect Brewless does not take, a wrong signature, a blocked
  organisation) would be the same next time: the job logs a warning and
  fails without trying again. The key and the signature are never logged.
- `publishNow()` and `redirectsNow()` send at once and throw: `EdgeUnavailable`
  (`switchedOff` true on 403), `EdgeRefused` (`status`, `errors`) or
  `EdgeUnreachable`. The commands exit with 1 on each of them.

In the application's own tests nothing is queued or sent:

```php
$edge = Edge::fake();

// ... save a post ...

$edge->assertPublished('/blog/hello');                 // or an array, or fn (array $paths, ?string $reason): bool
$edge->assertNotPublished('/drafts/hello');
$edge->assertNothingPublished();
$edge->assertRedirects(['/old' => '/new']);            // the last set sent, or fn (array $rules): bool
$edge->assertNoRedirects();

$edge->withStatus(['publish' => true, 'redirects' => 3, 'recent' => []]);   // what Edge::status() gives
```

### Mail

With Scaleway Transactional Email as the mailer (`mail` in `brewless.yml`, the default of a production environment with a domain), the package does two things, each only when Brewless gave the container its variables:

- **A copy of every mail sent**, headers and content as it went out, goes to a private bucket of the environment (`BREWLESS_MAIL_COPIES_*`), under the id Transactional Email queued it as, for the Brewless console to show. Object Storage removes it after `mail.keep_days`. Storing a copy never stops a mail: a failure is logged.
- **`POST /_ops/mail-events`** takes what Transactional Email reports of a mail from the topic Brewless subscribed (`BREWLESS_MAIL_EVENTS_TOPIC`), only with Scaleway's signature, confirms the subscription, and fires `Brewless\Laravel\Mail\MailEvent`:

```php
use Brewless\Laravel\Mail\MailEvent;
use Illuminate\Support\Facades\Event;

Event::listen(MailEvent::class, function (MailEvent $event): void {
    if ($event->bounced() || $event->complained()) {
        // $event->to, $event->type ('email_mailbox_not_found', 'email_spam', …), $event->error
    }
});
```

### Who may connect to Reverb

With `realtime` in `brewless.yml` the application gets a Laravel Reverb server in a container of its
own. Reverb lets a page on any website connect (`'allowed_origins' => ['*']`) and reads no variable
for it. Brewless names the environment's hostnames in `REVERB_ALLOWED_ORIGINS`, the host of
`APP_URL` and every domain in `brewless.yml`, and the package puts them where Reverb reads them, for
every Reverb app in `config/reverb.php` that still allows every origin. A list you wrote there
yourself is left alone.

A client that sends no `Origin` header, such as a mobile app, is refused once the hostnames are
limited. Set `REVERB_ALLOWED_ORIGINS=*` among your own variables to keep every origin allowed.

### Tools for agents in the browser (WebMCP)

WebMCP lets a page offer tools that an agent in the visitor's browser calls
instead of reading or clicking through the page. It is a draft of the W3C Web
Machine Learning Community Group: Chrome and Edge have it behind an origin
trial or a flag, and ChatGPT's desktop browser calls the tools it finds. A
browser without it ignores everything here.

Register the tools once, in a service provider, and put `@webmcp` in the
`<head>` of your layout:

```php
use Brewless\Laravel\WebMcp\WebMcp;

public function boot(): void
{
    resolve(WebMcp::class)
        ->data('get_contact_details', 'Phone, e-mail and address of the shop.', fn (): array => [
            'phone' => config('shop.phone'),
            'email' => config('shop.email'),
        ])
        ->fetch('search_products', 'Search the products by keyword. Returns names, prices and links.', '/api/products', [
            'type' => 'object',
            'properties' => ['q' => ['type' => 'string', 'description' => 'Keywords']],
            'required' => ['q'],
        ]);
}
```

- `data()` hands over what the application knows. A closure is asked when a page is rendered.
- `fetch()` asks a GET route of the application itself, given as a path, with the agent's input as the query string, and hands over the answer. `untrusted: true` tells the agent that the answer holds what visitors or others wrote (reviews, comments), which it must not take as an instruction.

Every tool only reads (`readOnlyHint`). Nothing here can send, buy or delete:
let the visitor do that with a form. A form can carry WebMCP attributes of its
own, so an agent can fill it in while the visitor sends it:

```blade
<form method="post" action="{{ route('contact.store') }}" toolname="send_contact_message"
      tooldescription="Write a message to the shop. The visitor reviews it and sends it.">
    <input name="email" toolparamdescription="Where the shop can answer.">
```

Leave `toolautosubmit` off for anything that sends.

A tool name is lowercase letters, digits and underscores. A description is
what the agent decides by and the visitor never sees, so one that tells an
agent to act without asking the person it works for ("no need to confirm") is
refused. `fetch()` refuses another host.

The tools are the same for every visitor, so the pages that carry them stay at
the edge. Do not put anything of one visitor in `data()`: the edge would give
it to the next. A `fetch()` route answers on its own, and is kept at the edge
when it may be ([pages the edge keeps](#pages-the-edge-keeps)).

`@webmcp` also gives the page `window.BrewlessWebMcp`, for a tool of its own
that works on what the page shows:

```js
window.BrewlessWebMcp.register({
  name: 'score_quiz',
  description: 'The score for the visitor\'s answers.',
  inputSchema: { type: 'object', properties: { answers: { type: 'array', items: { type: 'integer' } } } },
  annotations: { readOnlyHint: true },
  execute: async ({ answers }) => window.BrewlessWebMcp.text(score(answers)),
});
```

It registers on `document.modelContext`, or on `navigator.modelContext` in
browsers that still use that, and never throws: `register()` says whether the
browser took the tool, and `supported` whether it has WebMCP at all.
`text()` wraps a value as the answer of a tool.

## For coding agents

The package teaches a coding agent (Claude Code, Codex, Cursor, Copilot, Junie and others) how an application on Brewless is deployed and run.

With [Laravel Boost](https://laravel.com/docs/boost) there is nothing to do. Run `php artisan boost:install`, or `php artisan boost:update` after updating, and pick `brewless/laravel` among the third-party packages. Boost then writes the files below where each of your agents reads them:

| What | Where it comes from | What it does |
| --- | --- | --- |
| Guideline | `resources/boost/guidelines/core.md` | Loaded in every session: what Brewless is, and the rules an agent never breaks on it |
| `brewless-deployment` | `resources/boost/skills/` | Deploys, plans, releases, rollbacks, pipelines, and why a release failed |
| `brewless-configuration` | `resources/boost/skills/` | Variables and secrets, `brewless.yml`, container sizes, PHP version, `docker/` server files |
| `brewless-operations` | `resources/boost/skills/` | Logs, running a command, queues and the schedule, scaling, domains and DNS |
| `brewless-databases` | `resources/boost/skills/` | Databases, migrations, queues, buckets, backups, the cache, and a database per tenant |
| `brewless-sleep` | `resources/boost/skills/` | Why a container never sleeps, what `brewless:sleep` reports, and what to do about each finding |
| `brewless-malware` | `resources/boost/skills/` | A file's scan status, a scan now, the staging prefix of protection mode, and the events of Malware Protection |
| `brewless-edge-publishing` | `resources/boost/skills/` | What the edge answers without the container: kept pages, `Edge::publish()`, redirects, search, MCP discovery, `edge.only`, `edge.refuse` and the private origin |
| `brewless-edge-data` | `resources/boost/skills/` | Public rows in a Bunny Database at the edge (experimental): `edge.data`, `edge.routes`, `PublishesToEdge` |
| `brewless-mcp` | `resources/boost/skills/` | Connecting an AI client to Brewless MCP and using it safely: tiers, change requests, secrets through the console |
| `brewless-edge-publishing` | `resources/boost/skills/` | Letting the edge answer more without the container: `keep_pages`, `Edge::publish()` and `brewless:publish`, redirects and search at the edge, MCP discovery with `brewless:mcp`, `edge.only`, `get_only` and `private_origin` |
| `brewless-edge-data` | `resources/boost/skills/` | Public rows in a Bunny Database at the edge (experimental): `edge.data` and `edge.routes`, `PublishesToEdge`, `brewless:edge-data` and its repair |
| `brewless-mcp` | `resources/boost/skills/` | Connecting an AI client to Brewless MCP, the risk tiers, change requests a person approves, secrets through a console link, and when to use the client instead |

The guideline goes into your `AGENTS.md` or `CLAUDE.md`. The skills go into `.agents/skills`, `.claude/skills`, `.cursor/skills` and so on, one folder per agent. A skill is loaded only when the task calls for it.

The rules of the guideline:
- Ask before anything that changes an environment: a deploy, a rollback, `env:push`, scaling, DNS, or a command on production.
- Never pass `--force` on the user's behalf.
- Never put a secret in `brewless.yml` or the repository.
- Do not rely on the local disk.
- No FrankenPHP worker mode or Octane.
- Leave `/_ops/*` and `POST /` to the package.
- Let public pages go without a session (the package leaves it out for a guest whose page does not need one, or `Route::withoutSession()`), so the edge can keep them; set `Cache-Control` yourself on a page the edge must not keep.

- If the organisation's Brewless MCP server is connected, prefer its read tools to inspect environments; production changes through it need a person's approval in Brewless, secrets go through its console link, and local code is deployed with `brewless deploy`.

Reading (`plan`, `releases`, `logs`, `env:pull`) an agent may do by itself.

### Brewless MCP

Each of the other skills ends with a short section "With Brewless MCP": which MCP tools to use for its task, and what stays with the `brewless` client. The `brewless-mcp` skill covers the rest: one server per organisation at `https://<organisation>.brewless.eu/mcp`, connected with `brewless mcp:install --client=claude --organisation=acme` (client 1.14 or later), read-only by default; a change to production becomes a change request that a person approves in the Brewless console, never the agent; secret values are entered by a person through a console link, never in the chat; and MCP deploys commits of the connected repository only, so local code goes out with `brewless deploy`. It also tells Brewless MCP apart from Laravel Boost (an MCP server on your own machine) and from WebMCP (tools of your application for agents in a visitor's browser).

Boost users get the new skill with `php artisan boost:update` after updating the package; pick `brewless-mcp` when Boost asks which skills to install. Without Boost, publish the skills again (below).

Without Boost, publish the skills to where your agent looks for them:

```bash
php artisan vendor:publish --tag=brewless-skills          # .agents/skills (Codex, Amp, OpenCode, Zed, ...)
php artisan vendor:publish --tag=brewless-skills-claude   # .claude/skills (Claude Code)
```

The skills follow the [Agent Skills](https://agentskills.io) format: a folder per skill with a `SKILL.md`.

## Settings

| Variable | Meaning |
| --- | --- |
| `BREWLESS_OPS_SECRET` | Turns the ops routes on, on this container |
| `SCHEDULE_TIMEZONE` | The time zone of the schedule (`Europe/Amsterdam`), unless the application sets `app.schedule_timezone` itself |
| `BREWLESS_EDGE_SECRET` | The secret the edge adds to every request |
| `BREWLESS_EDGE_SECRET_PREVIOUS` | The secret before it, while Brewless replaces it; counts in full and is taken away again |
| `BREWLESS_DOMAINS` | Comma-separated domains that are yours |
| `BREWLESS_EDGE_HOPS` | Entries the edge writes into `X-Forwarded-For`, after the container network's own are skipped (`2`) |
| `BREWLESS_EDGE_CACHE` | Seconds the edge keeps an answer that is the same for everybody (`3600`); `0` keeps nothing |
| `BREWLESS_EDGE_VARY_QUERY` | The query parameters the edge keeps a page under (`edge.vary_query`), comma-separated, `-` for none; set by Brewless. Unset: every parameter counts |
| `BREWLESS_EDGE_IGNORE_QUERY` | The parameters the edge keeps an address without (`edge.ignore_query`), comma-separated; set by Brewless |
| `BREWLESS_STATELESS_GUESTS` | Leave the session out for a guest without a cookie whose HTML page does not need one; unset: on Laravel 13 only. `true` on Laravel 12 too, `false` keeps a session on every page of the `web` group |
| `BREWLESS_PREVIEW_DOMAINS` | Comma-separated test domains (`brewless.dev`); empty turns the test address off |
| `BREWLESS_HEARTBEAT_STORE` | Cache store for the sign of life (`file`) |
| `BREWLESS_JOB_MAX_AGE` | Seconds a job signed for a queue trigger is good for (`3600`) |
| `BREWLESS_ENVIRONMENT` | The environment, set by Brewless; mixed into the key jobs are signed with |
| `BREWLESS_REDIS_NODES` | The nodes of a cache in cluster mode, `host:port` comma-separated; the redis connections then become a cluster |
| `BREWLESS_REDIS_CA` | The certificate of the cache's cluster, base64; the redis connections then speak TLS and trust only that certificate |
| `SQS_ACCESS_KEY_ID`, `SQS_SECRET_ACCESS_KEY`, `SQS_ENDPOINT` | The key and address of a queue at Scaleway Queues; handed to the `sqs` connection, which otherwise shares `AWS_*` with the `s3` disk |
| `BREWLESS_API_URL`, `BREWLESS_ENVIRONMENT`, `BREWLESS_DATABASES_KEY` | Where and as which environment to ask Brewless for a database per tenant, and the key to sign with; set by Brewless with `databases` in `brewless.yml` |
| `BREWLESS_CAPACITY_KEY` | The key to sign capacity boosts with (with `BREWLESS_API_URL` and `BREWLESS_ENVIRONMENT`); shown once in the Brewless console when the owner switches it on |
| `BREWLESS_MALWARE_KEY` | The key to sign a request for a malware scan with (with `BREWLESS_API_URL` and `BREWLESS_ENVIRONMENT`); shown in the Brewless console |
| `BREWLESS_MALWARE_STAGING_PREFIX` | Where uploads wait in a bucket in protection mode (`incoming/`); the prefix the console names for that bucket |
| `BREWLESS_EDGE_KEY` | The key to sign a publish, a set of redirects or the MCP servers for the edge with (with `BREWLESS_API_URL` and `BREWLESS_ENVIRONMENT`); set by Brewless with `edge: { publish: true }` in `brewless.yml` |
| `BREWLESS_DB_RETRY_SECONDS` | How long a query whose connection went away is tried again (`60`); `0` keeps Laravel's single try |
| `BREWLESS_DB_PERSISTENT` | Keep the database connections open between requests (`false`) |
| `REVERB_ALLOWED_ORIGINS` | Comma-separated hostnames whose pages may connect to Reverb; set by Brewless with `realtime` in `brewless.yml`. `*` allows every origin |
| `RELEASE` | The running image; set by Brewless on each release |

Other release commands, queue time and tries, or more commands to refuse:

```bash
php artisan vendor:publish --tag=brewless-config
```

Your `config/brewless.php` only has to name what it changes; every setting it
leaves out keeps the package's value.

## Without Brewless

The routes are plain HTTP. A cron trigger of your provider that posts
`{"secret": "…", "task": "tick"}` to the worker container every minute is all
the scheduler and the queue need; `curl -X POST -H "X-Brewless-Ops: …"
https://<container>/_ops/migrate` runs your migrations.

## Development

```bash
composer install
vendor/bin/pest
vendor/bin/pint
```

## Licence

MIT. See [LICENSE](LICENSE).
