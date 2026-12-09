<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('firewalls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('hostname')->nullable();
            $table->string('base_url');
            $table->text('api_key')->nullable();    // encrypted cast
            $table->text('api_secret')->nullable(); // encrypted cast
            $table->string('monitoring_mode', 16)->default('direct'); // direct | collector
            $table->foreignId('collector_id')->nullable()->constrained()->nullOnDelete();
            // Explicitly allow an additional direct poller next to the collector (deduplicated).
            $table->boolean('allow_parallel_collection')->default(false);
            $table->boolean('verify_tls')->default(true);
            $table->text('ca_certificate')->nullable();
            $table->boolean('allow_insecure_tls')->default(false);
            $table->unsignedSmallInteger('timeout_seconds')->default(15);
            $table->json('intervals')->nullable();
            $table->string('timezone', 64)->nullable();
            $table->boolean('is_enabled')->default(true)->index();
            $table->boolean('maintenance_mode')->default(false);
            // reachable | unreachable | api_error | unknown
            $table->string('reachability', 16)->default('unknown');
            $table->unsignedSmallInteger('consecutive_failures')->default(0);
            $table->dateTime('last_success_at')->nullable();
            $table->dateTime('last_attempt_at')->nullable();
            $table->dateTime('last_data_at')->nullable();
            $table->dateTime('last_sync_at')->nullable();
            $table->string('last_error_class', 32)->nullable();
            $table->text('last_error')->nullable();
            $table->string('opnsense_version', 32)->nullable();
            $table->string('opnsense_version_source', 64)->nullable();
            $table->dateTime('initial_import_completed_at')->nullable();
            // Pending manual re-import for collector mode: {id, from_local, requested_at}
            $table->json('collector_reimport')->nullable();
            $table->json('latest_routes')->nullable();
            $table->dateTime('latest_routes_at')->nullable();
            $table->timestamps();
            $table->index(['customer_id', 'site_id']);
            $table->index(['monitoring_mode', 'is_enabled']);
        });

        Schema::create('firewall_capabilities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('firewall_id')->constrained()->cascadeOnDelete();
            $table->string('capability', 32);
            // supported | unsupported | auth_error | forbidden | tls_error | network_error |
            // timeout | format_error | server_error | rate_limited | unknown
            $table->string('status', 16);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('message', 500)->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->dateTime('checked_at');
            $table->unique(['firewall_id', 'capability']);
        });

        Schema::create('firewall_configuration_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('firewall_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 32); // gateway_config | routing_settings | group_config
            $table->char('hash', 64);
            $table->json('payload');
            $table->dateTime('captured_at');
            $table->dateTime('last_seen_at');
            $table->dateTime('received_at');
            $table->unique(['firewall_id', 'kind', 'hash', 'captured_at'], 'fw_cfg_snap_unique');
            $table->index(['firewall_id', 'kind', 'last_seen_at'], 'fw_cfg_snap_seen');
        });

        Schema::create('firewall_availability_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('firewall_id')->constrained()->cascadeOnDelete();
            $table->string('state', 16); // reachable | unreachable | api_error
            $table->string('reason', 255)->nullable();
            $table->string('source', 16); // direct | collector
            $table->dateTime('started_at');
            $table->dateTime('ended_at')->nullable();
            $table->dateTime('last_observed_at');
            $table->unsignedInteger('observations')->default(1);
            $table->index(['firewall_id', 'started_at']);
        });

        // Persistent watermarks per firewall and log stream / data type.
        Schema::create('sync_states', function (Blueprint $table) {
            $table->id();
            $table->foreignId('firewall_id')->constrained()->cascadeOnDelete();
            $table->string('stream', 64); // e.g. log:gateways:ALERT, data:gateway_status
            $table->string('source', 16); // direct | collector
            $table->string('watermark_local', 32)->nullable();
            $table->dateTime('watermark_at')->nullable();
            $table->dateTime('last_observed_at')->nullable();
            $table->dateTime('last_success_at')->nullable();
            $table->dateTime('last_attempt_at')->nullable();
            $table->text('last_error')->nullable();
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->dateTime('next_attempt_at')->nullable();
            $table->timestamps();
            $table->unique(['firewall_id', 'stream', 'source']);
        });

        Schema::create('import_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('firewall_id')->constrained()->cascadeOnDelete();
            $table->string('stream', 64);
            $table->string('mode', 16); // initial | incremental | manual | recovery
            $table->string('source', 16);
            $table->string('status', 16)->default('running'); // running | completed | partial | failed
            $table->dateTime('started_at');
            $table->dateTime('finished_at')->nullable();
            $table->unsignedInteger('pages')->default(0);
            $table->unsignedInteger('rows_fetched')->default(0);
            $table->unsignedInteger('rows_new')->default(0);
            $table->unsignedInteger('rows_duplicate')->default(0);
            $table->string('oldest_local', 32)->nullable();
            $table->string('newest_local', 32)->nullable();
            $table->boolean('reached_watermark')->default(false);
            $table->boolean('reached_end')->default(false);
            $table->boolean('gap_detected')->default(false);
            $table->json('anomalies')->nullable();
            $table->text('error')->nullable();
            $table->foreignId('triggered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->index(['firewall_id', 'started_at']);
        });

        Schema::create('monitoring_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('firewall_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 32);
            $table->string('source', 16);
            $table->string('status', 16); // success | failed
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('error_class', 32)->nullable();
            $table->string('error', 500)->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->dateTime('observed_at');
            $table->dateTime('received_at');
            $table->index(['firewall_id', 'kind', 'observed_at']);
            $table->index('received_at');
        });

        // Record level idempotency for observation envelopes (ADR-0002).
        Schema::create('ingested_records', function (Blueprint $table) {
            $table->id();
            $table->uuid('record_id')->unique();
            $table->foreignId('firewall_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 32);
            $table->dateTime('observed_at');
            $table->dateTime('received_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ingested_records');
        Schema::dropIfExists('monitoring_runs');
        Schema::dropIfExists('import_runs');
        Schema::dropIfExists('sync_states');
        Schema::dropIfExists('firewall_availability_history');
        Schema::dropIfExists('firewall_configuration_snapshots');
        Schema::dropIfExists('firewall_capabilities');
        Schema::dropIfExists('firewalls');
    }
};
