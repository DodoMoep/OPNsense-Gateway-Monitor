<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('raw_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('firewall_id')->constrained()->cascadeOnDelete();
            $table->string('log_type', 16); // gateways | system
            $table->char('fingerprint', 64);
            $table->string('local_timestamp', 32);
            $table->dateTime('logged_at'); // UTC
            $table->boolean('timestamp_ambiguous')->default(false);
            $table->smallInteger('facility')->nullable();
            $table->string('severity', 16)->nullable();
            $table->string('process_name', 64)->nullable();
            $table->string('pid', 16)->nullable();
            $table->text('line');
            $table->unsignedSmallInteger('occurrence')->default(1);
            $table->string('source', 16);
            $table->foreignId('import_run_id')->nullable()->constrained()->nullOnDelete();
            $table->dateTime('received_at');
            $table->dateTime('processed_at')->nullable();
            $table->unique(['firewall_id', 'fingerprint']);
            $table->index(['firewall_id', 'log_type', 'logged_at']);
            $table->index('logged_at');
        });

        Schema::create('events', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('site_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('firewall_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('gateway_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('collector_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 48)->index();
            $table->string('severity', 16); // info | warning | critical
            $table->string('confidence', 16);
            $table->dateTime('occurred_at');
            $table->dateTime('received_at');
            $table->boolean('is_historical')->default(false);
            $table->string('summary', 500);
            $table->json('details')->nullable();
            $table->string('dedup_key', 191)->unique();
            $table->string('subject_type', 128)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->foreignId('raw_log_id')->nullable()->constrained()->nullOnDelete();
            $table->dateTime('notified_at')->nullable();
            $table->index(['subject_type', 'subject_id']);
            $table->index(['customer_id', 'occurred_at']);
            $table->index(['firewall_id', 'occurred_at']);
            $table->index(['gateway_id', 'occurred_at']);
        });

        Schema::create('gateway_outages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gateway_id')->constrained()->cascadeOnDelete();
            $table->foreignId('firewall_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16); // down | packet_loss | high_latency
            $table->dateTime('started_at')->nullable(); // NULL = unknown start
            $table->dateTime('start_lower_bound')->nullable(); // last time known good
            $table->dateTime('ended_at')->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->string('cause', 255)->nullable();
            $table->string('source', 16); // gateway_log | status
            $table->string('confidence', 16);
            $table->string('status', 16)->default('open'); // open | closed
            $table->foreignId('start_raw_log_id')->nullable()->constrained('raw_logs')->nullOnDelete();
            $table->foreignId('end_raw_log_id')->nullable()->constrained('raw_logs')->nullOnDelete();
            $table->json('evidence')->nullable();
            $table->timestamps();
            $table->index(['gateway_id', 'started_at']);
            $table->index(['firewall_id', 'status']);
            $table->index(['gateway_id', 'kind', 'status']);
        });

        Schema::create('failover_episodes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('firewall_id')->constrained()->cascadeOnDelete();
            $table->string('address_family', 8);
            $table->foreignId('origin_gateway_id')->nullable()->constrained('gateways')->nullOnDelete();
            $table->string('origin_ip', 64)->nullable();
            $table->dateTime('started_at');
            $table->dateTime('ended_at')->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->string('status', 16)->default('open'); // open | closed
            $table->unsignedSmallInteger('step_count')->default(0);
            $table->json('path')->nullable(); // [{gateway_id, ip, name, from, to, seconds}]
            $table->string('cause', 255)->nullable();
            $table->string('confidence', 16);
            $table->timestamps();
            $table->index(['firewall_id', 'started_at']);
        });

        Schema::create('route_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('firewall_id')->constrained()->cascadeOnDelete();
            $table->string('address_family', 8);
            $table->dateTime('changed_at');
            $table->foreignId('from_gateway_id')->nullable()->constrained('gateways')->nullOnDelete();
            $table->string('from_ip', 64)->nullable();
            $table->foreignId('to_gateway_id')->nullable()->constrained('gateways')->nullOnDelete();
            $table->string('to_ip', 64);
            $table->string('source', 16); // system_log | routing_table
            $table->string('confidence', 16);
            // failover | failback | switch | unclassified | initial
            $table->string('classification', 16);
            $table->json('down_gateways')->nullable(); // from "ignoring down gateways"
            $table->foreignId('raw_log_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('failover_episode_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['firewall_id', 'address_family', 'changed_at', 'to_ip'], 'route_changes_unique');
            $table->index(['firewall_id', 'changed_at']);
        });

        Schema::create('failover_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('failover_episode_id')->constrained()->cascadeOnDelete();
            $table->foreignId('route_change_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('firewall_id')->constrained()->cascadeOnDelete();
            $table->string('address_family', 8);
            $table->unsignedSmallInteger('sequence');
            $table->string('type', 16); // failover | switch | failback
            $table->foreignId('from_gateway_id')->nullable()->constrained('gateways')->nullOnDelete();
            $table->string('from_ip', 64)->nullable();
            $table->foreignId('to_gateway_id')->nullable()->constrained('gateways')->nullOnDelete();
            $table->string('to_ip', 64);
            $table->dateTime('started_at');
            $table->dateTime('ended_at')->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->string('cause', 255)->nullable();
            $table->json('related_outage_ids')->nullable();
            $table->string('confidence', 16);
            $table->timestamps();
            $table->unique(['failover_episode_id', 'sequence']);
            $table->index(['firewall_id', 'started_at']);
        });

        Schema::create('data_gaps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('firewall_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('collector_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('data_type', 48); // gateway_status | log:gateways:ALERT | collector_buffer ...
            $table->dateTime('started_at');
            $table->dateTime('ended_at')->nullable(); // NULL = still open
            $table->string('reason', 255)->nullable();
            $table->boolean('reconstructable')->default(true);
            $table->string('status', 16)->default('open'); // open | closed
            $table->dateTime('detected_at');
            $table->timestamps();
            $table->index(['firewall_id', 'data_type', 'started_at']);
        });

        Schema::create('configuration_warnings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('firewall_id')->constrained()->cascadeOnDelete();
            $table->foreignId('gateway_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('gateway_group_id')->nullable()->constrained()->nullOnDelete();
            $table->string('code', 48);
            $table->string('subject_key', 191);
            $table->string('severity', 16);
            $table->json('context')->nullable();
            $table->dateTime('first_detected_at');
            $table->dateTime('last_detected_at');
            $table->dateTime('resolved_at')->nullable();
            $table->dateTime('acknowledged_at')->nullable();
            $table->foreignId('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['firewall_id', 'code', 'subject_key', 'resolved_at'], 'cw_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('configuration_warnings');
        Schema::dropIfExists('data_gaps');
        Schema::dropIfExists('failover_events');
        Schema::dropIfExists('route_changes');
        Schema::dropIfExists('failover_episodes');
        Schema::dropIfExists('gateway_outages');
        Schema::dropIfExists('events');
        Schema::dropIfExists('raw_logs');
    }
};
