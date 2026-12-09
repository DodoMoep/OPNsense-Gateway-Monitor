<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['hourly', 'daily', 'monthly'] as $period) {
            Schema::create("gateway_statistics_{$period}", function (Blueprint $table) use ($period) {
                $table->id();
                $table->foreignId('gateway_id')->constrained()->cascadeOnDelete();
                $table->dateTime('period_start');
                $table->unsignedInteger('total_seconds');
                $table->unsignedInteger('known_seconds')->default(0);
                $table->unsignedInteger('up_seconds')->default(0);
                $table->unsignedInteger('degraded_seconds')->default(0);
                $table->unsignedInteger('down_seconds')->default(0);
                $table->unsignedInteger('maintenance_seconds')->default(0);
                $table->unsignedInteger('maintenance_down_seconds')->default(0);
                $table->unsignedInteger('outage_count')->default(0);
                $table->unsignedInteger('outage_seconds')->default(0);
                $table->unsignedInteger('outage_max_seconds')->default(0);
                $table->unsignedInteger('failover_count')->default(0);
                $table->unsignedInteger('failback_count')->default(0);
                $table->unsignedInteger('replacement_route_seconds')->default(0);
                $table->decimal('rtt_avg_ms', 10, 3)->nullable();
                $table->decimal('rtt_max_ms', 10, 3)->nullable();
                $table->decimal('loss_avg_pct', 6, 2)->nullable();
                $table->unsignedInteger('samples')->default(0);
                $table->dateTime('computed_at');
                $table->unique(['gateway_id', 'period_start'], "gs_{$period}_unique");
                $table->index('period_start', "gs_{$period}_period");
            });
        }
    }

    public function down(): void
    {
        foreach (['hourly', 'daily', 'monthly'] as $period) {
            Schema::dropIfExists("gateway_statistics_{$period}");
        }
    }
};
