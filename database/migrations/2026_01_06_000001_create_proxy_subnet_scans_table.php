<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proxy_subnet_scans', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('proxy_node_id')->constrained('proxy_nodes')->cascadeOnDelete();
            $table->string('cidr', 32);
            $table->string('snmp_version', 8)->default('v2c');
            $table->unsignedSmallInteger('snmp_port')->default(161);
            $table->json('snmp_profile')->nullable();
            $table->string('status', 24)->default('queued'); // queued | dispatched | completed | failed
            $table->longText('results_json')->nullable();
            $table->unsignedInteger('candidate_count')->default(0);
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamps();

            $table->index(['proxy_node_id', 'status', 'id'], 'proxy_subnet_scans_node_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('proxy_subnet_scans');
    }
};
