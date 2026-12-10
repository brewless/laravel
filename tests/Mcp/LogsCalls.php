<?php

declare(strict_types=1);

namespace Brewless\Laravel\Tests\Mcp;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Middleware of the application's own, which brewless:mcp cannot know does not authenticate. */
final class LogsCalls
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }
}
