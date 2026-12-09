<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gateways', function (Blueprint $table) {
            $table->id();
            $table->foreignId('firewall_id')->constrained()->cascadeOnDelete();
            // Stable identity: OPNsense configuration UUID. NULL until configuration was read.
            $table->uuid('uuid')->nullable();
            $table->string('name');
            $table->string('interface', 64)->nullable();
            $table->string('interface_description', 128)->nullable();
            $table->string('device', 32)->nullable();
            $table->string('address_family', 8)->nullable(); // inet | inet6
            $table->string('gateway_ip', 64)->nullable();
            $table->string('monitor_ip', 64)->nullable();
            $table->string('description')->nullable();
            $table->unsignedSmallInteger('priority')->nullable();
            $table->unsignedSmallInteger('weight')->nullable();
            $table->boolean('is_upstream')->nullable();
            $table->boolean('is_default_candidate')->nullable();
            $table->boolean('is_disabled')->default(false);
            $table->boolean('is_dynamic')->default(false);
            $table->boolean('monitoring_disabled')->default(false);
            $table->boolean('force_down')->default(false);
            $table->string('connection_type', 16)->nullable(); // fiber|dsl|cable|lte|5g|leased_line|satellite|other
            $table->string('display_label')->nullable();
            // online|degraded|high_latency|packet_loss|down|disabled|monitoring_disabled|unknown|stale
            $table->string('state', 24)->default('unknown')->index();
            $table->string('raw_status', 32)->nullable();
            $table->string('raw_status_translated', 64)->nullable();
            $table->decimal('rtt_ms', 10, 3)->nullable();
            $table->decimal('rttd_ms', 10, 3)->nullable();
            $table->decimal('loss_pct', 6, 2)->nullable();
            $table->dateTime('last_state_change_at')->nullable();
            $table->dateTime('last_measured_at')->nullable();
            $table->boolean('is_default_route')->default(false);
            $table->dateTime('default_route_since')->nullable();
            $table->json('thresholds')->nullable(); // {configured:{...}, effective:{...}}
            $table->boolean('present_in_config')->default(true);
            $table->dateTime('config_seen_at')->nullable();
            $table->timestamps();
            $table->unique(['firewall_id', 'uuid']);
            $table->index(['firewall_id', 'name']);
        });

        // History of names, gateway IPs and monitor IPs (DHCP changes keep the gateway identity).
        Schema::create('gateway_addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gateway_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16); // gateway_ip | monitor_ip | name
            $table->string('value', 191);
            $table->dateTime('first_seen_at');
            $table->dateTime('last_seen_at');
            $table->unique(['gateway_id', 'kind', 'value']);
            $table->index(['kind', 'value']);
        });

        Schema::create('gateway_configuration_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gateway_id')->constrained()->cascadeOnDelete();
            $table->char('hash', 64);
            $table->json('config'); // normalized incl. configured + effective thresholds
            $table->json('changes')->nullable(); // diff to previous snapshot
            $table->dateTime('valid_from');
            $table->dateTime('valid_to')->nullable();
            $table->index(['gateway_id', 'valid_from']);
        });

        Schema::create('gateway_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('firewall_id')->constrained()->cascadeOnDelete();
            $table->uuid('uuid')->nullable();
            $table->string('name');
            $table->string('description')->nullable();
            $table->string('trigger', 32)->nullable(); // down|downloss|downlatency|downlosslatency
            $table->string('pool_options', 64)->nullable();
            // derived status: ok | failover_active | unavailable | unknown
            $table->string('status', 24)->default('unknown');
            $table->unsignedTinyInteger('derived_active_tier')->nullable();
            $table->dateTime('derived_at')->nullable();
            $table->boolean('present_in_config')->default(true);
            $table->dateTime('config_seen_at')->nullable();
            $table->timestamps();
            $table->unique(['firewall_id', 'uuid']);
            $table->index(['firewall_id', 'name']);
        });

        Schema::create('gateway_group_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gateway_group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('gateway_id')->nullable()->constrained()->nullOnDelete();
            $table->string('gateway_name');
            $table->unsignedTinyInteger('tier');
            $table->boolean('is_missing')->default(false);
            // Status reported inside the group search response (e.g. "Disabled or inactive").
            $table->string('reported_status', 64)->nullable();
            $table->timestamps();
            $table->unique(['gateway_group_id', 'gateway_name', 'tier'], 'ggm_unique');
        });

        Schema::create('gateway_group_configuration_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gateway_group_id')->constrained()->cascadeOnDelete();
            $table->char('hash', 64);
            $table->json('config');
            $table->json('changes')->nullable();
            $table->dateTime('valid_from');
            $table->dateTime('valid_to')->nullable();
            $table->index(['gateway_group_id', 'valid_from'], 'ggcs_group_from');
        });

        Schema::create('gateway_measurements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gateway_id')->constrained()->cascadeOnDelete();
            $table->dateTime('measured_at');
            $table->decimal('rtt_ms', 10, 3)->nullable();
            $table->decimal('rttd_ms', 10, 3)->nullable();
            $table->decimal('loss_pct', 6, 2)->nullable();
            $table->string('raw_status', 32)->nullable();
            $table->string('state', 24);
            $table->string('source', 16);
            $table->unique(['gateway_id', 'measured_at']);
            $table->index('measured_at');
        });

        // State segments; extended while consecutive readings agree and are not stale.
        Schema::create('gateway_status_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gateway_id')->constrained()->cascadeOnDelete();
            $table->string('state', 24);
            $table->string('raw_status', 32)->nullable();
            $table->string('source', 16);
            $table->string('confidence', 16)->default('confirmed');
            $table->dateTime('started_at');
            $table->dateTime('ended_at')->nullable();
            $table->dateTime('last_observed_at');
            $table->unsignedInteger('observations')->default(1);
            $table->index(['gateway_id', 'started_at']);
            $table->index(['gateway_id', 'last_observed_at']);
        });

        // Default routes per address family; a new row only when the set of default routes changes.
        Schema::create('routing_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('firewall_id')->constrained()->cascadeOnDelete();
            $table->string('address_family', 8);
            $table->char('hash', 64);
            $table->json('default_routes');
            $table->unsignedInteger('route_count')->nullable();
            $table->dateTime('valid_from');
            $table->dateTime('last_seen_at');
            $table->dateTime('valid_to')->nullable();
            $table->string('source', 16);
            $table->index(['firewall_id', 'address_family', 'valid_from'], 'rs_fw_af_from');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('routing_snapshots');
        Schema::dropIfExists('gateway_status_history');
        Schema::dropIfExists('gateway_measurements');
        Schema::dropIfExists('gateway_group_configuration_snapshots');
        Schema::dropIfExists('gateway_group_members');
        Schema::dropIfExists('gateway_groups');
        Schema::dropIfExists('gateway_configuration_snapshots');
        Schema::dropIfExists('gateway_addresses');
        Schema::dropIfExists('gateways');
    }
};
