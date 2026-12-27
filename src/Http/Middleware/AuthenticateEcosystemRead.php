<?php

declare(strict_types=1);

namespace BadRush\Proxy\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authorizes read-only Cross-Plugin Ecosystem API endpoints via EITHER:
 * 1. An optional read-only Kiosk/NOC TV token (`LIBRENMS_PROXY_ECOSYSTEM_TOKEN`)
 *    passed in `X-Ecosystem-Token` or `Authorization: Bearer <token>`, OR
 * 2. An authenticated LibreNMS session with `global-read` or `plugin.admin` ability.
 */
final class AuthenticateEcosystemRead
{
    public function handle(Request $request, Closure $next): Response
    {
        $configuredToken = trim((string) config('librenms-proxy.ecosystem_api_token', ''));
        if ($configuredToken !== '') {
            $provided = trim((string) $request->header('X-Ecosystem-Token', ''));
            if ($provided === '') {
                $provided = trim((string) ($request->bearerToken() ?? ''));
            }
            if ($provided !== '' && hash_equals($configuredToken, $provided)) {
                return $next($request);
            }
        }

        $user = $request->user();
        if ($user === null) {
            return response()->json(['error' => 'unauthenticated'], 401);
        }

        if ($user instanceof Authorizable) {
            if (! $user->can('global-read') && ! $user->can('plugin.admin')) {
                return response()->json(['error' => 'forbidden'], 403);
            }
        }

        return $next($request);
    }
}
