<?php

declare(strict_types=1);

namespace BadRush\Proxy\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Manages idempotent installation of recommended native LibreNMS Alert Rules
 * for proxy WAN reachability and failed outbox batch monitoring.
 */
final class RecommendedAlertRuleService
{
    /**
     * @return list<array{
     *     name: string,
     *     severity: 'critical'|'warning',
     *     query: string,
     *     notes: string,
     *     extra: array<string, mixed>
     * }>
     */
    public function definitions(): array
    {
        return [
            [
                'name' => 'Proxy WAN Unreachable',
                'severity' => 'critical',
                'query' => "SELECT * FROM proxy_nodes,devices WHERE (devices.device_id = ? AND devices.poller_group = 0 AND devices.disabled = 0) AND proxy_nodes.status = 'offline' AND devices.device_id = (SELECT MIN(d2.device_id) FROM devices d2 WHERE d2.poller_group = 0 AND d2.disabled = 0)",
                'notes' => 'Fires a single critical alert anchored on Master (poller_group = 0, never muted by branch alert_schedule) when any branch proxy WAN heartbeat times out.',
                'extra' => [
                    'mute' => false,
                    'count' => '1',
                    'delay' => '0',
                    'invert' => false,
                    'interval' => '300',
                    'recovery' => true,
                    'acknowledgement' => false,
                ],
            ],
            [
                'name' => 'Proxy Ingest Batch Failed',
                'severity' => 'warning',
                'query' => "SELECT * FROM proxy_ingest_batches,proxy_nodes,devices WHERE (devices.device_id = ? AND devices.poller_group = 0 AND devices.disabled = 0 AND proxy_ingest_batches.proxy_node_id = proxy_nodes.id) AND proxy_ingest_batches.status = 'failed' AND devices.device_id = (SELECT MIN(d2.device_id) FROM devices d2 WHERE d2.poller_group = 0 AND d2.disabled = 0)",
                'notes' => 'Alerts NOC (anchored on Master poller_group = 0) when a queued outbox batch permanently fails decoding or replay. Inspect via `php artisan librenms-proxy:health` and Events & Sync tab.',
                'extra' => [
                    'mute' => false,
                    'count' => '1',
                    'delay' => '0',
                    'invert' => false,
                    'interval' => '300',
                    'recovery' => true,
                    'acknowledgement' => false,
                ],
            ],
        ];
    }

    public function isNativeAlertRulesAvailable(): bool
    {
        return Schema::hasTable('alert_rules');
    }

    /**
     * @return list<array{
     *     name: string,
     *     severity: 'critical'|'warning',
     *     query: string,
     *     notes: string,
     *     installed: bool
     * }>
     */
    public function inspectStatus(): array
    {
        $available = $this->isNativeAlertRulesAvailable();
        $installedNames = $available
            ? DB::table('alert_rules')
                ->whereIn('name', array_column($this->definitions(), 'name'))
                ->pluck('name')
                ->map(static fn (mixed $v): string => (string) $v)
                ->all()
            : [];

        $out = [];
        foreach ($this->definitions() as $def) {
            $out[] = [
                'name' => $def['name'],
                'severity' => $def['severity'],
                'query' => $def['query'],
                'notes' => $def['notes'],
                'installed' => in_array($def['name'], $installedNames, true),
            ];
        }

        return $out;
    }

    /**
     * Idempotently install recommended alert rules into native LibreNMS `alert_rules`.
     *
     * @return array{available: bool, created: int, existing: int}
     */
    public function installNativeRules(): array
    {
        if (! $this->isNativeAlertRulesAvailable()) {
            return [
                'available' => false,
                'created' => 0,
                'existing' => 0,
            ];
        }

        $hasRuleCol = Schema::hasColumn('alert_rules', 'rule');
        $hasBuilderCol = Schema::hasColumn('alert_rules', 'builder');
        $hasProcCol = Schema::hasColumn('alert_rules', 'proc');
        $hasInvertMapCol = Schema::hasColumn('alert_rules', 'invert_map');
        $hasNotesCol = Schema::hasColumn('alert_rules', 'notes');

        $created = 0;
        $existing = 0;

        foreach ($this->definitions() as $def) {
            $existingRow = DB::table('alert_rules')->where('name', $def['name'])->first(['id', 'query']);
            if ($existingRow !== null) {
                // Upgrade legacy self-deadlocking branch-anchored query to Master anchor automatically
                if (is_string($existingRow->query ?? null) && str_contains($existingRow->query, 'devices.poller_group = proxy_nodes.poller_group_id')) {
                    $update = ['query' => $def['query']];
                    if ($hasNotesCol) {
                        $update['notes'] = $def['notes'];
                    }
                    DB::table('alert_rules')->where('id', (int) $existingRow->id)->update($update);
                }
                $existing++;

                continue;
            }

            $row = [
                'name' => $def['name'],
                'severity' => $def['severity'],
                'extra' => json_encode($def['extra'], JSON_THROW_ON_ERROR),
                'disabled' => 0,
                'query' => $def['query'],
            ];

            if ($hasRuleCol) {
                $row['rule'] = '';
            }
            if ($hasBuilderCol) {
                $row['builder'] = json_encode(['condition' => 'AND', 'rules' => [], 'valid' => true], JSON_THROW_ON_ERROR);
            }
            if ($hasProcCol) {
                $row['proc'] = '';
            }
            if ($hasInvertMapCol) {
                $row['invert_map'] = 0;
            }
            if ($hasNotesCol) {
                $row['notes'] = $def['notes'];
            }

            DB::table('alert_rules')->insert($row);
            $created++;
        }

        return [
            'available' => true,
            'created' => $created,
            'existing' => $existing,
        ];
    }
}
