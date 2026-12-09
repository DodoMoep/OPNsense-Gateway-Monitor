<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_channels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('type', 16); // email | webhook
            $table->text('config'); // encrypted JSON
            $table->boolean('is_enabled')->default(true);
            $table->timestamps();
        });

        Schema::create('notification_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('site_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('firewall_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('gateway_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->json('event_types');
            $table->string('min_severity', 16)->default('warning');
            $table->unsignedInteger('min_duration_seconds')->default(0);
            $table->unsignedInteger('repeat_interval_seconds')->default(0);
            $table->unsignedInteger('escalation_after_seconds')->nullable();
            $table->foreignId('escalation_channel_id')->nullable()->constrained('notification_channels')->nullOnDelete();
            $table->boolean('notify_recovery')->default(true);
            $table->boolean('include_historical')->default(false);
            $table->boolean('send_offline_summary')->default(true);
            $table->boolean('is_enabled')->default(true);
            $table->timestamps();
        });

        Schema::create('notification_channel_rule', function (Blueprint $table) {
            $table->foreignId('notification_rule_id')->constrained()->cascadeOnDelete();
            $table->foreignId('notification_channel_id')->constrained()->cascadeOnDelete();
            $table->primary(['notification_rule_id', 'notification_channel_id'], 'ncr_primary');
        });

        Schema::create('notification_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('notification_rule_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('notification_channel_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('event_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 16); // initial | repeat | escalation | recovery | summary | test
            $table->string('dedup_key', 191)->unique();
            $table->string('status', 16)->default('pending'); // pending|sent|failed|suppressed|cancelled
            $table->string('suppression_reason', 64)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('scheduled_for');
            $table->dateTime('sent_at')->nullable();
            $table->text('error')->nullable();
            $table->string('subject', 255)->nullable();
            $table->json('payload')->nullable();
            $table->timestamps();
            $table->index(['status', 'scheduled_for']);
        });

        Schema::create('maintenance_windows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('site_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('firewall_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('gateway_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->boolean('suppress_notifications')->default(true);
            $table->boolean('exclude_from_sla')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['starts_at', 'ends_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('maintenance_windows');
        Schema::dropIfExists('notification_deliveries');
        Schema::dropIfExists('notification_channel_rule');
        Schema::dropIfExists('notification_rules');
        Schema::dropIfExists('notification_channels');
    }
};
