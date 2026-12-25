<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proxy_nodes', function (Blueprint $table): void {
            $table->id();
            $table->uuid('proxy_uuid')->unique();
            $table->string('name', 120);
            $table->string('site_code', 64)->unique();
            $table->string('tier', 16)->default('micro'); // micro | full
            $table->string('token_hash', 64)->index();
            $table->string('previous_token_hash', 64)->nullable();
            $table->timestamp('token_grace_until')->nullable();
            $table->text('signing_secret'); // encrypted at rest in production
            $table->unsignedBigInteger('last_acked_seq')->default(0);
            $table->string('last_chain_hash', 64)->default(str_repeat('0', 64));
            $table->unsignedInteger('manifest_version')->default(1);
            $table->unsignedInteger('poll_interval_sec')->default(300);
            $table->unsignedInteger('retention_days')->default(14);
            $table->unsignedInteger('max_disk_mb')->default(2048);
            $table->string('status', 24)->default('pending'); // pending | online | offline | disabled
            $table->boolean('alerts_suppressed')->default(false);
            $table->unsignedInteger('queued_batches')->default(0);
            $table->unsignedBigInteger('sqlite_bytes')->default(0);
            $table->integer('last_clock_skew_sec')->default(0);
            $table->string('agent_version', 32)->nullable();
            $table->timestamp('last_heartbeat_at')->nullable();
            $table->timestamp('offline_since')->nullable();
            $table->timestamps();
        });

        Schema::create('proxy_device_maps', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('proxy_node_id')->constrained('proxy_nodes')->cascadeOnDelete();
            $table->unsignedBigInteger('device_id')->nullable()->index(); // LibreNMS devices.device_id
            $table->string('logical_hostname', 191)->unique(); // unique across branches (e.g. br-sby-rtr01)
            $table->string('target_ip', 64); // branch-local IP (may overlap across branches!)
            $table->unsignedSmallInteger('snmp_port')->default(161);
            $table->string('snmp_version', 8)->default('v2c'); // v2c | v3
            $table->json('snmp_profile')->nullable(); // community / v3 auth params + discovered OIDs
            $table->boolean('icmp_enabled')->default(true);
            $table->boolean('os_sn_probe_enabled')->default(true);
            $table->string('detected_os', 64)->nullable();
            $table->string('detected_hardware', 128)->nullable();
            $table->string('detected_serial', 128)->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamps();

            $table->unique(['proxy_node_id', 'target_ip']);
        });

        Schema::create('proxy_ingest_batches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('proxy_node_id')->constrained('proxy_nodes')->cascadeOnDelete();
            $table->unsignedBigInteger('seq');
            $table->unsignedBigInteger('collected_at'); // original unix epoch on branch
            $table->string('prev_hash', 64);
            $table->string('chain_hash', 64);
            $table->string('payload_sha256', 64);
            $table->unsignedInteger('sample_count')->default(0);
            $table->string('status', 24)->default('applied'); // applied | rejected
            $table->timestamp('received_at');
            $table->timestamps();

            $table->unique(['proxy_node_id', 'seq']);
        });

        Schema::create('proxy_offline_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('proxy_node_id')->constrained('proxy_nodes')->cascadeOnDelete();
            $table->foreignId('proxy_device_map_id')->nullable()->constrained('proxy_device_maps')->nullOnDelete();
            $table->string('event_type', 48); // proxy_unreachable | proxy_recovered | device_down_offline | device_up_offline | clock_skew_warning
            $table->string('severity', 16)->default('warning'); // info | warning | critical
            $table->unsignedBigInteger('occurred_at'); // original branch epoch
            $table->text('message');
            $table->json('context')->nullable();
            $table->timestamps();

            $table->index(['proxy_node_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('proxy_offline_events');
        Schema::dropIfExists('proxy_ingest_batches');
        Schema::dropIfExists('proxy_device_maps');
        Schema::dropIfExists('proxy_nodes');
    }
};
