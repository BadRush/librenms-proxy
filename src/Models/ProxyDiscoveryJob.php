<?php

declare(strict_types=1);

namespace BadRush\Proxy\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $proxy_node_id
 * @property int $proxy_device_map_id
 * @property string $status
 * @property string $trigger_source
 * @property Carbon|null $requested_at
 * @property Carbon|null $dispatched_at
 * @property Carbon|null $completed_at
 * @property array<string, mixed>|null $summary_json
 * @property string|null $error_message
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ProxyDiscoveryJob extends Model
{
    public const STATUS_QUEUED = 'queued';

    public const STATUS_DISPATCHED = 'dispatched';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    protected $table = 'proxy_discovery_jobs';

    protected $fillable = [
        'proxy_node_id',
        'proxy_device_map_id',
        'status',
        'trigger_source',
        'requested_at',
        'dispatched_at',
        'completed_at',
        'summary_json',
        'error_message',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'proxy_node_id' => 'integer',
            'proxy_device_map_id' => 'integer',
            'requested_at' => 'datetime',
            'dispatched_at' => 'datetime',
            'completed_at' => 'datetime',
            'summary_json' => 'array',
        ];
    }

    /**
     * @return BelongsTo<ProxyNode, $this>
     */
    public function proxyNode(): BelongsTo
    {
        return $this->belongsTo(ProxyNode::class, 'proxy_node_id');
    }

    /**
     * @return BelongsTo<ProxyDeviceMap, $this>
     */
    public function deviceMap(): BelongsTo
    {
        return $this->belongsTo(ProxyDeviceMap::class, 'proxy_device_map_id');
    }
}
