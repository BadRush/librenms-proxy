<?php

declare(strict_types=1);

namespace BadRush\Proxy\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $proxy_uuid
 * @property string $name
 * @property string $site_code
 * @property string $tier
 * @property int|null $poller_group_id
 * @property string $token_hash
 * @property string|null $previous_token_hash
 * @property Carbon|null $token_grace_until
 * @property string $signing_secret
 * @property int $chain_generation
 * @property int $last_acked_seq
 * @property string $last_chain_hash
 * @property int $manifest_version
 * @property int $poll_interval_sec
 * @property int $retention_days
 * @property int $max_disk_mb
 * @property string $status
 * @property bool $alerts_suppressed
 * @property int|null $active_alert_schedule_id
 * @property int $queued_batches
 * @property int $sqlite_bytes
 * @property int $last_clock_skew_sec
 * @property int|null $last_poll_duration_ms
 * @property int|null $last_cycle_delta_sec
 * @property string|null $agent_version
 * @property string $update_policy
 * @property Carbon|null $last_heartbeat_at
 * @property Carbon|null $offline_since
 * @property-read Collection<int, ProxyDeviceMap> $deviceMaps
 */
class ProxyNode extends Model
{
    public const GENESIS_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    public const UPDATE_POLICY_AUTO = 'auto';

    public const UPDATE_POLICY_CANARY = 'canary';

    public const UPDATE_POLICY_PAUSED = 'paused';

    /**
     * @var list<string>
     */
    public const VALID_UPDATE_POLICIES = [
        self::UPDATE_POLICY_AUTO,
        self::UPDATE_POLICY_CANARY,
        self::UPDATE_POLICY_PAUSED,
    ];

    protected $table = 'proxy_nodes';

    protected $fillable = [
        'proxy_uuid',
        'name',
        'site_code',
        'tier',
        'poller_group_id',
        'token_hash',
        'previous_token_hash',
        'token_grace_until',
        'signing_secret',
        'chain_generation',
        'last_acked_seq',
        'last_chain_hash',
        'manifest_version',
        'poll_interval_sec',
        'retention_days',
        'max_disk_mb',
        'status',
        'alerts_suppressed',
        'active_alert_schedule_id',
        'queued_batches',
        'sqlite_bytes',
        'last_clock_skew_sec',
        'last_poll_duration_ms',
        'last_cycle_delta_sec',
        'agent_version',
        'update_policy',
        'last_heartbeat_at',
        'offline_since',
    ];

    protected $hidden = [
        'token_hash',
        'previous_token_hash',
        'signing_secret',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'poller_group_id' => 'integer',
            'signing_secret' => 'encrypted',
            'chain_generation' => 'integer',
            'last_acked_seq' => 'integer',
            'manifest_version' => 'integer',
            'poll_interval_sec' => 'integer',
            'retention_days' => 'integer',
            'max_disk_mb' => 'integer',
            'alerts_suppressed' => 'boolean',
            'active_alert_schedule_id' => 'integer',
            'queued_batches' => 'integer',
            'sqlite_bytes' => 'integer',
            'last_clock_skew_sec' => 'integer',
            'last_poll_duration_ms' => 'integer',
            'last_cycle_delta_sec' => 'integer',
            'token_grace_until' => 'datetime',
            'last_heartbeat_at' => 'datetime',
            'offline_since' => 'datetime',
        ];
    }

    /**
     * @return HasMany<ProxyDeviceMap, $this>
     */
    public function deviceMaps(): HasMany
    {
        return $this->hasMany(ProxyDeviceMap::class, 'proxy_node_id');
    }

    /**
     * @return HasMany<ProxyIngestBatch, $this>
     */
    public function batches(): HasMany
    {
        return $this->hasMany(ProxyIngestBatch::class, 'proxy_node_id');
    }

    /**
     * @return HasMany<ProxyOfflineEvent, $this>
     */
    public function offlineEvents(): HasMany
    {
        return $this->hasMany(ProxyOfflineEvent::class, 'proxy_node_id');
    }

    /**
     * @return HasMany<ProxyDiscoveryJob, $this>
     */
    public function discoveryJobs(): HasMany
    {
        return $this->hasMany(ProxyDiscoveryJob::class, 'proxy_node_id');
    }

    public function verifyBearerToken(string $plainToken): bool
    {
        return $this->verifyBearerTokenWithMode($plainToken) !== 'invalid';
    }

    /**
     * @return 'current'|'previous'|'invalid'
     */
    public function verifyBearerTokenWithMode(string $plainToken): string
    {
        $hash = hash('sha256', $plainToken);

        if (hash_equals($this->token_hash, $hash)) {
            return 'current';
        }

        if (
            $this->previous_token_hash !== null
            && $this->token_grace_until !== null
            && now()->lessThanOrEqualTo($this->token_grace_until)
            && hash_equals($this->previous_token_hash, $hash)
        ) {
            return 'previous';
        }

        return 'invalid';
    }

    public function isAgentOutdated(?string $recommendedVersion = null): bool
    {
        $current = trim((string) ($this->agent_version ?? ''));
        if ($current === '') {
            return false;
        }

        $target = trim((string) ($recommendedVersion ?? config('librenms-proxy.recommended_agent_version', '0.5.0')));
        if ($target === '') {
            return false;
        }

        $normalizedCurrent = ltrim($current, 'vV');
        $normalizedTarget = ltrim($target, 'vV');

        return version_compare($normalizedCurrent, $normalizedTarget, '<');
    }
}
