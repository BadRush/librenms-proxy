<?php

declare(strict_types=1);

namespace BadRush\Proxy\Models;

use BadRush\Proxy\Casts\EncryptedSnmpProfileCast;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $proxy_node_id
 * @property int|null $device_id
 * @property string $logical_hostname
 * @property string $target_ip
 * @property int $snmp_port
 * @property string $snmp_version
 * @property array<string, mixed>|null $snmp_profile
 * @property bool $icmp_enabled
 * @property bool $os_sn_probe_enabled
 * @property string|null $detected_os
 * @property string|null $detected_hardware
 * @property string|null $detected_serial
 * @property Carbon|null $last_discovered_at
 * @property bool $enabled
 * @property-read ProxyNode|null $proxyNode
 */
class ProxyDeviceMap extends Model
{
    protected $table = 'proxy_device_maps';

    protected $fillable = [
        'proxy_node_id',
        'device_id',
        'logical_hostname',
        'target_ip',
        'snmp_port',
        'snmp_version',
        'snmp_profile',
        'icmp_enabled',
        'os_sn_probe_enabled',
        'detected_os',
        'detected_hardware',
        'detected_serial',
        'last_discovered_at',
        'enabled',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'device_id' => 'integer',
            'snmp_port' => 'integer',
            'snmp_profile' => EncryptedSnmpProfileCast::class,
            'icmp_enabled' => 'boolean',
            'os_sn_probe_enabled' => 'boolean',
            'last_discovered_at' => 'datetime',
            'enabled' => 'boolean',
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
     * @return HasMany<ProxyDiscoveryJob, $this>
     */
    public function discoveryJobs(): HasMany
    {
        return $this->hasMany(ProxyDiscoveryJob::class, 'proxy_device_map_id');
    }

    /**
     * @return HasOne<ProxyDiscoveryJob, $this>
     */
    public function latestDiscoveryJob(): HasOne
    {
        return $this->hasOne(ProxyDiscoveryJob::class, 'proxy_device_map_id')->latestOfMany('id');
    }
}
