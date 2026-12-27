<?php

declare(strict_types=1);

namespace BadRush\Proxy\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $proxy_node_id
 * @property int $chain_generation
 * @property int $seq
 * @property int $collected_at
 * @property string $prev_hash
 * @property string $chain_hash
 * @property string $payload_sha256
 * @property string|null $pending_payload
 * @property int $sample_count
 * @property string $status
 * @property Carbon $received_at
 * @property Carbon|null $applied_at
 * @property string|null $error_message
 */
class ProxyIngestBatch extends Model
{
    public const STATUS_QUEUED = 'queued';

    public const STATUS_APPLIED = 'applied';

    public const STATUS_FAILED = 'failed';

    public const STATUS_REJECTED = 'rejected';

    protected $table = 'proxy_ingest_batches';

    protected $fillable = [
        'proxy_node_id',
        'chain_generation',
        'seq',
        'collected_at',
        'prev_hash',
        'chain_hash',
        'payload_sha256',
        'pending_payload',
        'sample_count',
        'status',
        'received_at',
        'applied_at',
        'error_message',
    ];

    protected $hidden = [
        'pending_payload',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'chain_generation' => 'integer',
            'seq' => 'integer',
            'collected_at' => 'integer',
            'sample_count' => 'integer',
            'received_at' => 'datetime',
            'applied_at' => 'datetime',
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
