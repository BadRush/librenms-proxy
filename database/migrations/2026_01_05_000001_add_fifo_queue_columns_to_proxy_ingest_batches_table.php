<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proxy_ingest_batches', function (Blueprint $table): void {
            $table->longText('pending_payload')->nullable()->after('payload_sha256');
            $table->timestamp('applied_at')->nullable()->after('received_at');
            $table->text('error_message')->nullable()->after('applied_at');

            $table->index(
                ['proxy_node_id', 'status', 'chain_generation', 'seq'],
                'proxy_ingest_batches_fifo_idx',
            );
            $table->index(
                ['status', 'received_at'],
                'proxy_ingest_batches_prune_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::table('proxy_ingest_batches', function (Blueprint $table): void {
            $table->dropIndex('proxy_ingest_batches_fifo_idx');
            $table->dropIndex('proxy_ingest_batches_prune_idx');
            $table->dropColumn([
                'pending_payload',
                'applied_at',
                'error_message',
            ]);
        });
    }
};
