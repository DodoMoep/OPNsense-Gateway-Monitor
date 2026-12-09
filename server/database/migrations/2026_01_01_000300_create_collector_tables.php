<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('collectors', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            // pending (awaiting registration), active, disabled, revoked
            $table->string('status', 16)->default('pending')->index();
            // online, offline, unknown (derived from heartbeats)
            $table->string('connectivity', 16)->default('unknown');
            $table->string('version', 32)->nullable();
            $table->unsignedSmallInteger('protocol_version')->nullable();
            $table->string('architecture', 32)->nullable();
            $table->string('hostname')->nullable();
            $table->string('health', 16)->nullable();
            $table->json('health_details')->nullable();
            $table->unsignedInteger('config_version')->default(0);
            $table->unsignedInteger('applied_config_version')->nullable();
            $table->unsignedBigInteger('pending_records')->default(0);
            $table->unsignedBigInteger('buffer_bytes')->default(0);
            $table->dateTime('oldest_pending_at')->nullable();
            $table->unsignedBigInteger('free_disk_bytes')->nullable();
            $table->unsignedBigInteger('uptime_seconds')->nullable();
            $table->integer('clock_skew_ms')->nullable();
            $table->unsignedInteger('firewall_count')->default(0);
            $table->dateTime('registered_at')->nullable();
            $table->dateTime('last_heartbeat_at')->nullable()->index();
            $table->dateTime('last_sync_at')->nullable();
            $table->dateTime('last_config_fetch_at')->nullable();
            $table->string('last_ip', 45)->nullable();
            $table->boolean('rotation_requested')->default(false);
            // Buffer settings delivered with the configuration.
            $table->unsignedSmallInteger('buffer_days')->default(30);
            $table->unsignedInteger('buffer_max_mb')->default(2048);
            $table->unsignedInteger('batch_size')->default(500);
            $table->unsignedTinyInteger('sync_parallelism')->default(1);
            $table->unsignedSmallInteger('heartbeat_interval')->default(30);
            $table->timestamps();
        });

        Schema::create('collector_credentials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('collector_id')->constrained()->cascadeOnDelete();
            $table->string('type', 16); // registration | access
            $table->char('token_hash', 64)->unique();
            $table->string('token_prefix', 16);
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('used_at')->nullable();
            $table->dateTime('revoked_at')->nullable();
            $table->dateTime('last_used_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['collector_id', 'type', 'revoked_at']);
        });

        // Secret-free snapshot of every configuration version delivered to a collector.
        Schema::create('collector_configurations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('collector_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->char('config_hash', 64);
            $table->json('config');
            $table->dateTime('created_at');
            $table->dateTime('delivered_at')->nullable();
            $table->dateTime('applied_at')->nullable();
            $table->unique(['collector_id', 'version']);
        });

        Schema::create('collector_heartbeats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('collector_id')->constrained()->cascadeOnDelete();
            $table->dateTime('sent_at');
            $table->dateTime('received_at')->index();
            $table->integer('clock_skew_ms')->nullable();
            $table->json('payload');
            $table->index(['collector_id', 'received_at']);
        });

        Schema::create('collector_availability_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('collector_id')->constrained()->cascadeOnDelete();
            $table->string('state', 16); // online | offline | synchronizing
            $table->dateTime('started_at');
            $table->dateTime('ended_at')->nullable();
            $table->dateTime('last_observed_at');
            $table->unsignedInteger('observations')->default(1);
            $table->index(['collector_id', 'started_at']);
        });

        Schema::create('collector_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('collector_id')->constrained()->cascadeOnDelete();
            $table->uuid('batch_uuid');
            $table->char('checksum', 64)->nullable();
            $table->unsignedInteger('record_count');
            $table->unsignedInteger('accepted')->default(0);
            $table->unsignedInteger('duplicates')->default(0);
            $table->unsignedInteger('rejected')->default(0);
            $table->string('status', 16)->default('received'); // received|processed|failed
            $table->dateTime('oldest_observed_at')->nullable();
            $table->dateTime('newest_observed_at')->nullable();
            $table->dateTime('received_at');
            $table->dateTime('processed_at')->nullable();
            $table->text('error')->nullable();
            $table->json('result')->nullable();
            $table->unique(['collector_id', 'batch_uuid']);
            $table->index('received_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('collector_batches');
        Schema::dropIfExists('collector_availability_history');
        Schema::dropIfExists('collector_heartbeats');
        Schema::dropIfExists('collector_configurations');
        Schema::dropIfExists('collector_credentials');
        Schema::dropIfExists('collectors');
    }
};
