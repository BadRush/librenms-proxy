<?php

declare(strict_types=1);

namespace BadRush\Proxy\Http\Controllers;

use BadRush\Proxy\Services\ProxyEcosystemService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * Read-only Cross-Plugin Ecosystem JSON API consumed by sibling LibreNMS v2 plugins
 * (`badrush/weathermap-v2` live SVG/Kiosk overlays & `badrush/librenms-grapher` NOC TV boards).
 */
final class EcosystemApiController extends Controller
{
    public function __construct(
        private readonly ProxyEcosystemService $ecosystem,
    ) {}

    public function summary(): JsonResponse
    {
        return $this->jsonResponse($this->ecosystem->getSummary());
    }

    public function branches(Request $request): JsonResponse
    {
        $siteCode = $this->optionalString($request->query('site_code'));

        return $this->jsonResponse([
            'schema_version' => ProxyEcosystemService::SCHEMA_VERSION,
            'branches' => $this->ecosystem->getBranches($siteCode),
        ]);
    }

    public function devices(Request $request): JsonResponse
    {
        $siteCode = $this->optionalString($request->query('site_code'));
        $rawIds = $this->optionalString($request->query('device_ids'));
        $deviceIds = null;

        if ($rawIds !== null) {
            $parsed = [];
            foreach (explode(',', $rawIds) as $part) {
                $trimmed = trim($part);
                if (ctype_digit($trimmed) && (int) $trimmed > 0) {
                    $parsed[] = (int) $trimmed;
                }
            }
            $deviceIds = $parsed !== [] ? array_values(array_unique($parsed)) : null;
        }

        return $this->jsonResponse([
            'schema_version' => ProxyEcosystemService::SCHEMA_VERSION,
            'devices' => $this->ecosystem->getDevices($siteCode, $deviceIds),
        ]);
    }

    public function device(int $deviceId): JsonResponse
    {
        $status = $this->ecosystem->getDeviceStatus($deviceId);
        if ($status === null) {
            return $this->jsonResponse(['error' => 'device_not_proxy_managed'], 404);
        }

        return $this->jsonResponse([
            'schema_version' => ProxyEcosystemService::SCHEMA_VERSION,
            'device' => $status,
        ]);
    }

    public function topology(Request $request): JsonResponse
    {
        $siteCode = $this->optionalString($request->query('site_code'));

        return $this->jsonResponse([
            'schema_version' => ProxyEcosystemService::SCHEMA_VERSION,
            'links' => $this->ecosystem->getTopologyLinks($siteCode),
        ]);
    }

    public function grapher(Request $request): JsonResponse
    {
        $siteCode = $this->optionalString($request->query('site_code'));
        $rawDevId = $request->query('device_id');
        $deviceId = is_numeric($rawDevId) && (int) $rawDevId > 0 ? (int) $rawDevId : null;

        return $this->jsonResponse($this->ecosystem->getGrapherMetrics($siteCode, $deviceId));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function jsonResponse(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [
            'Cache-Control' => 'private, max-age=10',
            'X-Proxy-Ecosystem-Version' => (string) ProxyEcosystemService::SCHEMA_VERSION,
        ]);
    }

    private function optionalString(mixed $val): ?string
    {
        if (! is_string($val) || trim($val) === '') {
            return null;
        }

        return trim($val);
    }
}
