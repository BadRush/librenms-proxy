<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('proxy_device_maps', 'last_discovered_at')) {
            Schema::table('proxy_device_maps', static function (Blueprint $table): void {
                $table->timestamp('last_discovered_at')->nullable()->after('detected_serial');
            });
        }

        if (! Schema::hasTable('proxy_discovery_jobs')) {
            Schema::create('proxy_discovery_jobs', static function (Blueprint $table): void {
                $table->id();
                $table->foreignId('proxy_node_id')
                    ->constrained('proxy_nodes')
                    ->cascadeOnDelete();
                $table->foreignId('proxy_device_map_id')
                    ->constrained('proxy_device_maps')
                    ->cascadeOnDelete();
                $table->string('status', 16)->default('queued')->index(); // queued | dispatched | completed | failed
                $table->string('trigger_source', 24)->default('manual'); // manual | auto_new | scheduled
                $table->timestamp('requested_at')->nullable();
                $table->timestamp('dispatched_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->json('summary_json')->nullable();
                $table->text('error_message')->nullable();
                $table->timestamps();

                $table->index(['proxy_node_id', 'status', 'id'], 'idx_proxy_discovery_queue');
                $table->index(['proxy_device_map_id', 'status'], 'idx_proxy_discovery_device');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('proxy_discovery_jobs');

        if (Schema::hasColumn('proxy_device_maps', 'last_discovered_at')) {
            Schema::table('proxy_device_maps', static function (Blueprint $table): void {
                $table->dropColumn('last_discovered_at');
            });
        }
    }
};
