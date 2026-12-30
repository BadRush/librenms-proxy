<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('proxy_nodes')) {
            return;
        }

        Schema::table('proxy_nodes', static function (Blueprint $table): void {
            if (! Schema::hasColumn('proxy_nodes', 'last_poll_duration_ms')) {
                $table->unsignedInteger('last_poll_duration_ms')->nullable()->after('last_clock_skew_sec');
            }
            if (! Schema::hasColumn('proxy_nodes', 'last_cycle_delta_sec')) {
                $table->unsignedInteger('last_cycle_delta_sec')->nullable()->after('last_poll_duration_ms');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('proxy_nodes')) {
            return;
        }

        Schema::table('proxy_nodes', static function (Blueprint $table): void {
            $drop = [];
            if (Schema::hasColumn('proxy_nodes', 'last_cycle_delta_sec')) {
                $drop[] = 'last_cycle_delta_sec';
            }
            if (Schema::hasColumn('proxy_nodes', 'last_poll_duration_ms')) {
                $drop[] = 'last_poll_duration_ms';
            }
            if ($drop !== []) {
                $table->dropColumn($drop);
            }
        });
    }
};
