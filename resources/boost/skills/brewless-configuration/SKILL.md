---
name: brewless-configuration
description: "Configures a Laravel application on Brewless: environment variables and secrets (brewless env:pull and env:push, Secret Manager), brewless.yml environments and container sizes, the PHP version, the BREWLESS_* variables of brewless/laravel, and the server files docker/Caddyfile, docker/php.ini and docker/entrypoint.sh. Use when the user wants to add or change an environment variable, APP_URL, a secret, brewless.yml settings, memory, CPU, timeouts, PHP settings, response headers, Cache-Control and the edge cache, or the FrankenPHP/Caddy configuration of a Brewless environment."
license: MIT
metadata:
  author: brewless
---

# Configuring a Brewless environment

Docs: https://docs.brewless.eu/running/variables, https://docs.brewless.eu/reference/brewless-yml and https://docs.brewless.eu/deployments/server-configuration

## Environment variables

The variables of an environment live in the customer's own Scaleway Secret Manager. Brewless keeps only their names and revisions, never a value.

```bash
brewless env:pull production      # writes .env.production, first line notes the revision
# edit .env.production
brewless env:push production      # replaces ALL variables of the environment with the file
```

- `env:push` replaces everything, comments included. Always pull first and edit that file; never push a file that was written from scratch. A push over a revision someone else saved is refused; the client names the variables it would remove and asks before it removes them.
- `--direct` reads or writes straight from this machine with the user's own Scaleway key (`SCW_SECRET_KEY` or the `scw` profile), so the values never pass through Brewless.
- **Never commit `.env.<environment>`**: make sure it is git-ignored. Do not print secret values back to the user unprompted.
- **A change reaches the containers with the next deploy.** Ask before you deploy.
- Ask before you run `env:push` on any environment: it is a change to a running system.

### Plain values in brewless.yml

Values that are not secret may live in `brewless.yml`. A deploy writes them into a new revision:

```yaml
environments:
  production:
    variables:
      APP_LOCALE: nl
      LOG_LEVEL: warning
```

A name that looks like a secret is refused here: one with `KEY`, `SECRET`, `PASSWORD`, `TOKEN`, `CREDENTIALS`, `PRIVATE`, `DSN`, `SALT` or `AUTH` as a word. A variable set in the file cannot be changed in the console or with `env:push`; change the file and deploy.

### Variables Brewless sets

Do not set these by hand; Brewless writes them on every deploy:
- `BREWLESS_OPS_SECRET` (release and worker containers only)
- `BREWLESS_EDGE_SECRET`, and `BREWLESS_EDGE_SECRET_PREVIOUS` for as long as a replacement takes
- `BREWLESS_DOMAINS`
- `RELEASE`
- with a cache: `BREWLESS_REDIS_CA`, `REDIS_*`
- with databases per tenant: `BREWLESS_API_URL`, `BREWLESS_ENVIRONMENT`, `BREWLESS_DATABASES_KEY`
- with Transactional Email: `MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`, `BREWLESS_MAIL_EVENTS_TOPIC`, `BREWLESS_MAIL_COPIES_*` (once; a value the user changed is kept)

`APP_URL` stays as the user set it. After a domain is added, `brewless domain:add` offers to set `APP_URL` to it.

## brewless.yml

`brewless.yml` sits in the project root and belongs in the repository. A key left out keeps what stands; an unknown key is refused by name. Check a change with `brewless plan <environment>` before deploying.

```yaml
organisation: acme
application: shop
framework: laravel
php: "8.6"                 # 8.3, 8.4, 8.5 or 8.6; left out: 8.4
environments:
  production:
    kind: production       # production, staging or development
    region: fr-par         # fr-par, nl-ams, pl-waw, it-mil
    web:
      memory: 1024         # MB
      cpu: 560             # thousandths of a vCPU
      timeout: 60          # seconds per request
      min: 1               # 0 lets the container sleep
      max: 10
      concurrency: 50
    worker:
      queues: [default, mail]
    scheduler: true
```

- **Sizes.** Memory is 128 to 12288 MB and CPU 70 to 6000. Memory must be at least the CPU and at most 4 times it. Give one and the other follows Scaleway's pairing.
- **Timeouts** are 10 to 3600 seconds.
- Sizes and scale set in the file cannot be changed with `brewless scale` or in the console.
- **Framework.** `framework` is `laravel`, `laravel-go`, `laravel-rust`, `symfony` or `generic`. This package is for Laravel on PHP; Laravel for Go uses the module `github.com/brewless/laravel-go`, Laravel for Rust the crate `brewless-laravel`, both in beta: https://docs.brewless.eu/getting-started/laravel-for-go and https://docs.brewless.eu/getting-started/laravel-for-rust.
- **Security updates.** `runtime_updates` (default `true`) lets Brewless put a fixed PHP or base image under the live release by itself and mail the owners; `false` leaves it to the next deploy. See https://docs.brewless.eu/deployments/security-updates.
- **Old domains.** `redirect_domains` (at most 4) sends every request for an old domain to an `https://` address with a 301 from the edge, with `keep_path: true` to carry the path along. Never one of `domains`.
- **Next to the application.** `realtime: true` runs Laravel Reverb in a container of its own for broadcasting (beta; browsers connect to `ws.<domain>` straight, not through bunny.net). `services` runs a program that is not PHP from a directory with a Dockerfile, built and pushed with `brewless service:push <environment>`; `private: true` keeps it on the Private Network. See https://docs.brewless.eu/running/realtime and https://docs.brewless.eu/running/services.
- **Mail.** A production environment with a domain gets Scaleway Transactional Email at its next deploy, unless the variables already have a `MAIL_MAILER` (never replaced) or the file says `mail: false`. `mail` is `scaleway`, `lettermint`, `false`, or a map with `mailer`, `domain` and `keep_days` (days a copy of each mail is kept in the environment's own bucket, 0 to 30). Do not put `MAIL_MAILER` under `variables` next to `mail`: that is refused. The DNS records are written only after the user says yes (`brewless deploy --mail-records`); never pass that flag on their behalf. Bounces reach the app as `Brewless\Laravel\Mail\MailEvent`. See https://docs.brewless.eu/running/mail.
- **Firewall.** See [The firewall](#the-firewall-bunnynet-shield) below.

## The edge cache

The web container sleeps after 15 idle minutes; every request that reaches it starts the count again. `brewless/laravel` (`Http\Middleware\CacheAtEdge`) therefore gives an answer `Cache-Control: public, max-age=0, s-maxage=<BREWLESS_EDGE_CACHE>` (3600 seconds, `0` turns it off) when it cannot depend on who asked: a GET or HEAD without cookies, without `Authorization` and without another header that names the caller (a name holding `auth`, `token`, `api-key`, `apikey`, `secret`, `session`, `signature`, `tenant` or `xsrf`, and `X-Requested-With`, `X-Inertia`), not for `/_ops/*`, answered with a 200, 301, 308, 404 (kept 60 seconds at most) or 410, without a cookie, without a started session, without a `Cache-Control` the application set and without a `Vary` other than `Accept-Encoding`, and on a page that did not ask an auth guard who is signed in (`@auth`, `auth()->user()`). bunny.net then answers the next request for that address itself. Every release empties the edge, and `max-age=0` keeps the page out of browsers. A pull zone Brewless manages keeps a page per hostname; an edge the user set up themselves must vary its cache by hostname too, or a subdomain gets the page of the domain (set `BREWLESS_EDGE_CACHE=0` until it does).

- **Sessions on public pages.** From version 0.18 a guest without any cookie gets no session (no session cookie, no `XSRF-TOKEN`, nothing stored) on a page that puts nothing in the session and whose answer does not contain the CSRF token; that page can be kept. A page with a form, or one that calls `session()->put()` or flashes, keeps its session. `Route::withoutSession(fn () => ...)` or `->withoutSession()` on a route takes the session, its errors and the CSRF check off for everybody; use it for pages that show the token (a meta tag, Inertia, Livewire) but need no session. Only HTML pages, and by itself only on Laravel 13 (its CSRF check accepts a same-origin request without a token; on Laravel 12 an Inertia or Vue page that posts on the `XSRF-TOKEN` cookie would get a 419): `BREWLESS_STATELESS_GUESTS=true` turns it on on Laravel 12, `false` turns it off. Before 0.18, take the middleware off by hand: `->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])` (`ValidateCsrfToken` on Laravel 12).
- **Keep a page out** by setting `Cache-Control` yourself: `->middleware('cache.headers:private')`, or `no-store`. Do that when the answer depends on what the edge does not see: the visitor's address, a header of your own, or `Accept` (the edge keeps one answer per address and ignores `Vary`).
- **An API behind a login, a key or a signature is never kept.** Put `no-store` on the whole route group (`->middleware('cache.headers:no_store;private')` or a middleware of your own), not per route: a route added later then cannot forget it. The caller headers above keep most such requests out already, but only when the header's name holds one of those parts; an answer kept for a signed GET goes to every caller of that address, a 404 included, until the next release. Before v1.14.3 of this package a 404 was kept as long as a page, and a header named `X-…-Signature` did not count as a caller.
- **Check it** after a deploy with `curl -sI https://<domain>/<page>` twice: `cdn-cache: HIT` on the second answer. See https://docs.brewless.eu/running/edge-cache.
- **`edge.refuse` holds at most 20 paths**, each at most 200 characters, a path with a first segment of its own and `*` for anything after it (`/og-image/*`), or an extension for every folder (`*.php`, letters and digits); never `/_ops` or `/.well-known`. A longer list is refused when the file is checked, also on a push. Group paths under a shared prefix with `*` instead of listing each one; common scanner addresses (`/wp-login.php`, `/.env` and the like) are refused by the edge already and need no entry. `edge.require_xhr` has the same limit of 20.
- **More the edge can answer**: pages it lost (`keep_pages`), a page that changed without a release (`Edge::publish()`), redirects, search, MCP discovery, only the paths of the site (`edge.only`) and a private container address (`private_origin`). See the `brewless-edge-publishing` skill; public rows for an API go in the `brewless-edge-data` skill.

## The firewall: bunny.net Shield

A new environment with bunny.net in front gets a Shield zone on **Shield Basic** (free) at its first deploy, also when `brewless.yml` says nothing; `firewall: false` keeps it off, and an older environment gets one only with `firewall: {}` or more. See https://docs.brewless.eu/running/firewall.

```yaml
environments:
  production:
    firewall:
      profile: standard          # monitor (only records), standard, strict, custom; a setting named next to it wins
      rate_limit: 300            # per address per 10 s; 429 for a minute
      rate_limit_sensitive: 5    # /login, /register, /forgot-password, ... plus rate_limit_paths
      rate_limit_paths: [/checkout]
      waf_log_only: [942100]     # rules that only record
    bots:                        # known crawlers per group: allow, block or none
      ai_training: block
```

- **Start an existing application on `monitor`**, look at what matched in the console for a while, put rules that catch real visitors in `waf_log_only`, then move to `standard`. `brewless plan` names what a change of profile changes.
- Choose `rate_limit` well above what a real visitor does in ten seconds; many people behind one address (a school, an office) need `rate_limit: 1000`. Laravel's own login throttling stays.
- **Shield Advanced and up cost money at bunny.net** (Advanced from $9.50 a month per pull zone, billed to the customer's own bunny.net account): `bot_control`, `rules`, `rate_limits`, `threat_lists`, `rate_limit_key: ip_ja4`, `bot_sensitivity`, `unbranded_pages`, `upload_scanning` (Shield's virus scanner on uploads through the pull zone, `log` or `block`) and `api_guardian` (requests to listed API endpoints checked against the OpenAPI document). On Basic a deploy leaves them out and says so. **A deploy never changes the plan**: that is done in the console, on the environment's Security card, by someone who agrees to the price. Ask the user before adding any of these, and never change the plan yourself.
- **Bot detection (`bot_control`) is off unless the file names it, and then works only on the login and form paths.** bunny.net's bot detection answers every page it looks at with `no-store`, a cookie and a fingerprinting script, also with `log`, so the edge keeps none of those pages and every visit wakes the container. With `bot_control: challenge` or `log`, a deploy puts an edge rule on the pull zone that keeps it to `/login`, `/register`, `/forgot-password`, `/reset-password`, `/two-factor-challenge`, `/contact` and the paths of `rate_limit_paths` (each with what is below it). Add a form of the application (`/checkout`, `/quote`) to `rate_limit_paths` to give it bot detection too. `bot_control_scope: everywhere` puts it on every page; never suggest that for a site that should scale to zero, and only after the user agrees that the edge then keeps no page. The `strict` profile and emergency mode challenge on the same paths. See https://docs.brewless.eu/running/firewall#only-on-login-and-form-paths.
- A deploy puts back firewall settings someone changed in bunny.net's dashboard (drift), and leaves rules made there alone.
- The WebSocket connections of `realtime` do not go through Shield.
- For an agreed pentest or certification scan the firewall stays on: a **scan session** in the console lets only the scanner's addresses through for at most 72 hours. Never suggest turning the firewall off for a scan.

## What a push may change

With Deploy on push, the `brewless.yml` in a pushed commit may only change `web`, `worker`, `release` and `variables` of its environment. Everything else (the `edge` and `firewall` blocks, a database, storage, a cache, domains, realtime) needs someone who may manage the application: `brewless deploy <environment>` by an owner or admin, or **Deploy the newest commit** on the Deploy on push page in the console, pressed by one. A push that changes more is refused and deploys nothing. So when you change `edge` or `firewall`, tell the user it goes live with their own `brewless deploy`, not with the push; do not run that deploy for them unasked.

## Server files

Commit any of these and the next build puts it in the image in place of the default:

| File | Replaces |
| --- | --- |
| `docker/Caddyfile` | The FrankenPHP/Caddy configuration |
| `docker/php.ini` | Brewless's PHP settings (`conf.d/zz-brewless.ini`) |
| `docker/entrypoint.sh` | The start script |

Each replaces its default **as a whole**: copy the default from the docs and change what you need. A file that is a symbolic link is not taken.

### What a Caddyfile has to keep

- `:{$PORT:8080}` as the address.
- `auto_https off` in the global block.
- `frankenphp` and `php_server`.
- `root * /app/public`.

### What a Caddyfile must not do

- Answer `/` or `/_ops/...` itself.
- Redirect every hostname but one, or put a password on the whole site.
- Declare a `worker`: FrankenPHP worker mode and Octane are refused at build time.

Put new directives inside the `:{$PORT:8080}` block, before `php_server`.

### php.ini

Keep `variables_order = EGPCS` (otherwise `$_ENV` stays empty) and `opcache.validate_timestamps = 0`. When raising `memory_limit`, raise the container's `web.memory` in `brewless.yml` too: up to `concurrency` requests share it.

## Package settings

`php artisan vendor:publish --tag=brewless-config` publishes `config/brewless.php`. It holds the default release commands, the queue time and tries, and the commands to refuse. It only has to name what it changes.

## Tools for agents in the browser (WebMCP)

Register WebMCP tools in a service provider with `Brewless\Laravel\WebMcp\WebMcp` and put `@webmcp` in the layout's `<head>`: `data()` for what the application knows, `fetch()` for a GET route of its own, given as a path. They only read. Something that sends, buys or deletes stays a form the visitor sends; give it `toolname` and `tooldescription`, never `toolautosubmit`. Never put one visitor's data in a tool: the page it is on is kept at the edge. A tool of the page's own goes through `window.BrewlessWebMcp.register()`.

## With Brewless MCP

When the organisation's Brewless MCP server is connected (see the `brewless-mcp` skill), it reads configuration but never a value.

- `list_environment_variable_names` gives the names of the latest revision, which ones are still missing, and which are reserved. `get_secret_metadata` gives the revisions: names added and removed, who and when.
- To add or change values, `plan_configuration_changes` takes the key names only and returns a one-time link where a person enters the values in the Brewless console. Show the link. **Never ask the person to paste a value into the chat**, and never send one to a tool.
- `brewless env:pull` and `brewless env:push` stay the way to edit variables from this machine, after the user agreed.
- `get_environment_configuration`, `compare_environment_configuration` and `get_edge_configuration` read the effective settings; `plan_environment_changes` shows what a `brewless.yml` change would do.
- `get_firewall_configuration` reads Shield as it stands; `plan_firewall_changes` shows what a `firewall` change would do and its tier. Weakening the firewall on production is a change request with a fresh sign-in.
- A change reaches the containers with the next deploy, as above.
