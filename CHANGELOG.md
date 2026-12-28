# Changelog

Versions follow [semantic versioning](https://semver.org): from 1.0 on, a
route or a setting only changes in a major version.

## Unreleased

- **The edge can answer `server/discover`.** A client of the stateless protocol of MCP (2026-07-28) opens with `server/discover` instead of `initialize`, and that woke the container for every server of laravel/mcp 1.0 and up. `brewless:mcp` now sends what the server answers to it, and its lists as that protocol has them, under a key of their own (`stateless`) next to the answers it already sent. The server gives them through its own handler, asked as a client that names itself and as one that does not: when the answers differ they are left out with the reason, and the container keeps answering those clients. Also left out, with a warning, when everything together would pass 512 KB. Needs the Brewless release that takes `stateless`; one before it refuses the set, which fails the release command.
- **`brewless:mcp` leaves out a server with a skill that has `shouldRegister()`**, as it does for a tool, prompt or resource: the skill is in `resources/list`, which then differs per request.

## 1.22.1 (2026-12-21)

- **Skills:** `brewless-configuration` and `brewless-edge-publishing` say that `edge.refuse` takes an extension (`*.php`), refused at the edge in every folder: scanners guess PHP files in a site's own folders, which `edge.only` lets through by its prefixes. `brewless-edge-publishing` says that `redirect_domains` with `keep_path` keeps the query string, and `brewless-sleep` points at `*.php` when `get_avoidable_wakeups` still shows scanners. Both need the Brewless release of 21 December 2026.
- **README:** the table of skills names `brewless-edge-publishing`, `brewless-edge-data` and `brewless-mcp` too.

## 1.22.0 (2026-12-16)

- **A private web container's pages are kept at the edge again (BL-582).** With `edge.private_origin` the edge sends Scaleway's token in `X-Auth-Token` on every request, Scaleway passes it on, and `CacheAtEdge` read it as a header that names the caller: since 1.14.3 no page of such an application was kept at the edge, and every visitor woke the container. The edge now names the header that carries its token in `X-Brewless-Origin-Token` (Brewless sets that on the pull zone on the next deploy), and `TrustEdgeHost` takes both off the request when it carries the edge secret. The edge writes the token over whatever a visitor sent in that header, so nothing of the visitor's is lost, and the token, a secret key, no longer reaches the application or its logs. Without the edge secret only the naming header goes, and it can never name `Cdn-Host`, `Host`, `Cookie`, an `X-Forwarded-*` or an `X-Brewless-*` header. The same in Laravel for Go and the Rust crate `brewless-laravel`.
- **`brewless:sleep` asks the edge itself in production, or with `--live`.** Up to three pages it judged kept are fetched twice at `APP_URL`; a page whose second answer is not `CDN-Cache: HIT` is named, with the edge's `CDN-Cache` and `Cache-Control`, and fails `--strict`. Locally, without `--live`, nothing leaves the machine as before.

## 1.21.1 (2026-12-15)

- **`brewless-sleep` walks an agent through every reason `brewless:sleep` gives.** A CSRF token in a modal, a newsletter form or a `csrf-token` meta tag, sending such a form with `fetch()` (Laravel 13; Laravel 12 still needs the token), `Route::withoutSession()`, a 302 to the login page left alone, a `?v=` from a hash of the content and never `filemtime()`, asking before changing a schedule, a page the command could not ask, and never touching `/_ops/*` or `POST /`. It names the new Brewless MCP prompt let_container_sleep.

## 1.21.0 (2026-12-12)

- **`brewless-mcp` says that Brewless MCP serves the skills to every client (BL-570):** over the Skills extension, and otherwise as resources at `skill://<skill>/SKILL.md`.

- **The agent skills keep bot detection to the login and form paths (BL-564).** `brewless-configuration` says that `firewall.bot_control` is off unless `brewless.yml` names it, and then works only on `/login`, `/register`, `/forgot-password`, `/reset-password`, `/two-factor-challenge`, `/contact` and `rate_limit_paths`, because bunny.net's bot detection answers every page it looks at with `no-store`; that `bot_control_scope: everywhere` puts it on every page and costs the edge cache; and that the `strict` profile and emergency mode challenge on the same paths. `brewless-sleep` recognises a `bunny_shield_id` cookie, `bunnyprint.js` or `no-store` on a public page as bot detection and names `get_savings_recommendations`, which now points at bot detection on every page.

- **`brewless-edge-publishing` says that a private origin is the default for a new environment with a domain of its own (BL-345)**, that `false` keeps the container public, and that it does not go with `mail: scaleway`.

## 1.20.0 (2026-12-11)

- **The agent skills cover what Brewless does today (BL-559).** A new skill `brewless-edge-publishing`: `edge.keep_pages`, `warm_also`, `Edge::publish()` and `brewless:publish`, redirects at the edge (`Edge::redirects()`, `brewless:redirects`), `edge.search`, MCP discovery with `brewless:mcp`, `edge.only` and `unknown`, `strip_trailing_slash`, `get_only`, `private_origin`, and `Edge::fake()`. `brewless-configuration` gains bunny.net Shield as it is now (on by default, profiles, both rate limits, what takes Shield Advanced and that only the console changes the plan, bots, upload scanning, API Guardian, scan sessions), the frameworks for Go and Rust, `runtime_updates`, `redirect_domains`, realtime and services. `brewless-operations` gains the right and the mailed code (48 hours per sign-in) for commands on production, taking an environment offline, security webhooks, budgets and emergency mode, `brewless wakes`, `domain:remove`, `export` and `detach`. `brewless-databases` gains standby and `db:failover`, `min_vcpu`, `db:adopt`, backups of a Managed Database on a Private Network, `consistent` and `change_feed`, `backup:switch`, restore tests (`backup:test`) and `dr:plan`/`dr:run`. `brewless-deployment` gains `releases --follow`, `cancel` and security updates; `brewless-malware` the upload scanner at the edge and the `malware.detected` webhook; `brewless-mcp` the tools to create applications and environments, `apply_environment_changes`, `create_backup`, `start_restore_test`, `restore_into_new_target`, `update_dns_records` and `cancel_capacity_boost`. The test of the skills knows the new commands and tools.

- **New skill `brewless-edge-data` (BL-382).** For agents: when data at the edge fits and when not, `edge.data` and `edge.routes` in `brewless.yml` (the first deploy with `data` is a `brewless deploy`, never a push), `PublishesToEdge`, `Edge::putData()`, the repair with `brewless:edge-data`, why a route still reaches the container, and the MCP tools for it. The `brewless-mcp` skill names `rebuild_edge_data`, a change request on every environment.

- **The `brewless-databases` skill writes the bucket for backups only under `backup.bucket` (BL-404).** Brewless refuses the settings of that bucket directly under `backup` (`backup.region`, `backup.expire_days`, …) and `backup: false`. The skill says so, gives `backup.bucket: false` for no bucket, and a test keeps the old spelling out of every skill.

## 1.19.0 (2026-12-10)

- **Data at the edge, experimental (BL-383).** With `edge.data` and `edge.routes` in `brewless.yml` the edge script answers JSON routes from a Bunny Database in the customer's bunny.net account. The new `PublishesToEdge` trait keeps it a copy of a model's public rows: `toEdge()` names the fields, null takes the row away. A change goes to the outbox table `brewless_edge_outbox` (`vendor:publish --tag=brewless-edge-data`) on the model's connection, inside the transaction of the save, and the queued `SyncEdgeData` sends it after the commit, straight to bunny.net, with a token that Brewless hands out for an hour (`EdgeClient::dataToken()`, `POST /api/runtime/edge/data/token`). Each row carries its version, in microseconds, and the edge keeps the newest. A field named after a password, token, secret, email address, phone number, IBAN or IP address is refused. `brewless:edge-data` compares the edge with the models of `brewless.edge_data.models` and puts right what differs; `--rebuild` puts every row. `EdgeApi` gains `putData()` and `forgetData()`, and `Edge::fake()` gains `assertDataPut()`, `assertDataForgotten()` and `assertNoData()`. An own implementation of `EdgeApi` needs the two new methods.

## 1.18.0 (2026-12-10)

- **The edge answers the discovery of MCP servers.** A client of an MCP server starts every chat with `initialize`, `notifications/initialized` and `tools/list`, and for a server of laravel/mcp each of those woke the container. The new command `brewless:mcp`, as a release command (`release: [migrate --force, brewless:mcp]`), sends Brewless what every server registered with `Mcp::web()` (laravel/mcp 0.5 and up) answers to `initialize`, `tools/list`, `prompts/list`, `resources/list` and `resources/templates/list`, so the edge can answer those itself. The server gives the answers itself, in the release, through its own handler and without HTTP: nothing is built by hand. Every list on one page. Sent as `PUT /api/runtime/edge/mcp`, signed with `BREWLESS_EDGE_KEY` as the redirects are (`EdgeClient::mcp()`), at most 20 servers, the set replacing the one before; an application without MCP servers clears it.
- **Per path, what the edge asks of a caller**, read from the route's middleware: `none` without authentication, `jwt` for Passport (with Passport's public key), `bearer` for any other authentication and for middleware the command does not know. With `bearer` anyone who sends some bearer token sees the names, descriptions and schemas of the tools, prompts and resources; every call still goes to the application, which checks the token. `--auth=/mcp=none` says otherwise for a path, `--except=/mcp/admin` leaves a server out.
- **A server whose answers may differ per request is left out**, with the reason, and the container keeps answering it: a tool, prompt or resource with `shouldRegister()`, different servers or authentication on the same path on different hostnames, another POST route that may answer on the path, a parameter that is not one whole segment, an answer that throws. A route parameter is `*`, one path segment. Without the edge key the servers are still asked and nothing is sent; Brewless refusing or out of reach fails the command.

## 1.17.1 (2026-12-08)

- The README and the `brewless-databases` skill say that an application with a connection class of its own for `pgsql` or `mysql` keeps it, and has to add `Brewless\Laravel\Database\RetriesLostConnections` to it to get the tries after a lost connection, "No route to host" and "timeout expired". Brewless's own application had such a class, and a release failed its first migration at once on "No route to host" (BL-199).
- A test covers the release path: a release command whose first query finds no route to the database waits and runs, and one whose SQL is wrong fails the release at once.

## 1.17.0 (2026-12-07)

- **The skills know Brewless MCP (MCP-33).** A new skill, `brewless-mcp`, tells a coding agent how to connect a client to the organisation's Brewless MCP server (`brewless mcp:install`, `mcp:status`, `mcp:doctor`, `mcp:disconnect`, one server per organisation at `https://<organisation>.brewless.eu/mcp`, read-only by default) and how to use it safely: the risk tiers, change requests that only a person approves in the Brewless console, secret values entered through a console link and never in the chat, explicit application and environment arguments, idempotency keys and operations, results treated as data, and what is not available (DNSSEC, provider quotas, running a disaster recovery, uptime checks). MCP deploys commits of the connected repository only; local code goes out with `brewless deploy`.
- **Each of the six other skills ends with "With Brewless MCP":** the tools for its task (`plan_deployment` and `deploy`, `get_error_summary` and `get_logs`, `list_environment_variable_names` and `plan_configuration_changes`, `get_database_capacity` and `schedule_capacity_boost`, `get_avoidable_wakeups`, `get_malware_protection_status`), with the `brewless` client still the way for local work. No separate skills for debugging, costs, security or disaster recovery: they would repeat the operations and databases skills and the prompts of the MCP server.
- **Guideline:** one rule for Brewless MCP (prefer its read tools; production changes need a person's approval; secrets through the console link; local code with `brewless deploy`), and fewer words elsewhere: still under 600.
- **Tests:** the skills may name every command of the client up to 1.14, `mcp:*` included, and only tools the Brewless MCP server registers. A guard fails when a skill tells an agent to approve, to ask for a secret value, or to go ahead without asking. Boost users run `php artisan boost:update` to get the new skill.

## 1.16.0 (2026-12-07)

- **The edge cache knows `edge.vary_query` and `edge.ignore_query` (BL-530).** Update if your `brewless.yml` names either. With them the edge keeps a page under an address without some of its query parameters, and `CacheAtEdge` did not know that: a page that showed such a parameter (`?q=`, `?error=`) was marked public and given to every visitor of the address without it, up to stored XSS for a page that echoes it. Brewless now gives the container both lists (`BREWLESS_EDGE_VARY_QUERY`, comma-separated with `-` for an empty list, and `BREWLESS_EDGE_IGNORE_QUERY`), read as `brewless.edge.vary_query` and `brewless.edge.ignore_query`, and an answer is not kept when the request carries a parameter `vary_query` does not name, a parameter twice, or a query string that is one parameter of `ignore_query` alone. Without the variables nothing changes: the edge then keeps a page per whole query string. The same rule as the Rust crate `brewless-laravel` and Laravel for Go.

## 1.15.1 (2026-12-03)

- **Skills:** `brewless-configuration` says that an API behind a login, a key or a signature is never kept at the edge: `no-store` on its whole route group, not per route, so a route added later cannot forget it. Before 1.14.3 a 404 for such an address was kept as long as a page, and a header named `X-…-Signature` did not count as a caller; the Brewless platform itself ran into that with its runtime databases.
- **Guideline:** names Rust and Go, and the PHP 8.4 the client needs, in fewer words: it is under the 600 words again that every session loads. The skills may name `db:import` and `db:import-status`.
- **The `brewless-databases` skill knows backups by Brewless (BL-400).** Its Backups section tells the application's own bucket for backups (`backup.bucket`) apart from the backups Brewless makes itself: opt-in per environment with `backup.enabled: true`, off by default also in production, in every plan, into another region of the customer's account, with the settings under `backup` (`schedule`, `at`, `retention`, `lock`, `exclude`, `secrets`, `destinations`), the cost of hourly on Serverless SQL, and the `backup:*` commands of the client, with a restore only after the user asks for it.

## 1.15.0 (2026-12-02)

- **A signed job is bound to its environment (BL-418).** The key jobs are signed with is derived from `APP_KEY` and the environment (`BREWLESS_ENVIRONMENT`, which Brewless gives every container of an environment, `brewless.ops.job_environment`). A job signed on test is refused on production, even with the same `APP_KEY` and a queue of the same name. Off Brewless, without `BREWLESS_ENVIRONMENT`, the key is the one 1.14 used. The keys in `APP_PREVIOUS_KEYS` are bound to the environment too. The same rule as the Rust crate `brewless-laravel` 0.4.0.
- **Upgrading:** a job that 1.14 signed and that is still on the queue when the new release goes live is dropped once (answered with a `200` and a warning in the log), because its signature does not hold under the new key. Deploy when the queue is empty, or dispatch such jobs again.

## 1.14.3 (2026-12-02)

- **The edge keeps less (BL-418).** Update if your application tells callers apart by anything other than a cookie or `Authorization`.
  - A GET or HEAD that names its caller under a header of the application's own is not anonymous any more: a header whose name holds `auth`, `token`, `api-key`, `apikey`, `secret`, `session`, `signature`, `tenant` or `xsrf` (`X-Api-Key`, `X-Auth-Token`, `X-XSRF-TOKEN`, `Proxy-Authorization`, …), and `X-Requested-With` and `X-Inertia`. Before, only `Cookie` and `Authorization` counted, so the answer to `GET /api/me` with `X-Api-Key` was marked public and the edge gave it to every caller for an hour.
  - A 404 is kept for 60 seconds at most, not for the whole of `BREWLESS_EDGE_CACHE`: an address that is not there yet may be there a minute later.
  - Unchanged: an answer that is not kept and sets no `Cache-Control` of its own already said `no-cache, private` (Laravel's default). An answer that depends on something the request does not show by name (the visitor's address, `Accept-Language`) still has to say so itself.
  - The same rules as the Rust crate `brewless-laravel` 0.3.1.

## 1.14.2 (2026-12-02)

- **A release command that fails says why.** When a release command ends with an exit code, the reason the release failed now carries the first 500 characters of what it printed, so the deploy shows `brewless:redirects` saying why it was refused instead of only its exit code (BL-421).

## 1.14.1 (2026-11-30)

- **Skills:** `brewless-configuration` says that `edge.refuse` (and `edge.require_xhr`) hold at most 20 paths, and both it and `brewless-deployment` say what a push may change with Deploy on push: only `web`, `worker`, `release` and `variables`; `edge`, `firewall` and resources need `brewless deploy <environment>` or Deploy the newest commit in the console by an owner or admin. An agent that configured a project by the skills ran into both.

## 1.14.0 (2026-11-30)

- **Reading the publishing status.** `Edge::status()` gives an `EdgeStatus` for the environment:
  whether publishing, keeping pages and search are on, the number of redirects, how many addresses
  wait, the last publish (`EdgeLastPublish`: time, status and the counts published, removed, not
  kept and failed) and the 20 most recent addresses with their outcome (`EdgePublication`). It is a
  signed `GET /api/runtime/edge/status` with an empty body, kept in the cache for 30 seconds per
  environment (as an array), and `null` without `BREWLESS_EDGE_KEY`. A refusal or Brewless out of
  reach throws as `publishNow()` does. `Edge::fake()->withStatus()` sets what the fake gives.
  Classes that implement `EdgeApi` themselves need a `status()` method.

## 1.13.0 (2026-11-30)

- **Publishing to the edge.** With `edge: { publish: true }` in `brewless.yml` Brewless gives the
  containers `BREWLESS_EDGE_KEY`, and `Brewless\Laravel\Facades\Edge` asks Brewless to fetch pages
  and keep them at the edge: `Edge::publish($paths, $reason)` sends the paths (deduplicated, without
  query, in parts of 100) from a queued job after the transaction commits, tried again when Brewless
  is away and failed with a warning when it refuses. `Edge::redirects($rules)` replaces the redirects
  at the edge (`'/old' => '/new'` or `from`/`to`/`status`, at most 10,000). `publishNow()` and
  `redirectsNow()` send at once. New commands `brewless:publish {paths*}` and `brewless:redirects
  --from=redirects.csv|--clear`, registered so they also run as release commands. `Edge::fake()` for
  the application's own tests. Without the key nothing is sent and nothing throws.

## 1.12.0 (2026-11-28)

- **Malware Protection from the application.** Brewless scans every bucket of the account by
  itself; nothing in the application is needed for that. For an application that wants to act on
  what was found there is now `Brewless\Laravel\Facades\Antivirus` (the first facade of the
  package): `Antivirus::disk('s3')->status($path)` reads the scanner's tags through the disk's own S3
  client and gives a `ScanResult` (`isClean()`, `isInfected()`, `isPending()`, `isUnsupported()`,
  `isFailed()`, `scannedAt()`); a tag counts only for the ETag it was written for, so a file
  written again is pending, never clean. `requestScan($path)` asks Brewless for a scan now
  (`POST /api/runtime/malware/scans`, signed with `BREWLESS_MALWARE_KEY`), `wait($path, $timeout)`
  looks again with a growing pause and never past the timeout, and for a bucket in protection mode
  `stagingPath($path)` names where to upload (`incoming/`, `BREWLESS_MALWARE_STAGING_PREFIX`) and
  `release($path)` says whether the clean copy was moved out. `POST /_ops/malware`, behind the ops
  secret, turns the findings Brewless forwards into `FileScanned` and `MalwareDetected` events.
  `Antivirus::fake()` for the application's own tests, and a `brewless-malware` skill for coding
  agents. Nothing changes for an application that does not use it.

## 1.11.1 (24 November 2026)

- **Tinker prints the value of the last expression.** `brewless tinker production "App\\Models\\User::count()"`
  now prints `= 42`, as tinker does at its prompt; Laravel's own `tinker --execute` printed only
  what the code echoes. With laravel/tinker installed the package registers a hidden
  `brewless:tinker` for this, and the command route runs a `tinker --execute` line through it. An
  interactive `brewless:tinker` is refused the same as `tinker`. `php artisan tinker` is unchanged.

## 1.11.0 (24 November 2026)

- **Tinker with code runs over the command route.** `tinker --execute="…"` runs the code it is
  given and ends, so `/_ops/command` no longer refuses it: `brewless tinker <environment> "<php>"`
  (CLI 1.x and later) or `brewless command <environment> 'tinker --execute="…"'`. It has the same 50
  seconds and the same output limit as any command, an exception gives exit code 1 with its
  message, and Brewless keeps only the name `tinker` in the audit trail, never the code. An
  interactive `tinker` is still refused, now with a line that says what to use instead. Release
  commands are unchanged: tinker is not one.

## 1.10.1 (21 November 2026)

- **PHP 8.6.** The package is tested on PHP 8.6 (released on 19 November 2026) with Laravel 13,
  and on 8.5, next to 8.3 and 8.4, and Brewless builds for it: `php: "8.6"` in `brewless.yml`.
  With Laravel 12 it is not tested on 8.6: the test tools for Laravel 12 do not install on PHP 8.6
  yet. The skills for coding agents name 8.6 and say that a project that names no version is
  built for 8.4. Nothing changes for an application that stays on its PHP version.

## 1.10.0 (17 November 2026)

- **Crawlers are sent from the addresses outside the edge to the real domain.** The web container
  also answers on its own address at Scaleway (`*.functions.fnc.<region>.scw.cloud`) and on the
  test address, and nothing keeps an answer there, so a crawler on either wakes the container: on
  coding.agency crawlers asked a page there about every three minutes and the container never
  slept. On the container's own address a `GET` or `HEAD` without a valid edge secret now gets a
  `301` to the same path and query on the host of `APP_URL`, with `noindex` and
  `Cache-Control: public, max-age=86400`, and `robots.txt` there disallows everything. On the test
  address only a crawler, known by its user agent, gets that `301`; people get the application as
  before. `/_ops/*`, `POST /` and every other method other than `GET` and `HEAD` are left alone,
  and nothing changes without an edge secret or where `APP_URL` names no other host.

## 1.9.1 (15 November 2026)

- **The tests pass on Laravel 12 again.** The test for a cookie one page queued (1.6.3) took guests
  without a session for granted, which is off by itself on Laravel 12, so the workflow failed there
  from that version on. It turns it on by hand now. Nothing changes for an application.

## 1.9.0 (15 November 2026)

- **security.txt with one variable.** With `BREWLESS_SECURITY_CONTACT` set, the application answers
  `/.well-known/security.txt` (RFC 9116): a `Contact` per address, an `Expires` a year ahead counted
  from the start of the day, so the edge can keep it, a `Canonical` and `Preferred-Languages`
  (`BREWLESS_SECURITY_LANGUAGES`, `en`). `BREWLESS_SECURITY_POLICY` adds a `Policy`. Without a
  contact nothing changes: there is no file, because one without a contact is not valid. A file in
  `public/` or a route of the application's own for that address comes first. Asked for by the
  security options of internet.nl on the test address.

## 1.8.0 (12 November 2026)

- **Only the environment's own hostnames may connect to Reverb.** Laravel Reverb lets a page on any
  website connect (`'allowed_origins' => ['*']` in `config/reverb.php`) and reads no variable for
  it. Brewless names the hostnames of an environment with a realtime server in
  `REVERB_ALLOWED_ORIGINS`: the host of `APP_URL` and every domain in `brewless.yml`. The package
  now puts them where Reverb reads them, for every Reverb app that still allows every origin. A list
  you wrote in `config/reverb.php` yourself is left alone. A client that sends no `Origin` header,
  such as a mobile app, is refused once the hostnames are limited: set `REVERB_ALLOWED_ORIGINS=*`
  among your variables to keep every origin allowed. Without the variable nothing changes.
## 1.7.1 (12 November 2026)

- **An application without a database keeps no failed jobs.** Laravel keeps failed jobs in a table
  by default, in a SQLite file where the application names no database. An application without a
  database has neither, so `/_ops/status` counted `failed_jobs` in a file that is not there and
  every deploy logged `Database file at path [/app/database/database.sqlite] does not exist` (seen
  on refero-ict). Where failed jobs would be kept in a SQLite file that does not exist, the package
  now sets `queue.failed.driver` to `null`: the status answers with no failed jobs and a failing
  job is not written anywhere. A file that exists, a database in memory and a database on a server
  keep their failed jobs.

## 1.7.0 (11 November 2026)

- **WebMCP tools with `@webmcp`.** Register tools for agents in the visitor's browser in a service
  provider (`WebMcp::data()` for what the application knows, `WebMcp::fetch()` for a GET route of
  its own) and put `@webmcp` in the layout. They only read; a name is checked, `fetch()` refuses
  another host, and a description that tells an agent to act without asking the person it works for
  is refused. The page also gets `window.BrewlessWebMcp` for tools of its own. WebMCP is a W3C
  Community Group draft; a browser without it ignores all of it.

## 1.6.3 (11 November 2026)

- **`brewless:sleep` judges every page on its own, with the cookie session driver too.** It asks all
  pages in one process, and a page that kept a session left its session and its queued cookies
  behind for the pages after it. With `SESSION_DRIVER=cookie`, which keeps the session in a cookie
  named after its id, every page after a form page then seemed to keep a session or set a cookie,
  while visitors got those pages from the edge (refero-ict: `/sitemap.xml` and `/llms.txt` after
  `/contact`). Before each page the command now empties the queued cookies and starts a fresh
  session store, as it already forgot the auth guards.

## 1.6.2 (11 November 2026)

- **On the test address the page loads its scripts and stylesheets over HTTPS.** Scaleway ends TLS
  in front of the container, so a request on `<name>.brewless.dev` reached it as http and every URL
  the application wrote started with `http://`. The browser, on an HTTPS page, blocked them as mixed
  content: no stylesheet and no JavaScript (seen on refero-ict, whose IT-check did nothing). A name
  under a test domain is now marked as HTTPS like the container's own address at Scaleway, which
  also lets only HTTPS through.

## 1.6.1 (11 November 2026)

- **Requires `league/flysystem-aws-s3-v3`.** Where an environment has a bucket, Brewless names
  `CACHE_STORE=storage` on the `s3` disk, and Laravel needs that package for an `s3` disk. An
  application without it stopped at boot with `Class "League\Flysystem\AwsS3V3\PortableVisibilityConverter"
  not found`, so its release container never started (seen on refero-ict). Installing the package now
  brings the driver along.

## 1.6.0 (8 November 2026)

- **`request()->ip()` is the visitor again, not an address of Scaleway's network.** Through
  bunny.net with Origin Shield and Scaleway, `X-Forwarded-For` reaches the container as
  `visitor,edge, 100.96.x.x, 100.96.y.y` (measured on coding.agency). With one hop the package kept
  the last entry, an address of Scaleway's own network, so every visitor shared one rate limit and
  logs and mails showed the same address for everybody. Addresses of the container's network
  (`100.64.0.0/10`, private, loopback) are now skipped from the end first, and `BREWLESS_EDGE_HOPS`
  counts only the entries the edge writes. Its default goes from 1 to 2: the edge and the Origin
  Shield every pull zone Brewless manages has. An application that set it by hand to count
  Scaleway's entries too sets it back, or removes it.

## 1.5.1 (5 November 2026)

- **`brewless:sleep` names a web app manifest without `?v=` too.** Brewless now serves a versioned
  `.webmanifest` from the storage zone, like stylesheets, images and fonts: a browser asks the
  manifest of every page it opens, and without a version each of those asks reached the container
  (coding.agency: about a hundred a day). The command lists it among the files your pages name
  without a version, so `<link rel="manifest" href="/site.webmanifest">` shows up as something to fix.

## 1.5.0 (5 November 2026)

- **`BREWLESS_DB_PERSISTENT=true` keeps the database connections open between requests.** The `pgsql`,
  `mysql` and `mariadb` connections are asked for with `PDO::ATTR_PERSISTENT`, unless a connection
  decides itself, so each PHP thread keeps its connection and a request skips the TLS handshake with
  the database. Measured on Serverless SQL with 20 containers of 1 vCPU (BL-248): 184 to 335 requests a
  second, the median from 6.3 s to 67 ms. A connection handed over in the middle of a transaction a
  dead request left is rolled back first; one the database dropped after a restart fails its first
  query as a lost connection and is tried again on a new one. Off by default.

## 1.4.1 (5 November 2026)

- **A request on the container's own Scaleway address is HTTPS, so the URLs the application writes are
  too.** An environment without an edge is visited on `<name>.functions.fnc.<region>.scw.cloud`, where
  TLS ends at Scaleway's front end and the request reaches the container as http. Laravel wrote
  `http://` asset URLs into the page there, and the browser blocked `/build/assets/app-*.js` as mixed
  content; an application had to call `URL::forceScheme('https')` itself. The package goes by the
  hostname, which reaches only this container and only over HTTPS (`http_option: redirected`), and
  still believes no `X-Forwarded-Proto` without the edge secret. Requests through the edge and on local
  development hosts are unchanged.

## 1.4.0 (5 November 2026)

- **A JSON answer keeps its session only when the request shows a script fetched it.** Every
  `application/json` and `application/…+json` answer counted as something a script asked for to get the
  session and `XSRF-TOKEN` cookies, and the content type says what came back, never who asked. On
  coding.agency that held five answers out of the edge for nothing — `/site.webmanifest`, which the
  browser fetches itself, and `/.well-known/mcp.json`,
  `/.well-known/mcp/server-card.json`, `/.well-known/ai-catalog.json` and `/.well-known/agent-card.json`,
  which crawlers read — so each of them woke the container on every visit. The request now has to show
  it: `X-Requested-With: XMLHttpRequest` (Axios, and so Sanctum's `/sanctum/csrf-cookie`), an `Accept`
  that names JSON ahead of anything else (`fetch(url, { headers: { Accept: 'application/json' } })`), or
  `Sec-Fetch-Dest: empty` (what fetch() and XHR send, where a manifest sends `manifest` and a navigation
  `document`). An empty answer still keeps its cookies on its own.

  > **This changes what the edge keeps.** A JSON route whose script sends none of the three loses its
  > session cookie and goes to the edge, and a script that counted on the `XSRF-TOKEN` cookie from it
  > then posts without one. Axios sends the marker by itself, and a browser's `fetch()` sends
  > `Sec-Fetch-Dest: empty` by itself; a client of your own needs `Accept: application/json` on the
  > request. Run `php artisan brewless:sleep` to see which answers changed sides.

## 1.3.0 (5 November 2026)

- **A page that shows a CSRF token keeps its session again when the body was compressed first.** The check
  read the raw body for the token, and compression an application appends to its `web` group runs deeper
  than this middleware, so the token was already gzipped and never found. Such a page then went to the
  edge with a token belonging to a session nobody kept. The body is now read as the visitor reads it
  (gzip and deflate are undone, brotli where PHP can); an encoding that cannot be undone keeps the
  session rather than guess.

  > **This changes what the edge keeps.** A site whose pages show a CSRF token everywhere — a
  > `<meta name="csrf-token">` in the layout puts one on every page — and that compresses its answers was
  > having those pages kept at the edge by accident. After this they keep their session and the edge
  > stops keeping them, which is what the rule always meant. Take the token off the pages that have no
  > form, and run `php artisan brewless:sleep` to see which pages those are.

## 1.2.2 (5 November 2026)

- `brewless:sleep` asks every page on the address the application answers on (`APP_URL`), not on
  `localhost`. The hostname and the scheme decide what middleware does with a request, and a page asked
  on the wrong host answers differently from the one a visitor gets. It also made every file a page
  named on its own domain count as somebody else's, so the files without a `?v=` were undercounted:
  2 instead of 132 on a site of three pages.

## 1.2.1 (5 November 2026)

- `brewless:sleep` runs over the ops route again. It was registered behind `runningInConsole()`, which is
  false for a command `brewless command` delivers over HTTP, so `brewless command production
  "brewless:sleep"` — what the documentation tells you to run — answered "Command is not defined".

## 1.2.0 (5 November 2026)

- The edge secret can be replaced without a moment in which the edge and the container disagree. `BREWLESS_EDGE_SECRET_PREVIOUS` holds the secret before it and counts in full, so a container believes either while Brewless points the edge at the new one; Brewless sets it and takes it away again, and nothing needs setting by hand.
- `GET /_ops/status` reports `edge_secrets`: how many edge secrets the container holds, never which. Brewless reads it to see that a container took the second one before it moves the edge over, and an older version of this package leaves the key out, which tells Brewless the secret cannot be replaced there without a gap.

## 1.1.0 (5 November 2026)

- `php artisan brewless:sleep` says what keeps the container awake. It asks every public page through the
  application's own middleware, without cookies, and holds the answer against the rules of `CacheAtEdge`:
  per page the rule it failed, plus the files the pages name without a `?v=` and the scheduled work that
  repeats within the hour. `--path=` limits it, `--strict` fails on a page that cannot be kept. It says
  which environment answered, because only the live answer decides what the edge keeps.
- A `brewless-sleep` skill for coding agents, and the guideline names the command.

## 1.0.1 (4 November 2026)

- Laravel 12 works again; the tests on Laravel 12 had failed since 0.21.0.
  - A booted application no longer stops on the `storage` cache: Laravel 12 has no `StorageStore`, so the package leaves that driver alone there. On Laravel 13 nothing changes.
  - The `sqs` queue connection is built on Laravel 12 too: it called `withCredentials()`, which only Laravel 13 has.
  - A query is tried again on Laravel 12 when PostgreSQL refuses the connection with "failed: Connection refused", as Laravel 13 already counts it as a lost connection.
- The tests run on PHP 8.3 again.

## 1.0.0 (4 November 2026)

- First stable release. The package has carried Brewless's own site and its
  customers' applications since October; the routes, the variables and the
  settings are what they will stay, and a change to any of them now needs a
  major version. No code changed since 0.21.1.

## 0.21.1 (3 November 2026)

- The README and the `brewless-databases` skill describe the files address: Brewless serves the public files of an environment's bucket at `cdn.<domain>` (or `storage.cdn` in `brewless.yml`) through bunny.net and gives the containers `AWS_URL` with it once it answers with its certificate. Only files stored as public are served; an `AWS_URL` of your own always wins. Nothing changes in the package: Laravel's `s3` disk reads `AWS_URL` itself.

## 0.21.0 (3 November 2026)

- The `storage` cache takes locks. Laravel's own StorageStore has none, so `Cache::lock()`, a `ShouldBeUnique` job and `WithoutOverlapping` failed on it with "Call to undefined method StorageStore::lock()"; spatie/laravel-og-image did on every image it made. The package's store keeps the values in the bucket as before and takes the lock with Laravel's file lock on the container's own disk (`storage/framework/cache/locks`, or `lock_path` in the store's config): atomic within a container, not across containers. Nothing to set: `CACHE_STORE=storage` gets it.

## 0.20.1 (3 November 2026)

- A guest without a cookie goes without a session on a text answer that is not HTML too: `llms.txt`, a sitemap, a page as markdown, a stylesheet. Until now only an HTML page did, so such an answer set the session and `XSRF-TOKEN` cookies, the edge never kept it and every request woke the container; on coding.agency a check of `llms.txt` timed out on a cold start. An empty answer (204, or an empty GET) and JSON keep their cookies as before, since a script asks for those to get them, and an answer that carries the CSRF token keeps its session.

## 0.20.0 (2 November 2026)

- A request through the edge (with the edge secret) is HTTPS for the application. The edge forces HTTPS for every visitor but reaches the container over a connection of its own, so Laravel saw `http` and generated `http://` URLs for assets, links and redirects; a browser blocks such a stylesheet or script on an HTTPS page as mixed content. An application no longer has to trust its proxies for this.

## 0.19.0 (31 October 2026)

- `Brewless\Laravel\Capacity\CapacityClient` asks Brewless for a capacity boost on the environment's Serverless SQL Database: more vCPU for a while, for a peak the application knows is coming. `schedule()` plans one, `boost()` starts one now, `reschedule()` and `update()` change one that has not begun, `extend()` lets one run longer, `cancel()` calls one off, `status()` and `ready()` say where it stands, `databases()` lists what the environment may boost. It needs `BREWLESS_API_URL`, `BREWLESS_ENVIRONMENT` and `BREWLESS_CAPACITY_KEY`, which the Brewless console shows once when the owner switches the capacity key on (Business plan and up), to put in the environment's variables; without them every call throws `CapacityUnavailable` and sends nothing. Every request is signed like the databases client's. Brewless out of reach, a 5xx or a 429 is tried again after 0.5, 1 and 2 seconds with a new signature each time, then becomes `CapacityUnreachable`; a refusal is a `CapacityRefused` with the status, and for a 422 the fields. All extend `CapacityException`.
- `CapacityClient::fake()` puts an in-memory client in place of `CapacityApi` for an application's own tests, with `assertScheduled()`, `assertNotScheduled()`, `assertNothingScheduled()`, `assertCancelled()`, `assertNotCancelled()`, `markReady()` and `unreachable()`.
- The README describes capacity boosts with a ticket shop as the example, and the `brewless-databases` skill tells a coding agent how to use them.

## 0.18.5 (29 October 2026)

- The `brewless-databases` skill tells a coding agent that a Serverless SQL Database shares its sessions through a pooler, so a session setting of one client can reach another, and that `pg_dump` gets a database user of its own: it empties the `search_path` of its session, and an application query that lands there afterwards no longer finds its tables (`relation "cache_locks" does not exist` on PrivaSearch, three nights in a row).

## 0.18.4 (29 October 2026)

- Connecting that ends in "timeout expired" is tried again for a while too. A Scaleway Serverless SQL Database that scaled to zero wakes up when it is connected to and can take longer than the connect timeout; a release whose migrations were the first to reach the databases in the morning failed on it, once on the central database and once on an organisation's.

## 0.18.3 (29 October 2026)

- A query that cannot reach the database because the network is not there yet ("No route to host", "Network is unreachable") is tried again for a while, like one whose connection was lost. A container that just started from zero can need a few seconds before its private network carries traffic; until now its first query failed at once, and with it the scheduler tick or job that ran it.

## 0.18.2 (28 October 2026)

- The guidelines say to version a file in `public/` by its content, never by `filemtime()`: every file in a Brewless image carries the time of the commit, so a time-based `?v=` gives every file a new address on every deploy, and crawlers and open tabs then wake the container for the old addresses.

## 0.18.1 (28 October 2026)

- A page that asked an auth guard who is signed in (`@auth`, `auth()->user()`, the `auth` middleware) is never kept at the edge. The edge keeps one answer per address whatever cookies come along, so it would give a guest's page to a signed-in visitor, who would look signed out on it. Since 0.18 a guest's page on Laravel 13 can have no session, so such a page could otherwise be kept.

## 0.18.0 (28 October 2026)

- A guest without any cookie gets no session on a page that does not need one (`Http\Middleware\StartSessionWhenNeeded`, bound in place of Laravel's `StartSession`). A GET or HEAD without a cookie and without `Authorization`, whose page put nothing in the session but Laravel's own token, previous URL and empty flash bag, and whose answer does not carry the CSRF token, gets no session cookie and no `XSRF-TOKEN`, and the session is not stored. The edge may then keep the page. Such a request does not read the session store either, and garbage is collected only when a session is kept, so sessions in a database no longer wake it for a guest. Only an HTML page: an empty answer or JSON (Sanctum's `/sanctum/csrf-cookie`) keeps its cookies. A form, a page that puts something in the session, a streamed answer and every visitor with a cookie keep their session as before. On by itself on Laravel 13 only, whose CSRF check lets a same-origin request through without a token: a page whose script posts later on the `XSRF-TOKEN` cookie (Inertia, a Vue sign-in screen) would get a 419 on Laravel 12. `BREWLESS_STATELESS_GUESTS=true` turns it on there too, `false` turns it off.
- `Route::withoutSession(fn () => ...)` around a group and `->withoutSession()` on one route take `StartSession`, `ShareErrorsFromSession` and the CSRF middleware (`PreventRequestForgery` or `ValidateCsrfToken`) off those routes, for every visitor.
- The edge keeps a page an hour by default: `BREWLESS_EDGE_CACHE` goes from 300 to 3600. Every release empties the edge.
- **Upgrading:**
  - A guest without a cookie no longer gets a session cookie or `XSRF-TOKEN` on a page without a form, and that page is kept at the edge for an hour. A page that reads something per visitor without putting it in the session (a cookie of your own, the visitor's address) should set `Cache-Control: private` itself. Set `BREWLESS_STATELESS_GUESTS=false` for Laravel's behaviour. A browser that sends no `Sec-Fetch-Site` (Safari before 16.4) posts a form without a token only with the token: a page whose form posts by script without one gets a 419 there.
  - A page that only puts the CSRF token in a meta tag or JavaScript keeps its session: the token is in the answer. Use `Route::withoutSession()` when it does not need one.
  - Set `BREWLESS_EDGE_CACHE=300` to keep the old five minutes.

## 0.17.1 (28 October 2026)

- The README, the agent guideline and the `brewless-configuration` skill say that the edge must keep a page per hostname. One pull zone answers for a domain and every subdomain; bunny.net keeps a page per path unless it is told otherwise, and then the page of `example.com/` is what `shop.example.com/` gets. Brewless turns that on for every pull zone it manages from its release of 28 October 2026; an edge of your own needs it too, or `BREWLESS_EDGE_CACHE=0`.

## 0.17.0 (28 October 2026)

- An answer that cannot depend on who asked gets `Cache-Control: public, max-age=0, s-maxage=300`, so bunny.net answers the next request for that address itself and the container can sleep (Scaleway lets it sleep after 15 idle minutes; behind an edge that kept nothing, crawlers alone kept a public site awake). Only a GET or HEAD without cookies and without `Authorization`, not for `/_ops/*`, answered with a 200, 301, 308, 404 or 410, without a cookie or a session, without a `Cache-Control` the application set itself, and without a `Vary` other than `Accept-Encoding`. `BREWLESS_EDGE_CACHE` sets the seconds; `0` turns it off. Brewless empties the edge on every release.
- **Upgrading:** a route in the `web` group sets a session cookie and is not affected. A route without a session that answers differently on something the edge cannot see (the visitor's address, a header of your own, `Accept`) should set `Cache-Control` itself, for instance `->middleware('cache.headers:private')`.
- The guideline for coding agents and the `brewless-configuration` skill describe the edge cache.

## 0.16.0 (27 October 2026)

- The schedule runs in Europe/Amsterdam time: `->dailyAt('07:00')` means 07:00 in Amsterdam, in summer and in winter, unless the application sets `app.schedule_timezone` itself. `SCHEDULE_TIMEZONE` chooses another zone; `SCHEDULE_TIMEZONE=UTC` keeps the schedule as it was. Only the schedule changes: the zone the application stores and shows its times in stays its own.
- **Upgrading:** an application that left `app.schedule_timezone` unset and ran in UTC has its scheduled tasks move one hour earlier in winter and two in summer (a task at 03:00 now runs at 03:00 Amsterdam time, 02:00 or 01:00 UTC). Set `SCHEDULE_TIMEZONE=UTC` to keep the old times. Brewless calls the scheduler at those moments from version 2026-10-27 on (a task in Amsterdam time gets a cron at its UTC hour for winter and for summer).

## 0.15.1 (27 October 2026)

- Requires `aws/aws-sdk-php`. The `sqs` connection builds an `Aws\Sqs\SqsClient`, and the package did not say it needs one: an application without the SDK of its own (through `league/flysystem-aws-s3-v3`, for instance) only found out at the first job, which then failed with `Class "Aws\Sqs\SqsClient" not found`, every job, until the SDK was installed. Seen on Brewless itself when it moved to Scaleway Queues.

## 0.15.0 (27 October 2026)

- With `BREWLESS_MAIL_COPIES_*` (set by Brewless for an environment that sends through Scaleway Transactional Email), a copy of every mail sent, headers and content as it went out, goes to the environment's own bucket under the id Transactional Email queued it as. A failure is logged and never stops the mail. Without those variables, nothing changes.
- With `BREWLESS_MAIL_EVENTS_TOPIC`, `POST /_ops/mail-events` takes what Transactional Email reports of a mail from that topic, only with Scaleway's SNS signature (version 1, a certificate from `messaging.s3.fr-par.scw.cloud`), confirms the subscription at Scaleway only, and fires `Brewless\Laravel\Mail\MailEvent` with `bounced()` and `complained()`. Without the variable the route does not exist.
- Needs `illuminate/mail` and `illuminate/events`, which every Laravel application has.

## 0.14.0 (25 October 2026)

- With `BREWLESS_REDIS_NODES` (the nodes of a cache in cluster mode, set by Brewless with `cache.nodes` in `brewless.yml`) the `default` and `cache` redis connections become a phpredis cluster of those nodes, with their own user and password and the cluster's certificate over TLS. Without it, nothing changes.

## 0.13.0 (25 October 2026)

- On the test address (a name under `brewless.dev`) the session cookie is a `__Host-` cookie: its name gets the prefix, and it is Secure, for path `/` and without a domain. All test addresses share one domain, and a browser never lets one of them set or overwrite a `__Host-` cookie of another. A visitor's session on the test address starts anew once after the update. Your own domains keep the session cookie as it was.

## 0.12.0 (24 October 2026)

- A query whose database connection went away is tried again for up to `BREWLESS_DB_RETRY_SECONDS` (60), with pauses of 1, 2, 4 and then 8 seconds, instead of once at once. A managed database that restarts for maintenance (Scaleway's Serverless SQL Database: at most a minute, by default on Tuesdays 14:30–14:45 CEST) no longer fails the requests and jobs of that minute. Never inside a transaction. PostgreSQL's own "terminating connection due to administrator command" and "the database system is starting up" count as a lost connection too. Applies to the `pgsql` and `mysql` drivers, unless the application set a connection class of its own.

## 0.11.0 (24 October 2026)

- The right ops secret, and a queued job whose signature holds, always pass. Before, an address that gave a wrong secret ten times in a minute got a 404 for a minute whatever it sent, so anyone guessing from the same address as Brewless (the provider's front end, or the container's public `*.scw.cloud` address) could shut Brewless out of its release commands, the scheduler tick and the queue trigger. A wrong secret is still counted per address and answered with the same 404, and the address that reaches `ops.max_failures` is logged once (`brewless: an address keeps giving a wrong ops secret`).

- A signed job can no longer be run again by posting its message again. The signature now covers the moment the job was signed (`brewless_signed_at`) and its attempts, and a job is signed again when it goes back on its queue and when a failed job is retried (`queue:retry`, `/_ops/queue/retry`).
  - A job signed longer than `ops.job_max_age` seconds ago (`BREWLESS_JOB_MAX_AGE`, 3600), or more than a minute ahead of the clock, is dropped.
  - Each delivery runs once within that time, marked in the application's default cache by its signature: one that comes again is dropped, one that another request is still handling is answered with a 409 so the provider tries it again later. A delivery whose container stopped before it answered runs again after `ops.time_limit` (and a minute). A job that went back on its queue is a new delivery and runs. Without a cache that answers, a delivery runs.
  - **Upgrading:** a job signed by 0.10 or earlier carries no signing moment and is dropped (with a warning in the log). Let the queue at the provider run empty before updating, or accept that jobs queued just before the update are lost. Jobs on the `database` queue worked by `queue:work` are not checked and are not affected.
- A failure on an ops route or of a queued job is answered with `ok: false` and reported to the application's log, no longer with the exception's message, which may quote the data it failed on. A release command that fails is still named (`Release command "…" failed.` or `… ended with exit code …`), so Brewless can say which one stopped the release; why it failed is only in the log. The answer to a delivered job that broke is `{"ok": false}`.

## 0.10.1 (24 October 2026)

- The `brewless-configuration` skill describes `firewall` in `brewless.yml`, and tells an agent to ask before it adds bot control: that takes a paid Shield plan at bunny.net.

## 0.10.0 (24 October 2026)

- Without an edge secret, `X-Forwarded-For` keeps only the address the provider's own front end appended (the last entry, or as many as `BREWLESS_EDGE_HOPS` says), instead of the whole header as it arrived. A visitor who writes an address in front no longer chooses the one rate limits count. With an edge secret nothing changes.

## 0.9.0 (23 October 2026)

- Guidelines and skills for coding agents, in `resources/boost`. Laravel Boost finds them by itself (`boost:install`, `boost:update`).
  - A guideline loaded in every session: what Brewless is, and the rules an agent keeps on it.
  - Four skills: `brewless-deployment`, `brewless-configuration`, `brewless-operations` and `brewless-databases`.
- Without Boost, `vendor:publish --tag=brewless-skills` puts the skills in `.agents/skills`, and `--tag=brewless-skills-claude` in `.claude/skills`.

## 0.8.2 (23 October 2026)

- An empty list of release commands (`release: []` in `brewless.yml`) runs nothing and lets the release go on, instead of being refused. For an application without a database there is nothing to run.

## 0.8.1 (22 October 2026)

- A database name is lowercase letters, digits and dashes (`shop-1`), no longer underscores: Scaleway refuses a Serverless SQL Database whose name has an underscore (`invalid_arguments`, `name:constraint`), so `create('shop_1')` reached Brewless and failed there. The client now refuses an underscore before anything is sent, as Brewless does. A name with an underscore that 0.7.0 accepted is refused; none could be made.
- A name followed by a line break is refused too.

## 0.8.0 (22 October 2026)

- With `BREWLESS_REDIS_CA` (the certificate of a Scaleway Managed Database for Redis, base64), the `default` and `cache` redis connections speak TLS and trust that certificate only. Brewless sets it with `cache` in `brewless.yml`. Without it, nothing changes.

## 0.7.0 (22 October 2026)

- `Brewless\Laravel\Databases\DatabaseClient` asks Brewless for a database per tenant of the application while it runs: `create()`, `find()` (null when Brewless did not make it), `delete()` (removed at Scaleway at once; one that is gone already is fine), `waitUntilReady()` (looks every two seconds, 120 seconds at most) and `configured()`. It answers with a `DatabaseInfo` (name, status, host, port).
- It reads `BREWLESS_API_URL`, `BREWLESS_ENVIRONMENT` and `BREWLESS_DATABASES_KEY` (`brewless.databases`), which Brewless sets with `databases` in `brewless.yml`. Every request is signed with an HMAC-SHA256 of the method, the path, the time and the hash of the body; the key itself is never sent and never in an exception.
- A request has 15 seconds, 5 to connect. A refusal is a `RequestRefused` with the HTTP status, an unreachable Brewless a `BrewlessUnreachable`, and a database that does not become ready a `DatabaseNotReady`; all three are a `DatabaseException`.
- The package only calls Brewless when the application asks the client for a database.

## 0.6.0 (2026-10-21)

- A queued job is signed with a key derived from the application key (`APP_KEY`), no longer with the ops secret. Brewless gives the ops secret only to the containers that do ops work, so every job the container that serves visitors queued (a mail at sign-in, for instance) went out unsigned and the worker dropped it. Every container of an application has the application key.
- After a rotation of `APP_KEY`, a job signed with one of `app.previous_keys` still runs.
- A job signed by 0.5.x no longer holds: let the queue run empty before updating, or accept that jobs queued just before the update are dropped.

## 0.5.3 (2026-10-21)

- The signature of a queued job covers its content, not the way its JSON was written: the keys of every object are sorted and escaping is written one way before it is signed and checked. A message that Scaleway Queues delivered with the same content written differently no longer gets dropped. A job signed by 0.5.2 or earlier no longer holds; none from Scaleway Queues did.
- A dropped job is logged with what was different: whether it carried a signature, its keys in order, its size, its content type and whether the provider wrote it again with another encoder. What the job carries is never logged.

## 0.5.2 (2026-10-21)

- A request with the ops secret may run for `ops.time_limit` seconds (900) instead of PHP's 30 (`max_execution_time` in php.ini-production). Release commands, a queue run and `/_ops/command` were cut off after 30 seconds and answered with a server error. A longer limit, or none, is left as it is; a request without the secret keeps PHP's own.

## 0.5.1 (2026-10-20)

- On the test address the URLs the application generates (assets, links, redirects) keep the test address instead of the host of `APP_URL`, so a page loads its CSS and scripts from its own origin and a strict Content-Security-Policy no longer blocks them.

## 0.5.0 (2026-10-20)

- A request on the test address Brewless gives an environment (a name under `brewless.dev`, or the domains in `BREWLESS_PREVIEW_DOMAINS`) is handled as a request for the host of `APP_URL`, so an application bound to its own domain answers there. Every answer on it carries `X-Robots-Tag: noindex, nofollow`, and `/robots.txt` there disallows everything.

## 0.4.2 (2026-10-16)

- 0.4.1 signed a job before naming its queue in it, so no job of 0.4.1 holds. Use 0.4.2.

## 0.4.1 (2026-10-16)

- The signature of a queued job covers its whole payload, also what other packages add to it, such as the tenant a job of stancl/tenancy runs for. A job signed by 0.4.0 no longer holds: let the queue run empty before updating.

## 0.4.0 (2026-10-16)

- Every job the `sqs` and `database` connections queue is signed with the ops secret (`brewless_signature`, over its id, handler and data, after the command is serialised), and names the queue it went on.
- A queue trigger of the provider posts a job to `/` without any secret. A job whose signature holds runs there like a queue worker runs it (tries, backoff, `failed()`, the failed jobs table); one that is tried again goes back on its queue as a new message, counting its attempts. The answer is always a success, also when the job failed or its signature did not hold (then it is dropped and a warning logged): a refused message would be delivered again every half minute, without end.
- `GET /_ops/status` names the moments of the schedule (`schedule`: the cron expression, time zone and task of every event), so the scheduler can be called only then instead of every minute.

## 0.3.0 (2026-10-16)

- `POST /_ops/migrate` runs the release commands sent along as `commands`, in order, instead of `ops.release_commands`, and names each of them in its answer under `commands`. Brewless sends the `release` commands of a project's `brewless.yml` this way. Commands that never end or throw data away are refused before any runs.
- The trigger and `POST /_ops/queue` take `queues`: the queues to work, the first first. A tick that finds no job due on them does not start a worker.

## 0.2.1 (2026-10-15)

- The ops routes work when the application's cache cannot be reached, such as a database cache whose table the release commands have yet to make. The secret alone decides then; guesses are counted again once the cache answers.

## 0.2.0 (2026-10-07)

- An address that keeps guessing the ops secret is shut out for a minute, with the same 404.
- Behind the edge the visitor's address is the entry the edge appended to `X-Forwarded-For`; without the edge secret the header is dropped. `BREWLESS_EDGE_HOPS` for more than one proxy.
- A tick that finds no job due does not start a worker.
- Commands that throw data away are refused on `/_ops/command` (`ops.destructive`).
- A `config/brewless.php` of your own only names what it changes.
- The `sqs` connection gets the key of a queue at Scaleway Queues (`SQS_ACCESS_KEY_ID`, `SQS_SECRET_ACCESS_KEY`, `SQS_ENDPOINT`).

## 0.1.0 (2026-10-07)

First version.

- The ops routes a Brewless environment calls on its own containers: release commands, scheduler tick, queue, queue status, retry of failed jobs, one console command.
- Without `BREWLESS_OPS_SECRET` none of these routes exist.
- `TrustEdgeHost`: the visitor's hostname behind the edge, believed only with the edge secret and only for your own domains.
