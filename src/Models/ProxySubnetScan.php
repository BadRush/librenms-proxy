<?php

declare(strict_types=1);

namespace BadRush\Proxy\Models;

use BadRush\Proxy\Casts\EncryptedSnmpProfileCast;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $proxy_node_id
 * @property string $cidr
 * @property string $snmp_version
 * @property int $snmp_port
 * @property array<string, mixed>|null $snmp_profile
 * @property string $status
 * @property list<array<string, mixed>>|null $results_json
 * @property int $candidate_count
 * @property Carbon|null $requested_at
 * @property Carbon|null $dispatched_at
 * @property Carbon|null $completed_at
 * @property string|null $error_message
 */
class ProxySubnetScan extends Model
{
    public const STATUS_QUEUED = 'queued';

    public const STATUS_DISPATCHED = 'dispatched';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    protected $table = 'proxy_subnet_scans';

    protected $fillable = [
        'proxy_node_id',
        'cidr',
        'snmp_version',
        'snmp_port',
        'snmp_profile',
        'status',
        'results_json',
        'candidate_count',
        'requested_at',
        'dispatched_at',
        'completed_at',
        'error_message',
    ];

    protected $hidden = [
        'snmp_profile',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'proxy_node_id' => 'integer',
            'snmp_port' => 'integer',
            'snmp_profile' => EncryptedSnmpProfileCast::class,
            'results_json' => 'array',
            'candidate_count' => 'integer',
            'requested_at' => 'datetime',
            'dispatched_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<ProxyNode, $this>
     */
    public function proxyNode(): BelongsTo
    {
        return $this->belongsTo(ProxyNode::class, 'proxy_node_id');
    }
}
