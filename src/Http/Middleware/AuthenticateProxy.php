<?php

declare(strict_types=1);

namespace BadRush\Proxy\Http\Middleware;

use BadRush\Proxy\Models\ProxyNode;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AuthenticateProxy
{
    public const REQUEST_ATTRIBUTE = 'librenms_proxy_node';

    public function handle(Request $request, Closure $next): Response
    {
        $proxyUuid = (string) $request->header('X-Proxy-Id', '');
        $bearer = $request->bearerToken();

        if ($proxyUuid === '' || $bearer === null || $bearer === '') {
            return response()->json(['error' => 'missing_proxy_credentials'], 401);
        }

        /** @var ProxyNode|null $node */
        $node = ProxyNode::query()->where('proxy_uuid', $proxyUuid)->first();

        if ($node === null || $node->status === 'disabled' || ! $node->verifyBearerToken($bearer)) {
            return response()->json(['error' => 'invalid_proxy_credentials'], 401);
        }

        $request->attributes->set(self::REQUEST_ATTRIBUTE, $node);

        return $next($request);
    }
}
