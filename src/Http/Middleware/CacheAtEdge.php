<?php

declare(strict_types=1);

namespace Brewless\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets the edge keep the answers that are the same for everybody.
 *
 * A serverless container sleeps only after a quiet spell (15 minutes at
 * Scaleway). Behind an edge that caches nothing, every visitor and every
 * crawler wakes it, so a public site hardly ever sleeps. This middleware gives
 * an answer `Cache-Control: public, max-age=0, s-maxage=<seconds>` when it
 * cannot depend on who asked:
 *
 * - the request is a GET or HEAD without cookies, without `Authorization` and
 *   without any other header that names the caller (identifies()), so nothing
 *   in it says who the visitor is, and not for `/_ops/*`;
 * - the answer is a 200, 301, 308, 404 or 410, sets no cookie, and no session
 *   was started for it; a 404 is kept for 60 seconds at most, because an
 *   address that is not there yet may be there a minute later;
 * - the application did not set `Cache-Control` itself: whatever it chose,
 *   `no-store`, `private` or a time of its own, stays as it is;
 * - it varies on nothing but `Accept-Encoding`, the only `Vary` an edge keeps
 *   apart;
 * - the page did not ask who is signed in (an auth guard was not used): the
 *   edge would give a guest's page to a signed-in visitor too;
 * - the edge keeps it under its own address: every query parameter is one
 *   the edge keeps a page apart by (queryKeptApart()). With `edge.vary_query`
 *   the edge leaves any other parameter out of the address, and with
 *   `edge.ignore_query` it keeps `/?ref=x` as `/`. A page that showed such a
 *   parameter (a search term, a message) would be given to everybody who
 *   asks for the address without it.
 *
 * `max-age=0` keeps it out of the browser's own cache. Brewless empties the
 * edge on every release, and it cannot empty a browser: so after a deploy no
 * visitor sees a page of the release before, and between deploys a page is at
 * most `s-maxage` seconds old.
 *
 * The edge must keep a page per hostname: one pull zone answers for a
 * domain and every subdomain. Brewless sets that on every pull zone it
 * manages.
 *
 * `brewless.edge.cache` holds the seconds (`BREWLESS_EDGE_CACHE`, 3600);
 * 0 turns it off.
 */
final class CacheAtEdge
{
    /** Answers that are the same on every request for the same address. */
    private const array CACHEABLE = [200, 301, 308, 404, 410];

    /** The longest a 404 is kept. */
    public const int NOT_FOUND_SECONDS = 60;

    /** Parts of a header name an application gives a key, a token or a session of its own. */
    private const array IDENTIFYING_PARTS = ['auth', 'token', 'api-key', 'apikey', 'secret', 'session', 'signature', 'tenant', 'xsrf'];

    /** Headers with which a script asks for data where a visitor gets a page. */
    private const array IDENTIFYING_HEADERS = ['x-requested-with', 'x-inertia'];

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $lookedBefore = $this->lookedAtTheUser();
        $response = $next($request);
        $seconds = (int) config('brewless.edge.cache', 0);

        // A page that asked who is signed in (@auth, auth()->user(), the auth middleware) answers a signed-in
        // visitor differently, and the edge keeps one answer per address whatever cookies come along.
        $personal = ! $lookedBefore && $this->lookedAtTheUser();

        if ($seconds > 0 && ! $personal && $this->anonymous($request) && self::queryKeptApart($request) && $this->sameForEverybody($request, $response)) {
            $kept = $response->getStatusCode() === 404 ? min($seconds, self::NOT_FOUND_SECONDS) : $seconds;
            $response->headers->set('Cache-Control', 'public, max-age=0, s-maxage='.$kept);
        }

        return $response;
    }

    /** Whether the application asked an auth guard for the visitor during this request. */
    private function lookedAtTheUser(): bool
    {
        return app()->resolved('auth') && app('auth')->hasResolvedGuards();
    }

    /** Nothing in the request says who is asking. */
    private function anonymous(Request $request): bool
    {
        // The package's own routes answer to a secret in a header of their own, and never to the edge.
        if ((! $request->isMethod('GET') && ! $request->isMethod('HEAD')) || $request->is('_ops', '_ops/*')) {
            return false;
        }

        if ($request->headers->has('Cookie') || $request->cookies->count() > 0) {
            return false;
        }

        foreach (array_keys($request->headers->all()) as $name) {
            if (self::identifies((string) $name)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a request header says who is asking, or asks for another form
     * of the same address: `Authorization` and `Proxy-Authorization`, the
     * names applications give a key or a token of their own (`X-Api-Key`,
     * `X-Auth-Token`, `X-Session-Id`, `X-XSRF-TOKEN`, `X-Tenant`), and
     * `X-Requested-With` and `X-Inertia`. The same list as the Rust crate
     * `brewless-laravel` (0.3.1).
     */
    public static function identifies(string $name): bool
    {
        $name = strtolower($name);

        // The edge's and Brewless's own proof is theirs, not the visitor's.
        if (str_starts_with($name, 'x-brewless-')) {
            return false;
        }

        if (in_array($name, self::IDENTIFYING_HEADERS, true)) {
            return true;
        }

        foreach (self::IDENTIFYING_PARTS as $part) {
            if (str_contains($name, $part)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the edge keeps the answer to this request under an address of
     * its own, query string and all. Not when the edge leaves a parameter
     * of it out of the address it keeps a page under: one that is not in
     * `brewless.edge.vary_query` (when that is set), or a query string that
     * is one parameter of `brewless.edge.ignore_query` alone, which the edge
     * matches as `ref=*` or `utm_*` against the whole query string. The
     * same rule as the Rust crate `brewless-laravel` and Laravel for Go.
     */
    public static function queryKeptApart(Request $request): bool
    {
        $query = (string) $request->server->get('QUERY_STRING', '');

        if ($query === '') {
            return true;
        }

        foreach (self::listed(config('brewless.edge.ignore_query')) ?? [] as $parameter) {
            $pattern = str_ends_with($parameter, '*') ? $parameter : $parameter.'=*';

            if (! str_contains($query, '&') && fnmatch(strtolower($pattern), strtolower($query), FNM_NOESCAPE)) {
                return false;
            }
        }

        $vary = self::listed(config('brewless.edge.vary_query'));

        if ($vary === null) {
            return true;
        }

        $seen = [];

        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }

            $name = urldecode(explode('=', $pair, 2)[0]);

            // A name the edge leaves out, or one given twice, of which the edge and the application may read another value.
            if (! in_array($name, $vary, true) || isset($seen[$name])) {
                return false;
            }

            $seen[$name] = true;
        }

        return true;
    }

    /**
     * A comma-separated list as Brewless gives it: null when it is not set,
     * no names for `-` or nothing.
     *
     * @return list<string>|null
     */
    private static function listed(mixed $value): ?array
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' || $value === '-' ? [] : array_values(array_filter(array_map(trim(...), explode(',', $value)), static fn (string $name): bool => $name !== ''));
    }

    private function sameForEverybody(Request $request, Response $response): bool
    {
        if (! in_array($response->getStatusCode(), self::CACHEABLE, true) || $response->headers->getCookies() !== []) {
            return false;
        }

        // A session StartSessionWhenNeeded left unstored on purpose sets no cookie and is not this visitor's.
        if ($request->hasSession() && $request->session()->isStarted() && $request->attributes->get(StartSessionWhenNeeded::SKIPPED) !== true) {
            return false;
        }

        return ! $this->chosenByApplication($response->headers) && $this->variesOnEncodingOnly($response);
    }

    /**
     * Whether the application set Cache-Control itself. Symfony fills in
     * `no-cache, private` (or `private, must-revalidate`) when nobody did,
     * and keeps what was set apart from what it computed. Laravel's error
     * pages copy that computed `no-cache, private` over as if it were set,
     * so exactly that pair counts as nobody's choice too: an application that
     * wants an answer kept away from the edge says `private` or `no-store`.
     */
    private function chosenByApplication(HeaderBag $headers): bool
    {
        /** @var array<string, bool|string> $chosen */
        $chosen = (fn (): array => $this->cacheControl)->call($headers);
        ksort($chosen);

        return $chosen !== [] && $chosen !== ['no-cache' => true, 'private' => true];
    }

    private function variesOnEncodingOnly(Response $response): bool
    {
        foreach ($response->getVary() as $header) {
            if (strtolower(trim($header)) !== 'accept-encoding') {
                return false;
            }
        }

        return true;
    }
}
