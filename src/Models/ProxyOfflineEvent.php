<?php

declare(strict_types=1);

namespace BadRush\Proxy\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $proxy_node_id
 * @property int|null $proxy_device_map_id
 * @property string $event_type
 * @property string $severity
 * @property int $occurred_at
 * @property string $message
 * @property array<string, mixed>|null $context
 */
class ProxyOfflineEvent extends Model
{
    protected $table = 'proxy_offline_events';

    protected $fillable = [
        'proxy_node_id',
        'proxy_device_map_id',
        'event_type',
        'severity',
        'occurred_at',
        'message',
        'context',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'occurred_at' => 'integer',
            'context' => 'array',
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
