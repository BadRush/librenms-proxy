<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proxy_ingest_batches', function (Blueprint $table): void {
            $table->unsignedInteger('chain_generation')->default(1)->after('proxy_node_id');
            // Create the replacement composite unique index first so InnoDB/MariaDB
            // foreign key index requirements on `proxy_node_id` remain satisfied.
            $table->unique(
                ['proxy_node_id', 'chain_generation', 'seq'],
                'proxy_ingest_batches_node_gen_seq_unique',
            );
            $table->dropUnique('proxy_ingest_batches_proxy_node_id_seq_unique');
        });
    }

    public function down(): void
    {
        Schema::table('proxy_ingest_batches', function (Blueprint $table): void {
            $table->unique(['proxy_node_id', 'seq'], 'proxy_ingest_batches_proxy_node_id_seq_unique');
            $table->dropUnique('proxy_ingest_batches_node_gen_seq_unique');
            $table->dropColumn('chain_generation');
        });
    }
};
