<?php

declare(strict_types=1);

namespace BadRush\Proxy\Http\Middleware;

use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\Models\ProxyOfflineEvent;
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

        if ($node === null || $node->status === 'disabled') {
            return response()->json(['error' => 'invalid_proxy_credentials'], 401);
        }

        $authMode = $node->verifyBearerTokenWithMode($bearer);
        if ($authMode === 'invalid') {
            return response()->json(['error' => 'invalid_proxy_credentials'], 401);
        }

        // Zero-downtime rotation completion: once the proxy authenticates with its new
        // bearer token, immediately revoke the previous grace-window token.
        if ($authMode === 'current' && $node->previous_token_hash !== null) {
            $node->forceFill([
                'previous_token_hash' => null,
                'token_grace_until' => null,
            ])->save();

            ProxyOfflineEvent::query()->create([
                'proxy_node_id' => $node->id,
                'event_type' => 'token_rotation_completed',
                'severity' => 'info',
                'occurred_at' => time(),
                'message' => sprintf('Proxy %s authenticated with rotated key; previous grace-window key revoked.', $node->site_code),
            ]);
        }

        $request->attributes->set(self::REQUEST_ATTRIBUTE, $node);

        return $next($request);
    }
}
