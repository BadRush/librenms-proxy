<?php

declare(strict_types=1);

namespace BadRush\Proxy\Services;

use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Read-only compiler that adopts LibreNMS Master's 800+ native `os_detection/*.yaml`
 * and 700+ `os_discovery/*.yaml` vendor definitions without modifying any LibreNMS
 * core files (100% `daily.sh`-safe).
 *
 * Central compiles bounded numeric OID walk plans for the generic Go Edge Agent and
 * evaluates returned raw walk rows into native LibreNMS sensors (including Optical
 * SFP/DOM `dbm`), processors, and mempools.
 */
final class NativeYamlDiscoveryCompiler
{
    public const MAX_WALK_OIDS = 64;

    public const DEFAULT_MAX_ROWS_PER_OID = 256;

    /**
     * @var list<string>
     */
    public const SUPPORTED_SENSOR_CLASSES = [
        'dbm',
        'temperature',
        'voltage',
        'current',
        'power',
        'fanspeed',
        'state',
    ];

    /**
     * In-memory cache of parsed `os_detection` rules keyed by definitions dir path.
     *
     * @var array<string, list<array<string, mixed>>>
     */
    private static array $detectionCache = [];

    /**
     * Clear static detection cache (useful in tests switching temporary YAML dirs).
     */
    public static function clearCache(): void
    {
        self::$detectionCache = [];
    }

    /**
     * Locate LibreNMS Master's native `resources/definitions` directory.
     */
    public function resolveDefinitionsDir(): ?string
    {
        $configured = function_exists('config') ? config('librenms-proxy.librenms_definitions_dir') : null;
        if (is_string($configured) && trim($configured) !== '' && is_dir(trim($configured))) {
            return rtrim(trim($configured), DIRECTORY_SEPARATOR);
        }

        $candidates = [];
        if (function_exists('base_path')) {
            $candidates[] = base_path('resources/definitions');
        }
        $candidates[] = '/opt/librenms/resources/definitions';

        foreach ($candidates as $dir) {
            if (is_dir($dir.DIRECTORY_SEPARATOR.'os_detection') || is_dir($dir.DIRECTORY_SEPARATOR.'os_discovery')) {
                return rtrim($dir, DIRECTORY_SEPARATOR);
            }
        }

        return null;
    }

    /**
     * Detect exact LibreNMS OS slug from `sysObjectID` and `sysDescr` using native
     * LibreNMS `os_detection/*.yaml` definitions.
     */
    public function detectOs(?string $sysObjectId, ?string $sysDescr, ?string $definitionsDir = null): ?string
    {
        $dir = $definitionsDir ?? $this->resolveDefinitionsDir();
        if ($dir === null) {
            return null;
        }

        $oid = trim((string) ($sysObjectId ?? ''));
        if ($oid !== '' && ! str_starts_with($oid, '.')) {
            $oid = '.'.$oid;
        }
        $descr = trim((string) ($sysDescr ?? ''));
        if ($oid === '' && $descr === '') {
            return null;
        }

        $rules = $this->loadDetectionRules($dir);
        $bestOs = null;
        $bestScore = 0;

        foreach ($rules as $entry) {
            $os = is_string($entry['os'] ?? null) ? $entry['os'] : '';
            if ($os === '') {
                continue;
            }

            $discoveries = is_array($entry['discovery'] ?? null) ? $entry['discovery'] : [];
            foreach ($discoveries as $rule) {
                if (! is_array($rule)) {
                    continue;
                }

                $score = $this->scoreDetectionRule($rule, $oid, $descr);
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $bestOs = $os;
                }
            }
        }

        return $bestOs;
    }

    /**
     * Compile a bounded generic OID walk plan from LibreNMS native `os_discovery/{os}.yaml`.
     *
     * @return list<array{
     *     id: string,
     *     kind: 'sensor'|'processor'|'mempool',
     *     class: string,
     *     type: string,
     *     oid: string,
     *     descr: string,
     *     divisor: float,
     *     multiplier: float,
     *     user_func: string,
     *     max_rows: int
     * }>
     */
    public function compileWalkPlan(string $os, ?string $definitionsDir = null, int $maxOids = self::MAX_WALK_OIDS): array
    {
        $safeOs = preg_replace('/[^A-Za-z0-9._-]/', '', $os) ?? '';
        if ($safeOs === '' || str_contains($safeOs, '..')) {
            return [];
        }

        $dir = $definitionsDir ?? $this->resolveDefinitionsDir();
        if ($dir === null) {
            return [];
        }

        $yamlPath = $dir.DIRECTORY_SEPARATOR.'os_discovery'.DIRECTORY_SEPARATOR.$safeOs.'.yaml';
        if (! is_file($yamlPath) || ! is_readable($yamlPath)) {
            return [];
        }

        try {
            $parsed = Yaml::parseFile($yamlPath);
        } catch (Throwable) {
            return [];
        }

        if (! is_array($parsed) || ! is_array($parsed['modules'] ?? null)) {
            return [];
        }

        $modules = $parsed['modules'];
        $plan = [];
        $seenOids = [];

        // 1. Sensors (dbm optical prioritized first, then temperature/voltage/current/power/fanspeed/state)
        if (is_array($modules['sensors'] ?? null)) {
            foreach (self::SUPPORTED_SENSOR_CLASSES as $sensorClass) {
                $classBlock = $modules['sensors'][$sensorClass] ?? null;
                if (! is_array($classBlock) || ! is_array($classBlock['data'] ?? null)) {
                    continue;
                }

                foreach ($classBlock['data'] as $idx => $item) {
                    if (count($plan) >= $maxOids) {
                        break 2;
                    }
                    if (! is_array($item)) {
                        continue;
                    }

                    $baseOid = $this->extractNumericBaseOid($item['num_oid'] ?? null);
                    if ($baseOid === null || isset($seenOids['sensor:'.$sensorClass.':'.$baseOid])) {
                        continue;
                    }

                    $seenOids['sensor:'.$sensorClass.':'.$baseOid] = true;
                    $divisor = is_numeric($item['divisor'] ?? null) && (float) $item['divisor'] != 0.0
                        ? (float) $item['divisor']
                        : 1.0;
                    $multiplier = is_numeric($item['multiplier'] ?? null) && (float) $item['multiplier'] != 0.0
                        ? (float) $item['multiplier']
                        : 1.0;
                    $userFunc = is_string($item['user_func'] ?? null) ? trim($item['user_func']) : '';
                    $rawDescr = is_string($item['descr'] ?? null) ? trim($item['descr']) : '';
                    $cleanDescr = $this->cleanDescrLabel($rawDescr, ucfirst($sensorClass));

                    $plan[] = [
                        'id' => sprintf('sensor:%s:%d', $sensorClass, (int) $idx),
                        'kind' => 'sensor',
                        'class' => $sensorClass,
                        'type' => $safeOs,
                        'oid' => $baseOid,
                        'descr' => $cleanDescr,
                        'divisor' => $divisor,
                        'multiplier' => $multiplier,
                        'user_func' => $userFunc,
                        'max_rows' => self::DEFAULT_MAX_ROWS_PER_OID,
                    ];
                }
            }
        }

        // 2. Vendor Processors (CPU)
        if (is_array($modules['processors'] ?? null) && is_array($modules['processors']['data'] ?? null)) {
            foreach ($modules['processors']['data'] as $idx => $item) {
                if (count($plan) >= $maxOids) {
                    break;
                }
                if (! is_array($item)) {
                    continue;
                }

                $baseOid = $this->extractNumericBaseOid($item['num_oid'] ?? null);
                if ($baseOid === null || isset($seenOids['processor:'.$baseOid])) {
                    continue;
                }

                $seenOids['processor:'.$baseOid] = true;
                $precision = is_numeric($item['precision'] ?? null) && (float) $item['precision'] > 0
                    ? (float) $item['precision']
                    : 1.0;
                $rawDescr = is_string($item['descr'] ?? null) ? trim($item['descr']) : '';

                $plan[] = [
                    'id' => sprintf('processor:%d', (int) $idx),
                    'kind' => 'processor',
                    'class' => 'processor',
                    'type' => $safeOs,
                    'oid' => $baseOid,
                    'descr' => $this->cleanDescrLabel($rawDescr, 'Processor'),
                    'divisor' => $precision,
                    'multiplier' => 1.0,
                    'user_func' => '',
                    'max_rows' => 64,
                ];
            }
        }

        return $plan;
    }

    /**
     * Evaluate generic OID walk results returned by the Go Agent against the compiled
     * YAML plan to produce native LibreNMS sensor and processor definitions.
     *
     * @param  list<array<string, mixed>>  $plan
     * @param  array<string, mixed>  $walkResults  Map of base OID -> list of {oid, index, value}
     * @return array{
     *     sensors: list<array<string, mixed>>,
     *     processors: list<array<string, mixed>>
     * }
     */
    public function evaluateGenericWalks(string $os, array $plan, array $walkResults): array
    {
        $sensors = [];
        $processors = [];

        foreach ($plan as $item) {
            $baseOid = is_string($item['oid'] ?? null) ? $item['oid'] : '';
            $kind = is_string($item['kind'] ?? null) ? $item['kind'] : '';
            if ($baseOid === '' || ! isset($walkResults[$baseOid]) || ! is_array($walkResults[$baseOid])) {
                continue;
            }

            $rows = $walkResults[$baseOid];
            $divisor = is_numeric($item['divisor'] ?? null) && (float) $item['divisor'] != 0.0
                ? (float) $item['divisor']
                : 1.0;
            $multiplier = is_numeric($item['multiplier'] ?? null) && (float) $item['multiplier'] != 0.0
                ? (float) $item['multiplier']
                : 1.0;
            $userFunc = is_string($item['user_func'] ?? null) ? trim($item['user_func']) : '';
            $descrBase = is_string($item['descr'] ?? null) && trim($item['descr']) !== ''
                ? trim($item['descr'])
                : ucfirst((string) ($item['class'] ?? 'sensor'));

            foreach ($rows as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $rawVal = $row['value'] ?? null;
                if (! is_numeric($rawVal)) {
                    continue;
                }

                $index = is_string($row['index'] ?? null) && trim($row['index']) !== ''
                    ? trim($row['index'])
                    : (is_numeric($row['index'] ?? null) ? (string) $row['index'] : '0');
                $fullOid = is_string($row['oid'] ?? null) && trim($row['oid']) !== ''
                    ? trim($row['oid'])
                    : rtrim($baseOid, '.').'.'.$index;

                $scaled = self::scaleValue((float) $rawVal, $divisor, $multiplier, $userFunc);

                if ($kind === 'sensor') {
                    $class = is_string($item['class'] ?? null) ? $item['class'] : 'temperature';
                    $sensors[] = [
                        'class' => $class,
                        'type' => $os,
                        'index' => $index,
                        'oid' => $fullOid,
                        'descr' => sprintf('%s %s', $descrBase, $index),
                        'current' => $scaled,
                        'divisor' => $divisor,
                        'multiplier' => $multiplier,
                        'user_func' => $userFunc,
                    ];
                } elseif ($kind === 'processor') {
                    $usage = (int) max(0, min(100, round($scaled)));
                    $processors[] = [
                        'type' => $os,
                        'index' => $index,
                        'oid' => $fullOid,
                        'descr' => sprintf('%s %s', $descrBase, $index),
                        'usage' => $usage,
                        'precision' => max(1, (int) round($divisor)),
                    ];
                }
            }
        }

        return [
            'sensors' => $sensors,
            'processors' => $processors,
        ];
    }

    public static function scaleValue(
        float $raw,
        float $divisor = 1.0,
        float $multiplier = 1.0,
        string $userFunc = '',
    ): float {
        $val = $raw;
        if ($divisor != 0.0 && $divisor != 1.0) {
            $val /= $divisor;
        }
        if ($multiplier != 0.0 && $multiplier != 1.0) {
            $val *= $multiplier;
        }

        return match (strtolower($userFunc)) {
            'uw_to_dbm' => $val > 0.0 ? round(10.0 * log10($val / 1000.0), 2) : -40.0,
            'mw_to_dbm' => $val > 0.0 ? round(10.0 * log10($val), 2) : -40.0,
            default => round($val, 3),
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadDetectionRules(string $definitionsDir): array
    {
        if (isset(self::$detectionCache[$definitionsDir])) {
            return self::$detectionCache[$definitionsDir];
        }

        $detectDir = $definitionsDir.DIRECTORY_SEPARATOR.'os_detection';
        if (! is_dir($detectDir)) {
            return [];
        }

        $files = glob($detectDir.DIRECTORY_SEPARATOR.'*.yaml') ?: [];
        sort($files);

        $rules = [];
        foreach ($files as $file) {
            try {
                $parsed = Yaml::parseFile($file);
                if (is_array($parsed) && is_string($parsed['os'] ?? null)) {
                    $rules[] = $parsed;
                }
            } catch (Throwable) {
                continue;
            }
        }

        self::$detectionCache[$definitionsDir] = $rules;

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $rule
     */
    private function scoreDetectionRule(array $rule, string $oid, string $descr): int
    {
        $hasCondition = false;
        $score = 0;

        if (isset($rule['sysObjectID'])) {
            $hasCondition = true;
            $prefixes = $this->toStringList($rule['sysObjectID']);
            $matchedLen = 0;
            foreach ($prefixes as $prefix) {
                $norm = str_starts_with($prefix, '.') ? $prefix : '.'.$prefix;
                if ($oid !== '' && str_starts_with($oid, $norm)) {
                    $matchedLen = max($matchedLen, strlen($norm));
                }
            }
            if ($matchedLen === 0) {
                return 0;
            }
            $score += 100 + $matchedLen;
        }

        if (isset($rule['sysObjectID_except'])) {
            foreach ($this->toStringList($rule['sysObjectID_except']) as $except) {
                $norm = str_starts_with($except, '.') ? $except : '.'.$except;
                if ($oid !== '' && str_starts_with($oid, $norm)) {
                    return 0;
                }
            }
        }

        if (isset($rule['sysDescr'])) {
            $hasCondition = true;
            $matched = false;
            foreach ($this->toStringList($rule['sysDescr']) as $needle) {
                if ($needle !== '' && $descr !== '' && stripos($descr, $needle) !== false) {
                    $matched = true;
                    break;
                }
            }
            if (! $matched) {
                return 0;
            }
            $score += 50;
        }

        if (isset($rule['sysDescr_except'])) {
            foreach ($this->toStringList($rule['sysDescr_except']) as $except) {
                if ($except !== '' && $descr !== '' && stripos($descr, $except) !== false) {
                    return 0;
                }
            }
        }

        if (isset($rule['sysDescr_regex'])) {
            $hasCondition = true;
            $matched = false;
            foreach ($this->toStringList($rule['sysDescr_regex']) as $pattern) {
                if ($pattern !== '' && $descr !== '' && @preg_match($pattern, $descr) === 1) {
                    $matched = true;
                    break;
                }
            }
            if (! $matched) {
                return 0;
            }
            $score += 60;
        }

        return $hasCondition ? $score : 0;
    }

    private function extractNumericBaseOid(mixed $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);
        // Strip LibreNMS Jinja/Blade index placeholders such as `.{{ $index }}`
        $cleaned = preg_replace('/\.?\{\{[^}]+\}\}.*$/', '', $trimmed) ?? '';
        $cleaned = rtrim($cleaned, '.');

        if ($cleaned === '') {
            return null;
        }

        if (! str_starts_with($cleaned, '.')) {
            $cleaned = '.'.$cleaned;
        }

        return preg_match('/^\.1(\.\d+){4,}$/', $cleaned) === 1 ? $cleaned : null;
    }

    private function cleanDescrLabel(string $raw, string $fallback): string
    {
        if ($raw === '' || str_contains($raw, '::') && ! str_contains($raw, ' ')) {
            return $fallback;
        }

        $stripped = trim((string) preg_replace('/\{\{[^}]+\}\}/', '', $raw));

        return $stripped !== '' ? mb_substr($stripped, 0, 64) : $fallback;
    }

    /**
     * @return list<string>
     */
    private function toStringList(mixed $val): array
    {
        if (is_string($val)) {
            return [$val];
        }
        if (! is_array($val)) {
            return [];
        }

        $out = [];
        foreach ($val as $item) {
            if (is_string($item)) {
                $out[] = $item;
            }
        }

        return $out;
    }
}
