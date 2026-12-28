<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('proxy_settings')) {
            Schema::create('proxy_settings', function (Blueprint $table): void {
                $table->string('key', 64)->primary();
                $table->text('value')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('proxy_nodes') && ! Schema::hasColumn('proxy_nodes', 'update_policy')) {
            Schema::table('proxy_nodes', function (Blueprint $table): void {
                $table->string('update_policy', 16)->default('auto')->after('agent_version');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('proxy_nodes') && Schema::hasColumn('proxy_nodes', 'update_policy')) {
            Schema::table('proxy_nodes', function (Blueprint $table): void {
                $table->dropColumn('update_policy');
            });
        }

        Schema::dropIfExists('proxy_settings');
    }
};
