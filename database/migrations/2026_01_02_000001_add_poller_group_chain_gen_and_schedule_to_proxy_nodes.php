<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proxy_nodes', function (Blueprint $table): void {
            $table->unsignedInteger('poller_group_id')->nullable()->unique()->after('tier');
            $table->unsignedInteger('chain_generation')->default(1)->after('signing_secret');
            $table->unsignedInteger('active_alert_schedule_id')->nullable()->after('alerts_suppressed');
        });
    }

    public function down(): void
    {
        Schema::table('proxy_nodes', function (Blueprint $table): void {
            $table->dropColumn([
                'poller_group_id',
                'chain_generation',
                'active_alert_schedule_id',
            ]);
        });
    }
};
