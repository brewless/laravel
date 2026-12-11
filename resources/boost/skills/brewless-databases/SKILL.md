---
name: brewless-databases
description: "Manages the data side of a Laravel application on Brewless: its database (Serverless SQL Database or Managed PostgreSQL/MySQL at Scaleway), migrations as release commands, queues (Scaleway Queues or database), file storage buckets, a bucket for backups, a Redis cache over TLS, the Private Network, a database per tenant made at runtime with Brewless\\Laravel\\Databases\\DatabaseClient, and capacity boosts (more vCPU for a planned peak) with Brewless\\Laravel\\Capacity\\CapacityClient. Use when the user wants to add or change a database, cache, queue or bucket on Brewless, run or debug migrations, connect to the database, set up backups, create a database per tenant in a multi-tenant application, or give the database more capacity for a sale, launch or other peak."
license: MIT
metadata:
  author: brewless
---

# Databases and resources on Brewless

Every resource stands in the customer's own Scaleway project. `brewless.yml` names what each environment uses; a deploy (or `brewless provision`) makes what is missing. Docs: https://docs.brewless.eu/applications/applications-and-environments

## Rules

- **What stands is never switched for something else.** Another database, region, queue or bucket in `brewless.yml` is refused before anything is made.
- **Removing a key never removes anything.** `false` lets a database, bucket or cache go from the environment while it keeps running at Scaleway. Deleting data is the user's own action in the Scaleway console.
- Check every change with `brewless plan <environment>` and ask before deploying it.

## In brewless.yml

```yaml
environments:
  production:
    database: shop-main        # by name; a new or existing one; false for none
    # database:                # the map form
    #   name: shop-main
    #   standby: true          # Managed Database: a copy in another zone, billed like a second node
    #   min_vcpu: 0            # Serverless SQL: 0 lets it sleep; 1 or more keeps it awake and billed
    #   max_vcpu: 4
    queue: sqs                 # sqs (Scaleway Queues), database, or false
    storage: shop-files        # a private bucket; FILESYSTEM_DISK=s3
    # storage:                 # the map form
    #   name: shop-files
    #   cdn: files.example.com # public files at their own address (default cdn.<APP_URL host>); false for none
    network: private           # Private Network for Managed databases and the cache
    cache:                     # a Managed Database for Redis, on the Private Network
      name: shop-cache
      size: RED1-micro
    backup:
      bucket:                  # a write-only bucket the application writes its own backups to
        region: nl-ams
        expire_days: 35
      enabled: true            # backups by Brewless itself: opt-in, off by default
      retention: { daily: 30 }
```

- **Region limits.**
  - Serverless SQL Database is only in `fr-par`.
  - Scaleway Queues is only in `fr-par` and `nl-ams`.
  - A cache is not offered in `it-mil`.
- **Files address.** Behind bunny.net, files stored with public visibility are served at `cdn.<APP_URL host>`; a deploy sets `AWS_URL` to it once its certificate is live, unless the user set `AWS_URL` themselves. Private files keep using `Storage::temporaryUrl()`.
- **Database variables.** The database's `DB_*` variables are written into the environment's Secret Manager. Read them with `brewless env:pull <environment>`; never copy credentials into the repository.
- **Existing Managed Database.** It needs `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD` from the user before the first deploy. `brewless db:adopt <environment> --database=<name>` takes an instance the user made themselves into the environment so its backups reach it (`--all-databases` for one database per tenant on it); nothing is made in it.
- **Standby.** With `standby: true`, `brewless db:failover <environment>` switches to the copy. It moves the application's connections: ask first, and never add `--force`.
- **Sleeping costs nothing.** Raising `min_vcpu` above 0 bills the database around the clock; say so before suggesting it.

## Migrations

Migrations run as **release commands** on the release container before a release goes live: `migrate --force` by default, or the `release` list in `brewless.yml`. When they fail, nothing changes for visitors. Read why with:

```bash
brewless logs production --source=release
```

- Write migrations that the previous release can live with, because a rollback does not migrate back.
- `brewless command staging "migrate:status"` shows where a database stands.
- `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `migrate:rollback` and `db:wipe` are refused through Brewless on purpose.

## Serverless SQL Database

- It sleeps after about five minutes without a query, and wakes on the next one (the first query then waits). A worker or scheduler that queries it every minute keeps it awake.
- Use `queue: sqs` instead of `queue: database` for a sleeping database.
- It holds one database. Environments that share it share its tables.
- It uses `DB_SSLMODE`. Keep the connection's `sslmode` reading that variable.
- Scaleway restarts it for maintenance, by default on Tuesdays between 14:30 and 14:45 CEST, disconnecting clients for at most a minute. `brewless/laravel` tries a query again for up to `BREWLESS_DB_RETRY_SECONDS` (60) after a lost connection, outside transactions. Keep transactions short, and do not schedule releases in that window.
- For an application that gets many requests at once, `BREWLESS_DB_PERSISTENT=true` (a plain variable under `variables` in `brewless.yml`) keeps the connections open between requests: no TLS handshake per request, measured about twice the throughput. Each container then holds one connection per PHP thread (two per vCPU), so containers × threads must stay under what the database accepts (up to 1,000 on Serverless SQL, more with more vCPU). Off by default.
- Its sessions are shared: a connection pooler hands server sessions to whichever client asks, so a `SET` of one client (`search_path`, time zone) can reach another, and can be lost when the database scales. Never rely on a session setting.
- `pg_dump` empties the `search_path` of its session. A query of the application that lands there afterwards fails with `relation "…" does not exist` on a table that is there. Give a dump its own database user: an IAM application with the permission set `ServerlessSQLDatabaseReadOnly` in the project of the database, its ID as user name and an API key's secret as password, pushed as two variables with `brewless env:push` and handed to `pg_dump` as `PGUSER` and `PGPASSWORD`. The application's own `DB_USERNAME`/`DB_PASSWORD` do not do: the dump then shares the application's sessions again.
- The same tries cover a container whose Private Network is not there yet after a cold start ("No route to host") and a database that is still waking up ("timeout expired"). They live in the connection class the package registers for `pgsql` and `mysql`. An application that registers a connection class of its own (`Connection::resolverFor`) keeps it: add `use Brewless\Laravel\Database\RetriesLostConnections;` to that class, or its first release command can fail at once.

## Queues

- `queue: sqs` is the default and the choice to recommend: a job wakes the worker, which sleeps in between. `queue: database` has the worker called every minute to look for jobs, so it never sleeps and Scaleway bills it around the clock. Only choose it when the user is sure, and say what it costs.
- `queue: sqs` puts the queue key in `SQS_ACCESS_KEY_ID`, `SQS_SECRET_ACCESS_KEY` and `SQS_ENDPOINT`. `brewless/laravel` hands these to the `sqs` connection, so `AWS_*` stays free for the `s3` disk.
- Scaleway Queues refuses `Queue::size()`.

## Cache

A `cache` gives `CACHE_STORE=redis` and the `REDIS_*` variables, plus `BREWLESS_REDIS_CA`. With that certificate, `brewless/laravel` makes the `default` and `cache` redis connections use TLS and trust only that cluster. Keep `REDIS_CLIENT=phpredis`. A cache runs and is billed every hour; it does not sleep.

## Moving data in

- `brewless db:import <env> <postgres|mysql>://<user>@<host>[:<port>]/<database>` copies an existing database into the environment's own, in a job of the user's Scaleway project; the password comes from `SOURCE_DB_PASSWORD`, `--from-env=<old .env>` (its `DB_*` lines) or a prompt, never from the command line. It changes nothing at the source.
- PostgreSQL copies into PostgreSQL in one transaction; MySQL into a Managed MySQL as it is, or into Serverless SQL converted by pgloader (tables, indexes, foreign keys and sequences; not views, triggers or routines). PostgreSQL into MySQL is refused.
- It refuses a destination that holds tables. `--replace` removes them first: ask before using it, it replaces the environment's data. The first deploy runs the migrations, so copy before it or with `--replace` after it.
- `--dry-run` signs in to both sides and counts; `brewless db:import-status <env>` follows a copy. A source on a private network (private Vapor or Aurora databases) needs a tunnel and `--local`.
- On Vapor the `DB_*` values are not in `vapor env:pull`; they are on the database's page in the Vapor dashboard.
- After MySQL to PostgreSQL the application has to work on PostgreSQL: text comparisons are case-sensitive there. Try it on a test environment first.

## Backups

`backup` in `brewless.yml` holds two different things. Keep them apart.

### Backups by Brewless

Backups by Brewless are **opt-in**: no environment is backed up, production included, until it is switched on with `backup.enabled: true` for that environment in `brewless.yml` or **Turn backups on** on its Backups tab in the console. They are part of every plan; the customer pays only Scaleway. Once on, a job of the open-source runner `brewless/backup` runs in the customer's own Scaleway account, takes the databases, the buckets and a snapshot of the configuration, encrypts them there with restic, and writes them to a bucket in **another region** of the same account (fr-par to nl-ams, every other region to fr-par), with Object Lock in Governance mode. Backup data never passes through Brewless. The organisation only holds defaults for the schedule, retention, lock mode, secrets and destinations; it cannot switch backups on.

```yaml
environments:
  production:
    backup:
      enabled: true            # off by default, also in production
      schedule: daily          # daily, hourly, or a cron expression
      at: "03:30"              # HH:MM for daily, :MM for hourly
      retention: { last: 3, daily: 30, weekly: 0, monthly: 0 }   # last is never below 3
      lock: governance         # governance, compliance or none
      exclude: ["bucket:shop-exports", "database:shop-scratch", "prefix:shop-files/tmp/"]
      secrets: false           # the environment's variables in the backup; off by default
      destinations: [primary]  # plus names of destinations made in the console
```

- **Hourly or cron on a Serverless SQL Database dumps it directly and wakes it every time.** A daily backup takes Scaleway's own newest backup instead and does not wake it. `brewless plan` shows what hourly adds a month; say so before switching.
- A field set for an environment wins over the organisation's defaults. Never switch backups on for the user without asking: it adds a Scaleway bill. Deploy on push may change `schedule`, `at` and `retention`; `lock` and `destinations` need someone who manages the application (`brewless deploy`). Changes to `backup.bucket` (the application's write-only bucket) also need `brewless deploy`.
- `lock: compliance` cannot be shortened, not even by the account owner. Only on an explicit request.
- Never put credentials of a destination in `brewless.yml`. Destinations are added in the console or with `brewless backup:destination:add`; their keys go straight to Secret Manager.
- A cache (Redis) is not backed up. A Managed Database is always taken from Scaleway's own export: before each run Brewless asks Scaleway for a fresh backup and a download link, so an instance that is only on a Private Network is backed up too, without a network path from the runner.
- `consistent: true` puts the application in maintenance mode while its databases are taken (needs a maintenance state all containers share); `change_feed: true` reads very large buckets through the Object Storage log and in full once a week.
- `brewless backup:switch on|off` switches backups for the whole application (on backs up its production environments only); one environment is switched in `brewless.yml` or on its Backups tab. Both add or remove a Scaleway bill: ask first.

Read how it stands with `brewless backup:status <environment>` and `brewless backup:list <environment>`. `brewless backup:run <environment>` backs up now. **Ask first** before `brewless backup:restore`: by default it restores into something new next to the environment, and `--to` writes over the environment's own database. `brewless backup:recovery-key <environment>` makes the key the customer keeps to restore without Brewless; it is shown once and Brewless does not keep it. `brewless backup:kit <environment>` downloads the Recovery Kit. Turning backups off, changing the lock and writing over a database ask the person for a code Brewless mails them; the user types it, never the agent. Docs: https://docs.brewless.eu/backups/getting-started

**Restore tests.** `brewless backup:test <environment> --wait` loads the newest backup into temporary databases in the customer's own account, samples the buckets, reports and removes everything again; it never touches the running environment, but it costs a little at Scaleway, so ask first. A monthly test is switched on on the Backups tab.

**Another region.** `brewless dr:plan <environment> --region=nl-ams` shows what rebuilding the environment from its backups in another region would take; it changes nothing. `brewless dr:run` does the rebuild, as a new environment next to the old one. It is being rolled out and may answer that it is not available for the organisation; where it is, it makes resources and costs money: only on an explicit request from the user, and never with `--force` on their behalf.

### A bucket for the application's own backups

`backup.bucket` gives the application `BACKUP_BUCKET`, `BACKUP_REGION`, `BACKUP_ENDPOINT`, `BACKUP_ACCESS_KEY_ID` and `BACKUP_SECRET_ACCESS_KEY`. That key may **only put** objects (also in parts): it cannot read, list or delete. Use it when the application writes backups of its own (an export, a `spatie/laravel-backup` archive). Objects expire after `expire_days`. The key to restore is never in the application's variables. Write these settings under `backup.bucket`, never directly under `backup`: Brewless refuses the old spelling (`backup.region`, `backup.expire_days`, …) and `backup: false`. Write `backup.bucket: false` to have no bucket for backups; when a file still has the old spelling, move the settings one level deeper.

## A database per tenant

On a Serverless SQL Database, `CREATE DATABASE` over SQL is never allowed. The application asks Brewless instead:

```yaml
environments:
  production:
    database: shop-main        # must be a Serverless SQL Database
    databases:
      prefix: shop-            # lowercase, digits, dashes; ends in a dash
```

```php
use Brewless\Laravel\Databases\DatabaseClient;
use Brewless\Laravel\Databases\DatabaseException;

$databases = resolve(DatabaseClient::class);

$database = $databases->create('shop-'.$tenant->id);        // being made
$database = $databases->waitUntilReady($database->name);    // polls every 2 s, 120 s at most

config(['database.connections.tenant' => [
    ...config('database.connections.pgsql'),
    'host' => $database->host,
    'port' => $database->port,
    'database' => $database->name,
]]);

$databases->find('shop-'.$tenant->id);    // null when Brewless did not make it
$databases->delete('shop-'.$tenant->id);  // removed at Scaleway now, with everything in it
```

- **Names.** A name starts with the prefix and holds lowercase letters, digits and dashes, at most 63. No underscores. Quote it in SQL (`"shop-1"`).
- **Credentials.** A tenant database signs in with the application's own `DB_USERNAME` and `DB_PASSWORD`; only the host differs. Creating its tables is the application's work.
- **Errors.**
  - `RequestRefused` (`->status`): a wrong key, a clock off by more than five minutes, or a name Brewless will not make.
  - `BrewlessUnreachable`: safe to retry.
  - `DatabaseNotReady`: waiting ended in an error or took too long.

  All extend `DatabaseException`.
- `$databases->configured()` says whether `BREWLESS_API_URL`, `BREWLESS_ENVIRONMENT` and `BREWLESS_DATABASES_KEY` are present. They arrive with the next deploy after `databases` is added.
- **Deleting is permanent.** Only call `delete()` where the application really ends a tenant, and never in a test against a real environment.

## Capacity boosts

More vCPU on the environment's Serverless SQL Database for a while, for a peak the application knows is coming. Business plan and up; the owner switches the capacity key on in the console, which shows `BREWLESS_API_URL`, `BREWLESS_ENVIRONMENT` and `BREWLESS_CAPACITY_KEY` once; put them in the environment's variables (`brewless env:push`) and deploy.

```php
use Brewless\Laravel\Capacity\CapacityApi;
use Brewless\Laravel\Capacity\CapacityException;

try {
    resolve(CapacityApi::class)->schedule("event-{$event->id}-sale", $start, $start->copy()->addHours(2), min: 4, max: 15, prewarm: 15, cooldown: 30);
} catch (CapacityException $exception) {
    report($exception); // the application goes on without the boost
}
```

- **One key per occasion** (`event-123-sale`). The same key with the same values is the same boost; with other values it is refused (409). Move a boost with `reschedule()` or `update()`, call it off with `cancel()`, lengthen it with `extend()`.
- **Never let the application's own work depend on a boost.** Catch `CapacityException` around every call. `ready($key)` before a peak may warn the team; it must never block anything.
- **Keep the prewarming.** A large raise (4 to 8, 6 to 15 vCPU) restarts the database: connections drop and it is unreachable for up to about two minutes. Prewarming (15 minutes by default) puts that before the peak.
- **Tests** use `CapacityClient::fake()` with `assertScheduled()`, `assertCancelled()`, `assertNothingScheduled()` and `markReady()`; type-hint `CapacityApi` so the fake takes its place.

## With Brewless MCP

When the organisation's Brewless MCP server is connected (see the `brewless-mcp` skill), it reads databases as infrastructure. **No MCP tool reads or writes data inside a database or a bucket**, and passwords are never returned; for data, use the application or `brewless command` with the user's go-ahead.

- `list_databases` and `get_database` give engine, size, state and which environments use it; `get_database_metrics` gives load.
- `get_database_capacity` shows the vCPU bounds, running and scheduled boosts, and the limits that apply.
- `plan_database_scaling` checks a boost without scheduling it; `schedule_capacity_boost` schedules one with an `idempotency_key`. On production it becomes a change request a person approves in the Brewless console. A large raise restarts the database: say so.
- `get_backup_status`, `list_backups`, `get_backup_coverage` and `get_restore_test_results` read backups; `create_backup` and `start_restore_test` run once the connection may write. `plan_restore` plans a restore and `restore_into_new_target` restores into something new, never over the running database: always a change request with a fresh sign-in.
- `get_disaster_recovery_readiness` and `plan_disaster_recovery` read how an environment would be rebuilt elsewhere; `run_disaster_recovery` answers unsupported.
- `cancel_capacity_boost` calls a boost off.
