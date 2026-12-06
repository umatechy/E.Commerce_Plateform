<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Tenancy\Support\Edition;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ADR-006 §3.3 — in the Standalone Edition the platform's own surfaces do
 * not exist: they answer 404, as if never built, before authentication or
 * any controller runs. The list is Edition::platformOnlyPaths(), the one
 * place it is kept.
 *
 * Admin pages are matched only on the admin host (APP_URL), so a storefront
 * path on the store's domain is never affected.
 */
final class EnforceEdition
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! Edition::isSingleStore()) {
            return $next($request);
        }

        $paths = Edition::platformOnlyPaths();
        $path = trim($request->path(), '/');

        if (str_starts_with($path, 'api/v1/')) {
            if (Edition::matches(substr($path, strlen('api/v1/')), $paths['api'])) {
                return response()->json([
                    'message' => 'Not available in this edition.',
                    'code' => 'not_in_this_edition',
                ], 404);
            }

            return $next($request);
        }

        if ($request->getHost() === $this->adminHost() && Edition::matches($path, $paths['admin'])) {
            abort(404);
        }

        return $next($request);
    }

    private function adminHost(): string
    {
        return (string) parse_url((string) config('app.url'), PHP_URL_HOST);
    }
}
