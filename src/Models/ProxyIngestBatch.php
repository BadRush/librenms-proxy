<?php

declare(strict_types=1);

namespace BadRush\Proxy\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $proxy_node_id
 * @property int $seq
 * @property int $collected_at
 * @property string $prev_hash
 * @property string $chain_hash
 * @property string $payload_sha256
 * @property int $sample_count
 * @property string $status
 * @property Carbon $received_at
 */
class ProxyIngestBatch extends Model
{
    protected $table = 'proxy_ingest_batches';

    protected $fillable = [
        'proxy_node_id',
        'seq',
        'collected_at',
        'prev_hash',
        'chain_hash',
        'payload_sha256',
        'sample_count',
        'status',
        'received_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'seq' => 'integer',
            'collected_at' => 'integer',
            'sample_count' => 'integer',
            'received_at' => 'datetime',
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
