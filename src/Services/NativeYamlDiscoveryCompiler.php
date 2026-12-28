<?php

declare(strict_types=1);

namespace BadRush\Proxy\Services;

use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Read-only compiler that adopts LibreNMS Master's 800+ native `os_detection/*.yaml`
 * and 700+ `os_discovery/*.yaml` vendor definitions without modifying any LibreNMS
 * core files (100% `daily.sh`-safe).
 *
 * Central compiles bounded numeric OID walk plans (including auxiliary label and
 * `skip_values` discriminator columns) for the generic Go Edge Agent and evaluates
 * returned raw walk rows into native LibreNMS sensors (including Optical SFP/DOM
 * `dbm`), processors, and mempools.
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
     * Fast built-in catalog for high-frequency multi-class vendor tables and label OIDs
     * so unit tests and minimal containers resolve them without shelling out to `snmptranslate`.
     *
     * @var array<string, array{oid: string, enums?: array<string, int>}>
     */
    private const WELL_KNOWN_SYMBOLS = [
        // MIKROTIK-MIB::mtxrGaugeTable (RouterOS v7 / SwOS unified health table)
        'mtxrGaugeTable' => ['oid' => '.1.3.6.1.4.1.14988.1.1.3.100'],
        'mtxrGaugeIndex' => ['oid' => '.1.3.6.1.4.1.14988.1.1.3.100.1.1'],
        'mtxrGaugeName' => ['oid' => '.1.3.6.1.4.1.14988.1.1.3.100.1.2'],
        'mtxrGaugeValue' => ['oid' => '.1.3.6.1.4.1.14988.1.1.3.100.1.3'],
        'mtxrGaugeUnit' => [
            'oid' => '.1.3.6.1.4.1.14988.1.1.3.100.1.4',
            'enums' => [
                'celsius' => 1,
                'rpm' => 2,
                'dv' => 3,
                'da' => 4,
                'dw' => 5,
                'status' => 6,
            ],
        ],
        // MIKROTIK-MIB::mtxrOpticalTable & mtxrPOETable
        'mtxrOpticalName' => ['oid' => '.1.3.6.1.4.1.14988.1.1.19.1.1.2'],
        'mtxrOpticalRxLoss' => ['oid' => '.1.3.6.1.4.1.14988.1.1.19.1.1.3'],
        'mtxrOpticalTxFault' => ['oid' => '.1.3.6.1.4.1.14988.1.1.19.1.1.4'],
        'mtxrOpticalTemperature' => ['oid' => '.1.3.6.1.4.1.14988.1.1.19.1.1.6'],
        'mtxrOpticalSupplyVoltage' => ['oid' => '.1.3.6.1.4.1.14988.1.1.19.1.1.7'],
        'mtxrOpticalTxBiasCurrent' => ['oid' => '.1.3.6.1.4.1.14988.1.1.19.1.1.8'],
        'mtxrOpticalTxPower' => ['oid' => '.1.3.6.1.4.1.14988.1.1.19.1.1.9'],
        'mtxrOpticalRxPower' => ['oid' => '.1.3.6.1.4.1.14988.1.1.19.1.1.10'],
        'mtxrOpticalVendorSerial' => ['oid' => '.1.3.6.1.4.1.14988.1.1.19.1.1.12'],
        'mtxrPOEName' => ['oid' => '.1.3.6.1.4.1.14988.1.1.15.1.1.2'],
        'mtxrPOEVoltage' => ['oid' => '.1.3.6.1.4.1.14988.1.1.15.1.1.4'],
        'mtxrPOECurrent' => ['oid' => '.1.3.6.1.4.1.14988.1.1.15.1.1.5'],
        'mtxrPOEPower' => ['oid' => '.1.3.6.1.4.1.14988.1.1.15.1.1.6'],
        // IF-MIB
        'ifDescr' => ['oid' => '.1.3.6.1.2.1.2.2.1.2'],
        'ifName' => ['oid' => '.1.3.6.1.2.1.31.1.1.1.1'],
        'ifAlias' => ['oid' => '.1.3.6.1.2.1.31.1.1.1.18'],
        // ENTITY-MIB / ENTITY-SENSOR-MIB / CISCO-ENTITY-SENSOR-MIB
        'entPhysicalDescr' => ['oid' => '.1.3.6.1.2.1.47.1.1.1.1.2'],
        'entPhysicalName' => ['oid' => '.1.3.6.1.2.1.47.1.1.1.1.7'],
        'entPhySensorType' => [
            'oid' => '.1.3.6.1.2.1.99.1.1.1.1',
            'enums' => [
                'other' => 1,
                'unknown' => 2,
                'voltsac' => 3,
                'voltsdc' => 4,
                'amperes' => 5,
                'watts' => 6,
                'hertz' => 7,
                'celsius' => 8,
                'percentrh' => 9,
                'rpm' => 10,
                'cmm' => 11,
                'truthvalue' => 12,
            ],
        ],
        'entPhySensorOperStatus' => [
            'oid' => '.1.3.6.1.2.1.99.1.1.1.5',
            'enums' => ['ok' => 1, 'unavailable' => 2, 'nonoperational' => 3],
        ],
        'entSensorType' => [
            'oid' => '.1.3.6.1.4.1.9.9.91.1.1.1.1.1',
            'enums' => [
                'other' => 1,
                'unknown' => 2,
                'voltsac' => 3,
                'voltsdc' => 4,
                'amperes' => 5,
                'watts' => 6,
                'hertz' => 7,
                'celsius' => 8,
                'percentrh' => 9,
                'rpm' => 10,
                'cmm' => 11,
                'truthvalue' => 12,
                'specialenum' => 13,
                'dbm' => 14,
            ],
        ],
        'entSensorStatus' => [
            'oid' => '.1.3.6.1.4.1.9.9.91.1.1.1.1.5',
            'enums' => ['ok' => 1, 'unavailable' => 2, 'nonoperational' => 3],
        ],
        // LM-SENSORS-MIB
        'lmTempSensorsDevice' => ['oid' => '.1.3.6.1.4.1.2021.13.16.2.1.2'],
        'lmFanSensorsDevice' => ['oid' => '.1.3.6.1.4.1.2021.13.16.3.1.2'],
        'lmVoltSensorsDevice' => ['oid' => '.1.3.6.1.4.1.2021.13.16.4.1.2'],
    ];

    /**
     * In-memory cache of parsed `os_detection` rules keyed by definitions dir path.
     *
     * @var array<string, list<array<string, mixed>>>
     */
    private static array $detectionCache = [];

    /**
     * In-memory cache of `snmptranslate` lookups keyed by mibDirs + symbol.
     *
     * @var array<string, array{oid: string, enums: array<string, int>}|null>
     */
    private static array $symbolCache = [];

    /**
     * Clear static caches (useful in tests switching temporary YAML dirs).
     */
    public static function clearCache(): void
    {
        self::$detectionCache = [];
        self::$symbolCache = [];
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
     * Includes resolved `skip_values` rules, dynamic `descr` label OIDs, `group`, and
     * LibreNMS-compatible `index_template`. Rules that declare `oid`-based `skip_values`
     * whose discriminator OID cannot be resolved are safely skipped (fail-closed) so
     * multi-class SNMP tables (e.g. MikroTik `mtxrGaugeTable`) never pollute other classes.
     *
     * @return list<array<string, mixed>>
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

        $defaultMib = is_string($parsed['mib'] ?? null) ? trim($parsed['mib']) : '';
        $mibDirs = $this->resolveMibSearchDirs($dir, $safeOs);

        $modules = $parsed['modules'];
        $plan = [];
        $seenRuleKeys = [];

        // 1. Sensors (dbm optical prioritized first, then temperature/voltage/current/power/fanspeed/state)
        if (is_array($modules['sensors'] ?? null)) {
            foreach (self::SUPPORTED_SENSOR_CLASSES as $sensorClass) {
                $classBlock = $modules['sensors'][$sensorClass] ?? null;
                if (! is_array($classBlock) || ! is_array($classBlock['data'] ?? null)) {
                    continue;
                }

                $groupOptions = is_array($classBlock['options'] ?? null) ? $classBlock['options'] : [];

                foreach ($classBlock['data'] as $idx => $item) {
                    if (count($plan) >= $maxOids) {
                        break 2;
                    }
                    if (! is_array($item)) {
                        continue;
                    }

                    $baseOid = $this->extractNumericBaseOid($item['num_oid'] ?? null);
                    if ($baseOid === null) {
                        continue;
                    }

                    $itemMib = $this->extractMibPrefix($item['oid'] ?? null)
                        ?? $this->extractMibPrefix($item['value'] ?? null)
                        ?? $defaultMib;

                    $auxOids = [];

                    // Compile skip_values (both class-level options and item-level)
                    $rawSkipValues = $this->mergeListOption($groupOptions['skip_values'] ?? null, $item['skip_values'] ?? null);
                    $compiledSkips = $this->compileSkipValues($rawSkipValues, $itemMib, $mibDirs, $auxOids);
                    if ($compiledSkips === null) {
                        // Fail-closed: an oid-based skip_values discriminator could not be resolved.
                        // Never emit an unfiltered rule for a multi-class SNMP table.
                        continue;
                    }

                    // If YAML `oid` targets a specific instance leaf under `num_oid` (e.g. MikroTik SwOS
                    // `oid: MIKROTIK-MIB::mtxrGaugeTable.1.3.52` with `num_oid: .1.3...100.1.3.{{ $index }}`),
                    // restrict this rule strictly to that exact index (`52`) so rows never bleed across classes.
                    $exactInstanceIndex = $this->extractExactInstanceIndex($item['oid'] ?? null, $baseOid, $itemMib, $mibDirs);
                    if ($exactInstanceIndex !== null) {
                        $compiledSkips[] = [
                            'mode' => 'index',
                            'op' => '!=',
                            'value' => $exactInstanceIndex,
                        ];
                    }

                    $ruleKey = 'sensor:'.$sensorClass.':'.$baseOid.':'.md5((string) json_encode($compiledSkips));
                    if (isset($seenRuleKeys[$ruleKey])) {
                        continue;
                    }
                    $seenRuleKeys[$ruleKey] = true;

                    $divisor = is_numeric($item['divisor'] ?? null) && (float) $item['divisor'] != 0.0
                        ? (float) $item['divisor']
                        : 1.0;
                    $multiplier = is_numeric($item['multiplier'] ?? null) && (float) $item['multiplier'] != 0.0
                        ? (float) $item['multiplier']
                        : 1.0;
                    $userFunc = is_string($item['user_func'] ?? null) ? trim($item['user_func']) : '';
                    $rawDescr = is_string($item['descr'] ?? null) ? trim($item['descr']) : '';
                    $descrSpec = $this->compileDescrSpec($rawDescr, ucfirst($sensorClass), $itemMib, $mibDirs, $auxOids);
                    $group = is_string($item['group'] ?? null) && trim($item['group']) !== ''
                        ? trim($item['group'])
                        : null;
                    $indexTemplate = is_string($item['index'] ?? null) && trim($item['index']) !== ''
                        ? trim($item['index'])
                        : null;
                    $sensorType = is_string($item['sensor_type'] ?? null) && trim($item['sensor_type']) !== ''
                        ? trim($item['sensor_type'])
                        : $safeOs;

                    $plan[] = [
                        'id' => sprintf('sensor:%s:%d', $sensorClass, (int) $idx),
                        'kind' => 'sensor',
                        'class' => $sensorClass,
                        'type' => $sensorType,
                        'oid' => $baseOid,
                        'descr' => $descrSpec['fallback'],
                        'descr_mode' => $descrSpec['mode'],
                        'descr_template' => $descrSpec['template'],
                        'descr_oid' => $descrSpec['oid'],
                        'descr_symbols' => $descrSpec['symbols'],
                        'group' => $group,
                        'index_template' => $indexTemplate,
                        'divisor' => $divisor,
                        'multiplier' => $multiplier,
                        'user_func' => $userFunc,
                        'skip_values' => $compiledSkips,
                        'skip_value_lt' => $this->mergeNumericListOption($groupOptions['skip_value_lt'] ?? null, $item['skip_value_lt'] ?? null),
                        'skip_value_gt' => $this->mergeNumericListOption($groupOptions['skip_value_gt'] ?? null, $item['skip_value_gt'] ?? null),
                        'skip_value_lte' => $this->mergeNumericListOption($groupOptions['skip_value_lte'] ?? null, $item['skip_value_lte'] ?? null),
                        'skip_value_gte' => $this->mergeNumericListOption($groupOptions['skip_value_gte'] ?? null, $item['skip_value_gte'] ?? null),
                        'aux_oids' => $auxOids,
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
                if ($baseOid === null || isset($seenRuleKeys['processor:'.$baseOid])) {
                    continue;
                }

                $seenRuleKeys['processor:'.$baseOid] = true;
                $precision = is_numeric($item['precision'] ?? null) && (float) $item['precision'] > 0
                    ? (float) $item['precision']
                    : 1.0;
                $rawDescr = is_string($item['descr'] ?? null) ? trim($item['descr']) : '';
                $itemMib = $this->extractMibPrefix($item['oid'] ?? null) ?? $defaultMib;
                $auxOids = [];
                $descrSpec = $this->compileDescrSpec($rawDescr, 'Processor', $itemMib, $mibDirs, $auxOids);

                $plan[] = [
                    'id' => sprintf('processor:%d', (int) $idx),
                    'kind' => 'processor',
                    'class' => 'processor',
                    'type' => $safeOs,
                    'oid' => $baseOid,
                    'descr' => $descrSpec['fallback'],
                    'descr_mode' => $descrSpec['mode'],
                    'descr_template' => $descrSpec['template'],
                    'descr_oid' => $descrSpec['oid'],
                    'descr_symbols' => $descrSpec['symbols'],
                    'divisor' => $precision,
                    'multiplier' => 1.0,
                    'user_func' => '',
                    'aux_oids' => $auxOids,
                    'max_rows' => 64,
                ];
            }
        }

        return $plan;
    }

    /**
     * Compile a deduplicated walk-item list for the Go Edge Agent containing both primary
     * value OIDs and required auxiliary OIDs (`descr` label columns + `skip_values` filter
     * columns), bounded to `$maxOids` unique OIDs.
     *
     * @return list<array{id: string, kind: string, class: string, oid: string, max_rows: int}>
     */
    public function compileAgentWalkPlan(string $os, ?string $definitionsDir = null, int $maxOids = self::MAX_WALK_OIDS): array
    {
        $plan = $this->compileWalkPlan($os, $definitionsDir, $maxOids);

        return $this->extractAgentWalkItems($plan, $maxOids);
    }

    /**
     * Extract deduplicated Go Agent walk items (primary + auxiliary OIDs) from a compiled plan.
     *
     * @param  list<array<string, mixed>>  $plan
     * @return list<array{id: string, kind: string, class: string, oid: string, max_rows: int}>
     */
    public function extractAgentWalkItems(array $plan, int $maxOids = self::MAX_WALK_OIDS): array
    {
        $items = [];
        $seen = [];

        foreach ($plan as $rule) {
            $primaryOid = is_string($rule['oid'] ?? null) ? $this->normalizeNumericOid($rule['oid']) : '';
            $maxRows = is_numeric($rule['max_rows'] ?? null) ? (int) $rule['max_rows'] : self::DEFAULT_MAX_ROWS_PER_OID;

            // Emit required auxiliary OIDs alongside the primary OID so a rule never gets
            // walked without its discriminator / label columns.
            $auxOids = is_array($rule['aux_oids'] ?? null) ? $rule['aux_oids'] : [];
            $batch = [];
            if ($primaryOid !== '' && ! isset($seen[$primaryOid])) {
                $batch[] = [
                    'id' => (string) ($rule['id'] ?? 'rule'),
                    'kind' => (string) ($rule['kind'] ?? 'sensor'),
                    'class' => (string) ($rule['class'] ?? 'sensor'),
                    'oid' => $primaryOid,
                    'max_rows' => $maxRows,
                ];
            }
            foreach ($auxOids as $sym => $auxOidRaw) {
                if (! is_string($auxOidRaw)) {
                    continue;
                }
                $auxOid = $this->normalizeNumericOid($auxOidRaw);
                if ($auxOid === '' || isset($seen[$auxOid]) || $auxOid === $primaryOid) {
                    continue;
                }
                $batch[] = [
                    'id' => 'aux:'.preg_replace('/[^A-Za-z0-9._:-]/', '_', (string) $sym),
                    'kind' => 'aux',
                    'class' => 'aux',
                    'oid' => $auxOid,
                    'max_rows' => $maxRows,
                ];
            }

            if ($batch === []) {
                continue;
            }
            if (count($items) + count($batch) > $maxOids) {
                continue;
            }

            foreach ($batch as $entry) {
                if (! isset($seen[$entry['oid']])) {
                    $seen[$entry['oid']] = true;
                    $items[] = $entry;
                }
            }
        }

        return $items;
    }

    /**
     * Evaluate generic OID walk results returned by the Go Agent against the compiled
     * YAML plan to produce native LibreNMS sensor and processor definitions.
     *
     * @param  list<array<string, mixed>>  $plan
     * @param  array<string, mixed>  $walkResults  Map of base OID -> list of {oid, index, value}
     * @return array{
     *     sensors: list<array<string, mixed>>,
     *     processors: list<array<string, mixed>>,
     *     evaluated_sensor_scopes: array<string, list<string>>
     * }
     */
    public function evaluateGenericWalks(string $os, array $plan, array $walkResults): array
    {
        $sensors = [];
        $processors = [];
        $evaluatedScopes = [];

        // Normalize walkResults into [baseOid => [index => value]] for O(1) auxiliary lookups
        $walkIndexMap = [];
        $normalizedWalkRows = [];
        foreach ($walkResults as $rawBase => $rows) {
            if (! is_string($rawBase) || ! is_array($rows)) {
                continue;
            }
            $normBase = $this->normalizeNumericOid($rawBase);
            if ($normBase === '') {
                continue;
            }
            $normalizedWalkRows[$normBase] = $rows;
            $byIndex = [];
            foreach ($rows as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $idx = is_string($row['index'] ?? null) && trim($row['index']) !== ''
                    ? trim($row['index'])
                    : (is_numeric($row['index'] ?? null) ? (string) $row['index'] : '0');
                $byIndex[$idx] = $row['value'] ?? null;
            }
            $walkIndexMap[$normBase] = $byIndex;
        }

        foreach ($plan as $item) {
            $baseOid = is_string($item['oid'] ?? null) ? $this->normalizeNumericOid($item['oid']) : '';
            $kind = is_string($item['kind'] ?? null) ? $item['kind'] : '';
            if ($baseOid === '' || ! isset($normalizedWalkRows[$baseOid])) {
                continue;
            }

            $rows = $normalizedWalkRows[$baseOid];
            $divisor = is_numeric($item['divisor'] ?? null) && (float) $item['divisor'] != 0.0
                ? (float) $item['divisor']
                : 1.0;
            $multiplier = is_numeric($item['multiplier'] ?? null) && (float) $item['multiplier'] != 0.0
                ? (float) $item['multiplier']
                : 1.0;
            $userFunc = is_string($item['user_func'] ?? null) ? trim($item['user_func']) : '';
            $sensorClass = is_string($item['class'] ?? null) ? $item['class'] : 'temperature';
            $sensorType = is_string($item['type'] ?? null) && trim($item['type']) !== '' ? trim($item['type']) : $os;

            if ($kind === 'sensor' && $this->hasAllRequiredFilterWalks($item, $walkIndexMap)) {
                $evaluatedScopes[$baseOid] ??= [];
                if (! in_array($sensorClass, $evaluatedScopes[$baseOid], true)) {
                    $evaluatedScopes[$baseOid][] = $sensorClass;
                }
            }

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
                    ? $this->normalizeNumericOid(trim($row['oid']))
                    : rtrim($baseOid, '.').'.'.$index;

                $rawFloat = (float) $rawVal;

                if ($kind === 'sensor' && $this->shouldSkipSensorRow($rawFloat, $index, $item, $walkIndexMap)) {
                    continue;
                }

                $scaled = self::scaleValue($rawFloat, $divisor, $multiplier, $userFunc);
                $renderedDescr = $this->renderDescr($item, $index, $walkIndexMap);

                if ($kind === 'sensor') {
                    $renderedIndex = $this->renderIndexTemplate($item['index_template'] ?? null, $index);
                    $group = is_string($item['group'] ?? null) && trim($item['group']) !== ''
                        ? trim($item['group'])
                        : null;

                    $sensors[] = [
                        'class' => $sensorClass,
                        'type' => $sensorType,
                        'index' => $renderedIndex,
                        'oid' => $fullOid,
                        'descr' => $renderedDescr['text'],
                        'descr_resolved' => $renderedDescr['resolved'],
                        'group' => $group,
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
                        'descr' => $renderedDescr['text'],
                        'usage' => $usage,
                        'precision' => max(1, (int) round($divisor)),
                    ];
                }
            }
        }

        return [
            'sensors' => $sensors,
            'processors' => $processors,
            'evaluated_sensor_scopes' => $evaluatedScopes,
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
     * Compile LibreNMS `skip_values` definitions into evaluable rules and collect required
     * auxiliary OIDs. Returns `null` (fail-closed) if any `oid`-based filter cannot be resolved.
     *
     * @param  list<mixed>  $rawSkipValues
     * @param  list<string>  $mibDirs
     * @param  array<string, string>  $auxOids
     * @return list<array<string, mixed>>|null
     */
    private function compileSkipValues(array $rawSkipValues, string $defaultMib, array $mibDirs, array &$auxOids): ?array
    {
        $compiled = [];

        foreach ($rawSkipValues as $entry) {
            if (! is_array($entry)) {
                if (is_scalar($entry)) {
                    $compiled[] = [
                        'mode' => 'scalar',
                        'value' => $entry,
                    ];
                }

                continue;
            }

            // Skip device-property rules gracefully (e.g. device: hardware) — cannot split SNMP table classes
            if (isset($entry['device'])) {
                continue;
            }

            $op = is_string($entry['op'] ?? null) && trim($entry['op']) !== ''
                ? strtolower(trim($entry['op']))
                : '!=';
            $expected = $entry['value'] ?? null;
            $rawOid = is_string($entry['oid'] ?? null) ? trim($entry['oid']) : '';

            if ($rawOid === '') {
                $compiled[] = [
                    'mode' => 'self',
                    'op' => $op,
                    'value' => $expected,
                ];

                continue;
            }

            if ($rawOid === 'index') {
                $compiled[] = [
                    'mode' => 'index',
                    'op' => $op,
                    'value' => $expected,
                ];

                continue;
            }

            $subIndexSlice = null;
            $rawOidBase = $rawOid;
            if (preg_match('/^(.+):(\d+)(?:-(\d+))?$/', $rawOidBase, $sm) === 1) {
                $rawOidBase = trim($sm[1]);
                $subIndexSlice = [
                    'start' => (int) $sm[2],
                    'end' => isset($sm[3]) ? (int) $sm[3] : (int) $sm[2],
                ];
            }

            $targetIndex = null;
            $symbolRef = $rawOidBase;
            if (! str_starts_with($rawOidBase, '.') && str_contains($rawOidBase, '.')) {
                [$symbolRef, $targetIndex] = explode('.', $rawOidBase, 2);
            }

            $resolved = $this->resolveSymbolOid($symbolRef, $defaultMib, $mibDirs);
            if ($resolved === null) {
                return null;
            }

            $auxOids[$symbolRef] = $resolved['oid'];
            $compiled[] = [
                'mode' => 'oid',
                'oid' => $resolved['oid'],
                'target_index' => $targetIndex,
                'subindex_slice' => $subIndexSlice,
                'op' => $op,
                'value' => $expected,
                'enums' => $resolved['enums'],
            ];
        }

        return $compiled;
    }

    /**
     * Compile `descr` specification (bare MIB symbol, `{{ ... }}` template, or static string).
     *
     * @param  list<string>  $mibDirs
     * @param  array<string, string>  $auxOids
     * @return array{mode: 'oid'|'template'|'static', fallback: string, template: string, oid: ?string, symbols: array<string, array{oid: string, subindex_slice: array{start: int, end: int}|null}>}
     */
    private function compileDescrSpec(
        string $rawDescr,
        string $fallback,
        string $defaultMib,
        array $mibDirs,
        array &$auxOids,
    ): array {
        if ($rawDescr === '') {
            return [
                'mode' => 'static',
                'fallback' => $fallback,
                'template' => '',
                'oid' => null,
                'symbols' => [],
            ];
        }

        // Case 1: Template containing `{{ ... }}` placeholders
        if (str_contains($rawDescr, '{{')) {
            $symbols = [];
            if (preg_match_all('/\{\{\s*([^}]+?)\s*\}\}/', $rawDescr, $matches)) {
                foreach ($matches[1] as $token) {
                    $token = trim($token);
                    $cleanToken = ltrim($token, '$');
                    if (
                        $cleanToken === ''
                        || $cleanToken === 'index'
                        || $cleanToken === 'count'
                        || preg_match('/^subindex\d+$/', $cleanToken) === 1
                    ) {
                        continue;
                    }
                    $subIndexSlice = null;
                    $symbolName = $cleanToken;
                    if (preg_match('/^(.+):(\d+)(?:-(\d+))?$/', $cleanToken, $sm) === 1) {
                        $symbolName = trim($sm[1]);
                        $subIndexSlice = [
                            'start' => (int) $sm[2],
                            'end' => isset($sm[3]) ? (int) $sm[3] : (int) $sm[2],
                        ];
                    }
                    $resolved = $this->resolveSymbolOid($symbolName, $defaultMib, $mibDirs);
                    if ($resolved !== null) {
                        $symbols[$token] = [
                            'oid' => $resolved['oid'],
                            'subindex_slice' => $subIndexSlice,
                        ];
                        $auxOids[$symbolName] = $resolved['oid'];
                    }
                }
            }

            return [
                'mode' => 'template',
                'fallback' => $this->cleanDescrLabel($rawDescr, $fallback),
                'template' => $rawDescr,
                'oid' => null,
                'symbols' => $symbols,
            ];
        }

        // Case 2: Bare MIB::symbol reference (e.g. `MIKROTIK-MIB::mtxrGaugeName` or `IF-MIB::ifDescr:0`)
        if (str_contains($rawDescr, '::') && ! str_contains($rawDescr, ' ')) {
            $subIndexSlice = null;
            $symbolName = $rawDescr;
            if (preg_match('/^(.+):(\d+)(?:-(\d+))?$/', $rawDescr, $sm) === 1) {
                $symbolName = trim($sm[1]);
                $subIndexSlice = [
                    'start' => (int) $sm[2],
                    'end' => isset($sm[3]) ? (int) $sm[3] : (int) $sm[2],
                ];
            }
            $resolved = $this->resolveSymbolOid($symbolName, $defaultMib, $mibDirs);
            if ($resolved !== null) {
                $auxOids[$symbolName] = $resolved['oid'];

                return [
                    'mode' => 'oid',
                    'fallback' => $fallback,
                    'template' => '',
                    'oid' => $resolved['oid'],
                    'symbols' => $subIndexSlice !== null ? ['__bare__' => ['oid' => $resolved['oid'], 'subindex_slice' => $subIndexSlice]] : [],
                ];
            }

            return [
                'mode' => 'static',
                'fallback' => $fallback,
                'template' => '',
                'oid' => null,
                'symbols' => [],
            ];
        }

        // Case 3: Plain static label
        return [
            'mode' => 'static',
            'fallback' => $this->cleanDescrLabel($rawDescr, $fallback),
            'template' => $rawDescr,
            'oid' => null,
            'symbols' => [],
        ];
    }

    /**
     * Check whether every allow-list `oid` discriminator required by `$item` was returned in `$walkIndexMap`.
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, array<string, mixed>>  $walkIndexMap
     */
    private function hasAllRequiredFilterWalks(array $item, array $walkIndexMap): bool
    {
        $skips = is_array($item['skip_values'] ?? null) ? $item['skip_values'] : [];
        foreach ($skips as $rule) {
            if (! is_array($rule) || ($rule['mode'] ?? '') !== 'oid') {
                continue;
            }
            $op = strtolower((string) ($rule['op'] ?? '!='));
            if (! in_array($op, ['!=', 'not_in'], true)) {
                continue;
            }
            $filterOid = is_string($rule['oid'] ?? null) ? $this->normalizeNumericOid($rule['oid']) : '';
            if ($filterOid === '' || ! array_key_exists($filterOid, $walkIndexMap)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Evaluate all `skip_values` and range skip rules for a single sensor row.
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, array<string, mixed>>  $walkIndexMap
     */
    private function shouldSkipSensorRow(float $rawVal, string $index, array $item, array $walkIndexMap): bool
    {
        $skips = is_array($item['skip_values'] ?? null) ? $item['skip_values'] : [];

        foreach ($skips as $rule) {
            if (! is_array($rule)) {
                continue;
            }
            $mode = (string) ($rule['mode'] ?? '');

            if ($mode === 'scalar') {
                if ($this->compareValues($rawVal, $rule['value'] ?? null, '==')) {
                    return true;
                }

                continue;
            }

            if ($mode === 'self') {
                if ($this->compareValues($rawVal, $rule['value'] ?? null, (string) ($rule['op'] ?? '!='))) {
                    return true;
                }

                continue;
            }

            if ($mode === 'index') {
                if ($this->compareValues($index, $rule['value'] ?? null, (string) ($rule['op'] ?? '!='))) {
                    return true;
                }

                continue;
            }

            if ($mode === 'oid') {
                $filterOid = is_string($rule['oid'] ?? null) ? $this->normalizeNumericOid($rule['oid']) : '';
                $op = strtolower((string) ($rule['op'] ?? '!='));
                $expected = $rule['value'] ?? null;
                $enums = is_array($rule['enums'] ?? null) ? $rule['enums'] : [];
                $lookupIdx = is_string($rule['target_index'] ?? null) && $rule['target_index'] !== ''
                    ? $rule['target_index']
                    : $this->sliceIndex($index, is_array($rule['subindex_slice'] ?? null) ? $rule['subindex_slice'] : null);

                $oidWalked = $filterOid !== '' && array_key_exists($filterOid, $walkIndexMap);
                if (! $oidWalked) {
                    // Fail-closed for allow-list discriminators (`!=`, e.g. mtxrGaugeUnit != 1):
                    // if the discriminator column wasn't walked at all, never admit unfiltered rows.
                    // For optional deny-list empty checks (`== ''` on RouterOS < 7.24 missing
                    // mtxrOpticalVendorSerial), allow the row when the column doesn't exist on device.
                    if (in_array($op, ['!=', 'not_in'], true)) {
                        return true;
                    }

                    continue;
                }

                $actual = $walkIndexMap[$filterOid][$lookupIdx] ?? null;
                if ($actual === null && in_array($op, ['==', '='], true) && $expected === '') {
                    return true;
                }

                if ($this->compareValues($actual, $expected, $op, $enums)) {
                    return true;
                }
            }
        }

        foreach (is_array($item['skip_value_lt'] ?? null) ? $item['skip_value_lt'] : [] as $bound) {
            if (is_numeric($bound) && $rawVal < (float) $bound) {
                return true;
            }
        }
        foreach (is_array($item['skip_value_gt'] ?? null) ? $item['skip_value_gt'] : [] as $bound) {
            if (is_numeric($bound) && $rawVal > (float) $bound) {
                return true;
            }
        }
        foreach (is_array($item['skip_value_lte'] ?? null) ? $item['skip_value_lte'] : [] as $bound) {
            if (is_numeric($bound) && $rawVal <= (float) $bound) {
                return true;
            }
        }
        foreach (is_array($item['skip_value_gte'] ?? null) ? $item['skip_value_gte'] : [] as $bound) {
            if (is_numeric($bound) && $rawVal >= (float) $bound) {
                return true;
            }
        }

        return false;
    }

    /**
     * Render sensor/processor description from walked auxiliary OIDs or template.
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, array<string, mixed>>  $walkIndexMap
     * @return array{text: string, resolved: bool}
     */
    private function renderDescr(array $item, string $index, array $walkIndexMap): array
    {
        $fallback = is_string($item['descr'] ?? null) && trim($item['descr']) !== ''
            ? trim($item['descr'])
            : ucfirst((string) ($item['class'] ?? 'sensor'));
        $mode = (string) ($item['descr_mode'] ?? 'static');

        if ($mode === 'oid') {
            $descrOid = is_string($item['descr_oid'] ?? null) ? $this->normalizeNumericOid($item['descr_oid']) : '';
            $bareMeta = is_array($item['descr_symbols']['__bare__'] ?? null) ? $item['descr_symbols']['__bare__'] : null;
            $lookupIdx = $this->sliceIndex(
                $index,
                is_array($bareMeta['subindex_slice'] ?? null) ? $bareMeta['subindex_slice'] : null,
            );
            $val = $descrOid !== '' ? ($walkIndexMap[$descrOid][$lookupIdx] ?? null) : null;
            if (is_scalar($val) && trim((string) $val) !== '') {
                return [
                    'text' => mb_substr(trim((string) $val), 0, 128),
                    'resolved' => true,
                ];
            }

            return [
                'text' => sprintf('%s %s', $fallback, $index),
                'resolved' => false,
            ];
        }

        if ($mode === 'template') {
            $template = is_string($item['descr_template'] ?? null) ? $item['descr_template'] : '';
            $symbols = is_array($item['descr_symbols'] ?? null) ? $item['descr_symbols'] : [];
            $subindices = explode('.', $index);
            $allResolved = true;

            $rendered = preg_replace_callback('/\{\{\s*([^}]+?)\s*\}\}/', function (array $m) use ($index, $subindices, $symbols, $walkIndexMap, &$allResolved): string {
                $token = trim($m[1]);
                $clean = ltrim($token, '$');
                if ($clean === 'index') {
                    return $index;
                }
                if (preg_match('/^subindex(\d+)$/', $clean, $sm) === 1) {
                    return $subindices[(int) $sm[1]] ?? '';
                }
                if (isset($symbols[$token])) {
                    $symSpec = $symbols[$token];
                    $oid = is_array($symSpec) ? (string) ($symSpec['oid'] ?? '') : (string) $symSpec;
                    $slice = is_array($symSpec) && is_array($symSpec['subindex_slice'] ?? null) ? $symSpec['subindex_slice'] : null;
                    $lookupIdx = $this->sliceIndex($index, $slice);
                    $val = $oid !== '' ? ($walkIndexMap[$oid][$lookupIdx] ?? null) : null;
                    if (is_scalar($val) && trim((string) $val) !== '') {
                        return trim((string) $val);
                    }
                    $allResolved = false;

                    return '';
                }
                $allResolved = false;

                return '';
            }, $template);

            $rendered = trim((string) preg_replace('/\s+/', ' ', (string) $rendered));
            if ($rendered !== '' && $allResolved) {
                return [
                    'text' => mb_substr($rendered, 0, 128),
                    'resolved' => true,
                ];
            }
            if ($rendered !== '') {
                return [
                    'text' => mb_substr(sprintf('%s %s', $rendered, $index), 0, 128),
                    'resolved' => false,
                ];
            }

            return [
                'text' => sprintf('%s %s', $fallback, $index),
                'resolved' => false,
            ];
        }

        return [
            'text' => sprintf('%s %s', $fallback, $index),
            'resolved' => false,
        ];
    }

    private function renderIndexTemplate(mixed $template, string $index): string
    {
        if (! is_string($template) || trim($template) === '') {
            return $index;
        }

        $subindices = explode('.', $index);
        $rendered = preg_replace_callback('/\{\{\s*([^}]+?)\s*\}\}/', static function (array $m) use ($index, $subindices): string {
            $clean = ltrim(trim($m[1]), '$');
            if ($clean === 'index') {
                return $index;
            }
            if (preg_match('/^subindex(\d+)$/', $clean, $sm) === 1) {
                return $subindices[(int) $sm[1]] ?? '';
            }

            return $index;
        }, trim($template));

        $rendered = trim((string) $rendered);

        return $rendered !== '' ? mb_substr($rendered, 0, 64) : $index;
    }

    /**
     * Compare an actual SNMP value against an expected YAML value (with optional MIB enum map).
     *
     * @param  array<string, int>  $enums
     */
    private function compareValues(mixed $actual, mixed $expected, string $op, array $enums = []): bool
    {
        if (is_array($expected)) {
            $matchesAny = false;
            foreach ($expected as $candidate) {
                if ($this->valuesEqual($actual, $candidate, $enums)) {
                    $matchesAny = true;
                    break;
                }
            }

            return match ($op) {
                '!=', 'not_in' => ! $matchesAny,
                default => $matchesAny,
            };
        }

        $actualStr = is_scalar($actual) ? trim((string) $actual) : '';
        $expectedStr = is_scalar($expected) ? trim((string) $expected) : '';

        return match ($op) {
            '=', '==' => $this->valuesEqual($actual, $expected, $enums),
            '!=' => ! $this->valuesEqual($actual, $expected, $enums),
            '<' => is_numeric($actual) && is_numeric($expected) && (float) $actual < (float) $expected,
            '<=' => is_numeric($actual) && is_numeric($expected) && (float) $actual <= (float) $expected,
            '>' => is_numeric($actual) && is_numeric($expected) && (float) $actual > (float) $expected,
            '>=' => is_numeric($actual) && is_numeric($expected) && (float) $actual >= (float) $expected,
            'contains' => $expectedStr !== '' && str_contains($actualStr, $expectedStr),
            'not_contains' => $expectedStr !== '' && ! str_contains($actualStr, $expectedStr),
            'starts' => $expectedStr !== '' && str_starts_with($actualStr, $expectedStr),
            'not_starts' => $expectedStr !== '' && ! str_starts_with($actualStr, $expectedStr),
            'ends' => $expectedStr !== '' && str_ends_with($actualStr, $expectedStr),
            'not_ends' => $expectedStr !== '' && ! str_ends_with($actualStr, $expectedStr),
            'regex', '=~' => $expectedStr !== '' && @preg_match($expectedStr, $actualStr) === 1,
            'not_regex' => $expectedStr !== '' && @preg_match($expectedStr, $actualStr) !== 1,
            default => false,
        };
    }

    /**
     * @param  array<string, int>  $enums
     */
    private function valuesEqual(mixed $actual, mixed $expected, array $enums = []): bool
    {
        if ($actual === null) {
            return $expected === null;
        }

        $normActual = $this->normalizeComparableValue($actual, $enums);
        $normExpected = $this->normalizeComparableValue($expected, $enums);

        if (is_numeric($normActual) && is_numeric($normExpected)) {
            return abs((float) $normActual - (float) $normExpected) < 1e-9;
        }

        return (string) $normActual === (string) $normExpected;
    }

    /**
     * @param  array<string, int>  $enums
     */
    private function normalizeComparableValue(mixed $value, array $enums): string
    {
        if (! is_scalar($value)) {
            return '';
        }

        $str = trim((string) $value);
        $lower = strtolower($str);

        if ($enums !== [] && array_key_exists($lower, $enums)) {
            return (string) $enums[$lower];
        }

        return $str;
    }

    /**
     * Resolve a symbolic MIB OID (`MIKROTIK-MIB::mtxrGaugeUnit`, `MIKROTIK-MIB::mtxrGaugeTable.1.3.52`,
     * or `mtxrGaugeUnit`) or numeric OID to its numeric OID and optional MIB integer enum map.
     *
     * @param  list<string>  $mibDirs
     * @return array{oid: string, enums: array<string, int>}|null
     */
    private function resolveSymbolOid(string $rawSymbol, string $defaultMib, array $mibDirs): ?array
    {
        $symbol = trim($rawSymbol);
        if ($symbol === '') {
            return null;
        }

        // Already numeric OID
        $numeric = $this->extractNumericBaseOid($symbol);
        if ($numeric !== null) {
            return ['oid' => $numeric, 'enums' => []];
        }

        // Support optional trailing numeric suffix (e.g. `MIKROTIK-MIB::mtxrGaugeTable.1.3.52`)
        $numericSuffix = '';
        $baseSymbol = $symbol;
        if (preg_match('/^([A-Za-z0-9_:-]+)\.(\d+(?:\.\d+)*)$/', $symbol, $sm) === 1) {
            $baseSymbol = $sm[1];
            $numericSuffix = '.'.$sm[2];
        }

        $shortName = str_contains($baseSymbol, '::')
            ? substr($baseSymbol, strrpos($baseSymbol, '::') + 2)
            : $baseSymbol;

        // Tier 1: Built-in zero-exec catalog
        if (isset(self::WELL_KNOWN_SYMBOLS[$shortName])) {
            return [
                'oid' => self::WELL_KNOWN_SYMBOLS[$shortName]['oid'].$numericSuffix,
                'enums' => $numericSuffix === '' ? (self::WELL_KNOWN_SYMBOLS[$shortName]['enums'] ?? []) : [],
            ];
        }

        // Strict safety validation before invoking snmptranslate
        if (preg_match('/^[A-Za-z0-9._:-]+$/', $baseSymbol) !== 1) {
            return null;
        }

        $qualified = str_contains($baseSymbol, '::')
            ? $baseSymbol
            : ($defaultMib !== '' ? explode(':', $defaultMib)[0].'::'.$baseSymbol : $baseSymbol);

        $cacheKey = implode(':', $mibDirs).'|'.$qualified;
        if (array_key_exists($cacheKey, self::$symbolCache)) {
            $cached = self::$symbolCache[$cacheKey];
            if ($cached === null) {
                return null;
            }

            return [
                'oid' => $cached['oid'].$numericSuffix,
                'enums' => $numericSuffix === '' ? $cached['enums'] : [],
            ];
        }

        if ($mibDirs === []) {
            self::$symbolCache[$cacheKey] = null;

            return null;
        }

        // Tier 2: Dynamic snmptranslate against LibreNMS Master MIB directories
        try {
            $cmd = ['snmptranslate', '-On', '-Td', '-M', '+'.implode(':', $mibDirs), $qualified];
            $proc = new Process($cmd);
            $proc->setTimeout(3);
            $proc->run();

            if (! $proc->isSuccessful()) {
                self::$symbolCache[$cacheKey] = null;

                return null;
            }

            $output = $proc->getOutput();
            $lines = preg_split('/\r?\n/', trim($output)) ?: [];
            $firstLine = trim((string) ($lines[0] ?? ''));
            $oid = $this->extractNumericBaseOid($firstLine);
            if ($oid === null) {
                self::$symbolCache[$cacheKey] = null;

                return null;
            }

            $enums = [];
            if (preg_match('/SYNTAX\s+INTEGER\s*\{([^}]+)\}/i', $output, $em) === 1) {
                if (preg_match_all('/([A-Za-z0-9_-]+)\s*\(\s*(-?\d+)\s*\)/', $em[1], $pairs, PREG_SET_ORDER)) {
                    foreach ($pairs as $pair) {
                        $enums[strtolower($pair[1])] = (int) $pair[2];
                    }
                }
            }

            $result = ['oid' => $oid, 'enums' => $enums];
            self::$symbolCache[$cacheKey] = $result;

            return [
                'oid' => $oid.$numericSuffix,
                'enums' => $numericSuffix === '' ? $enums : [],
            ];
        } catch (Throwable) {
            self::$symbolCache[$cacheKey] = null;

            return null;
        }
    }

    /**
     * Extract an exact target index when YAML `oid` points to a specific instance leaf
     * under `$baseOid` (e.g. `MIKROTIK-MIB::mtxrGaugeTable.1.3.52` under `.1.3...100.1.3`).
     *
     * @param  list<string>  $mibDirs
     */
    private function extractExactInstanceIndex(mixed $rawWalkOid, string $baseOid, string $defaultMib, array $mibDirs): ?string
    {
        if (! is_string($rawWalkOid) || ! str_contains($rawWalkOid, '.')) {
            return null;
        }
        $trimmed = trim($rawWalkOid);
        if (str_starts_with($trimmed, '.')) {
            return null;
        }
        if (preg_match('/\.\d+(?:\.\d+)*$/', $trimmed) !== 1) {
            return null;
        }

        $resolved = $this->resolveSymbolOid($trimmed, $defaultMib, $mibDirs);
        if ($resolved === null) {
            return null;
        }

        $prefix = rtrim($baseOid, '.').'.';
        if (! str_starts_with($resolved['oid'], $prefix)) {
            return null;
        }

        $exactIndex = substr($resolved['oid'], strlen($prefix));

        return $exactIndex !== '' ? $exactIndex : null;
    }

    /**
     * @param  array{start: int, end: int}|null  $slice
     */
    private function sliceIndex(string $index, ?array $slice): string
    {
        if ($slice === null) {
            return $index;
        }

        $parts = explode('.', $index);
        $start = max(0, (int) $slice['start']);
        $end = max($start, (int) $slice['end']);
        $sliced = array_slice($parts, $start, ($end - $start) + 1);

        return $sliced !== [] ? implode('.', $sliced) : $index;
    }

    /**
     * Locate LibreNMS MIB search directories (root `mibs/` plus vendor `mib_dir` from `os_detection/{os}.yaml`).
     *
     * @return list<string>
     */
    private function resolveMibSearchDirs(string $definitionsDir, string $safeOs): array
    {
        $mibsRoot = null;
        $candidates = [
            dirname($definitionsDir, 2).DIRECTORY_SEPARATOR.'mibs',
            dirname($definitionsDir).DIRECTORY_SEPARATOR.'mibs',
            '/opt/librenms/mibs',
        ];
        foreach ($candidates as $cand) {
            if (is_dir($cand)) {
                $mibsRoot = rtrim($cand, DIRECTORY_SEPARATOR);
                break;
            }
        }
        if ($mibsRoot === null) {
            return [];
        }

        $dirs = [$mibsRoot];
        $detectYaml = $definitionsDir.DIRECTORY_SEPARATOR.'os_detection'.DIRECTORY_SEPARATOR.$safeOs.'.yaml';
        if (is_file($detectYaml) && is_readable($detectYaml)) {
            try {
                $parsed = Yaml::parseFile($detectYaml);
                if (is_array($parsed) && isset($parsed['mib_dir'])) {
                    foreach ($this->toStringList($parsed['mib_dir']) as $sub) {
                        $cleanSub = trim($sub, "/\\ \t");
                        if ($cleanSub !== '' && ! str_contains($cleanSub, '..')) {
                            // Include nested vendor parent dirs as well (e.g. `juniper/junos` -> `juniper` + `juniper/junos`)
                            $segments = array_values(array_filter(explode('/', str_replace('\\', '/', $cleanSub))));
                            $accum = '';
                            foreach ($segments as $seg) {
                                $accum = $accum === '' ? $seg : $accum.DIRECTORY_SEPARATOR.$seg;
                                $full = $mibsRoot.DIRECTORY_SEPARATOR.$accum;
                                if (is_dir($full) && ! in_array($full, $dirs, true)) {
                                    $dirs[] = $full;
                                }
                            }
                        }
                    }
                }
            } catch (Throwable) {
                // ignore malformed detection YAML
            }
        }

        return $dirs;
    }

    private function extractMibPrefix(mixed $raw): ?string
    {
        if (! is_string($raw) || ! str_contains($raw, '::')) {
            return null;
        }
        $prefix = trim(substr($raw, 0, strpos($raw, '::') ?: 0));

        return $prefix !== '' ? $prefix : null;
    }

    /**
     * @return list<mixed>
     */
    private function mergeListOption(mixed $groupVal, mixed $itemVal): array
    {
        $out = [];
        foreach ([$groupVal, $itemVal] as $src) {
            if ($src === null) {
                continue;
            }
            if (is_array($src) && array_is_list($src)) {
                foreach ($src as $v) {
                    $out[] = $v;
                }
            } elseif (is_array($src)) {
                $out[] = $src;
            } else {
                $out[] = $src;
            }
        }

        return $out;
    }

    /**
     * @return list<float>
     */
    private function mergeNumericListOption(mixed $groupVal, mixed $itemVal): array
    {
        $out = [];
        foreach ($this->mergeListOption($groupVal, $itemVal) as $v) {
            if (is_numeric($v)) {
                $out[] = (float) $v;
            }
        }

        return $out;
    }

    private function normalizeNumericOid(string $oid): string
    {
        $trimmed = trim($oid);
        if ($trimmed === '') {
            return '';
        }

        return str_starts_with($trimmed, '.') ? $trimmed : '.'.$trimmed;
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
        if ($raw === '' || (str_contains($raw, '::') && ! str_contains($raw, ' '))) {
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
