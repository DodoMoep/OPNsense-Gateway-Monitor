<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Notification and reporting system (ADR-0009).
 *
 * Replaces notification_channels by mail_transport_profiles and converts existing channels,
 * rules and deliveries so that installations keep working after the update.
 */
return new class extends Migration
{
    public function up(): void
    {
        // System events (failed jobs/tasks, delivery problems) have no customer.
        Schema::table('events', function (Blueprint $table) {
            $table->unsignedBigInteger('customer_id')->nullable()->change();
        });

        // Customer logo for notification and report headers (served by key, no tokens in links).
        Schema::table('customers', function (Blueprint $table) {
            $table->string('logo_key', 40)->nullable()->unique();
            $table->string('logo_mime', 32)->nullable();
            $table->longText('logo_data')->nullable();
        });

        Schema::create('mail_transport_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('method', 16); // smtp | graph | webhook
            $table->text('config'); // encrypted JSON (secrets included)
            $table->boolean('is_enabled')->default(true);
            $table->boolean('is_default')->default(false);
            $table->string('from_address')->nullable();
            $table->string('from_name')->nullable();
            $table->string('reply_to')->nullable();
            $table->foreignId('fallback_profile_id')->nullable()->constrained('mail_transport_profiles')->nullOnDelete();
            $table->unsignedSmallInteger('rate_limit_per_minute')->nullable();
            $table->dateTime('last_success_at')->nullable();
            $table->dateTime('last_error_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
            $table->index(['customer_id', 'method']);
        });

        Schema::create('notification_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('site_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('email');
            $table->string('locale', 5)->default('de');
            $table->string('timezone', 64)->nullable();
            $table->boolean('is_enabled')->default(true);
            $table->timestamps();
            $table->index(['customer_id', 'email']);
        });

        Schema::create('notification_recipient_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('notification_recipient_group_members', function (Blueprint $table) {
            $table->foreignId('notification_recipient_group_id')->constrained(indexName: 'nrgm_group_fk')->cascadeOnDelete();
            $table->foreignId('notification_recipient_id')->constrained(indexName: 'nrgm_recipient_fk')->cascadeOnDelete();
            $table->primary(['notification_recipient_group_id', 'notification_recipient_id'], 'nrgm_primary');
        });

        // Shared by rules (step 0), escalation steps (step >= 1) and report schedules.
        Schema::create('notification_recipient_assignments', function (Blueprint $table) {
            $table->id();
            $table->string('assignable_type', 16); // rule | report
            $table->unsignedBigInteger('assignable_id');
            $table->unsignedTinyInteger('step')->default(0);
            $table->string('field', 3)->default('to'); // to | cc | bcc
            $table->foreignId('notification_recipient_id')->nullable()->constrained(indexName: 'nra_recipient_fk')->cascadeOnDelete();
            $table->foreignId('notification_recipient_group_id')->nullable()->constrained(indexName: 'nra_group_fk')->cascadeOnDelete();
            $table->index(['assignable_type', 'assignable_id'], 'nra_assignable');
        });

        Schema::create('notification_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('set_name', 64)->default('default');
            $table->string('template_key', 48); // incident_opened | incident_updated | ... | report | test
            $table->string('locale', 5);
            $table->string('subject', 255);
            $table->longText('body_html');
            $table->longText('body_text');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['template_key', 'locale', 'set_name', 'customer_id'], 'ntpl_lookup');
        });

        Schema::create('notification_template_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('notification_template_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('subject', 255);
            $table->longText('body_html');
            $table->longText('body_text');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('created_at');
            $table->unique(['notification_template_id', 'version'], 'ntplv_unique');
        });

        Schema::table('notification_rules', function (Blueprint $table) {
            $table->text('description')->nullable();
            $table->foreignId('gateway_group_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('collector_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('transport_profile_id')->nullable()->constrained('mail_transport_profiles')->nullOnDelete();
            $table->string('template_set', 64)->nullable();
            $table->string('locale', 5)->nullable();
            $table->boolean('correlation_enabled')->default(true);
            $table->unsignedInteger('correlation_window_seconds')->nullable();
            $table->boolean('immediate_critical')->default(false);
            $table->boolean('respect_maintenance')->default(true);
            $table->json('time_windows')->nullable();
            $table->json('escalation_steps')->nullable();
        });

        Schema::create('notification_rule_webhooks', function (Blueprint $table) {
            $table->foreignId('notification_rule_id')->constrained()->cascadeOnDelete();
            $table->foreignId('transport_profile_id')->constrained('mail_transport_profiles')->cascadeOnDelete();
            $table->primary(['notification_rule_id', 'transport_profile_id'], 'nrw_primary');
        });

        Schema::create('notification_incidents', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('kind', 16)->default('incident'); // incident | notice | offline_review | system
            $table->foreignId('customer_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('site_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('firewall_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('collector_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('failover_episode_id')->nullable()->constrained()->nullOnDelete();
            $table->string('correlation_key', 191)->index();
            $table->string('status', 16)->default('open'); // open | resolved
            $table->string('severity', 16)->default('warning');
            $table->string('title', 255);
            $table->dateTime('opened_at');
            $table->dateTime('last_event_at');
            $table->dateTime('resolved_at')->nullable();
            $table->boolean('is_historical')->default(false);
            $table->json('details')->nullable();
            $table->timestamps();
            $table->index(['status', 'correlation_key']);
            $table->index(['customer_id', 'opened_at']);
        });

        Schema::create('notification_incident_events', function (Blueprint $table) {
            $table->foreignId('notification_incident_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->primary(['notification_incident_id', 'event_id'], 'nie_primary');
            $table->index('event_id');
        });

        Schema::create('report_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('site_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('firewall_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('gateway_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('interval', 16); // daily | weekly | monthly | quarterly | yearly
            $table->string('send_time', 5)->default('07:00');
            $table->string('timezone', 64)->default('Europe/Berlin');
            $table->string('locale', 5)->default('de');
            $table->json('formats'); // html, pdf, csv
            $table->json('metrics')->nullable();
            $table->foreignId('transport_profile_id')->nullable()->constrained('mail_transport_profiles')->nullOnDelete();
            $table->string('template_set', 64)->nullable();
            $table->boolean('is_enabled')->default(true);
            $table->dateTime('next_run_at')->nullable();
            $table->dateTime('last_run_at')->nullable();
            $table->timestamps();
        });

        Schema::create('report_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('report_schedule_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->cascadeOnDelete();
            $table->dateTime('period_start');
            $table->dateTime('period_end');
            $table->string('status', 16)->default('pending'); // pending | generating | generated | sent | failed
            $table->boolean('is_test')->default(false);
            $table->json('summary')->nullable();
            $table->json('files')->nullable(); // [{format, path, bytes}]
            $table->dateTime('files_expire_at')->nullable();
            $table->text('error')->nullable();
            $table->dateTime('generated_at')->nullable();
            $table->timestamps();
            $table->unique(['report_schedule_id', 'period_start', 'is_test'], 'rr_unique_period');
        });

        Schema::table('notification_deliveries', function (Blueprint $table) {
            $table->foreignId('transport_profile_id')->nullable()->constrained('mail_transport_profiles')->nullOnDelete();
            $table->string('method', 16)->nullable();
            $table->foreignId('notification_incident_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('report_run_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('firewall_id')->nullable()->constrained()->nullOnDelete();
            $table->json('recipients')->nullable();
            $table->string('locale', 5)->nullable();
            $table->string('message_id', 255)->nullable();
            $table->string('external_request_id', 255)->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->dateTime('queued_at')->nullable();
            $table->dateTime('last_attempt_at')->nullable();
            $table->dateTime('next_attempt_at')->nullable();
            $table->longText('body_html')->nullable();
            $table->longText('body_text')->nullable();
            $table->dateTime('body_expires_at')->nullable();
            $table->json('resolution')->nullable();
            $table->boolean('is_test')->default(false);
            $table->index(['customer_id', 'created_at']);
        });

        Schema::create('notification_delivery_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('notification_delivery_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('attempt');
            $table->foreignId('transport_profile_id')->nullable()->constrained('mail_transport_profiles')->nullOnDelete();
            $table->string('method', 16)->nullable();
            $table->string('outcome', 16); // accepted | failed | retry | unknown
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('external_request_id', 255)->nullable();
            $table->string('message_id', 255)->nullable();
            $table->text('error')->nullable();
            $table->json('diagnostics')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->dateTime('started_at');
            $table->dateTime('finished_at')->nullable();
        });

        $this->convertChannels();

        Schema::dropIfExists('notification_channel_rule');
        Schema::table('notification_rules', function (Blueprint $table) {
            $table->dropConstrainedForeignId('escalation_channel_id');
        });
        Schema::table('notification_rules', function (Blueprint $table) {
            $table->dropColumn('escalation_after_seconds');
        });
        Schema::table('notification_deliveries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('notification_channel_id');
        });
        Schema::dropIfExists('notification_channels');
    }

    /**
     * notification_channels -> mail_transport_profiles / recipients / groups / assignments.
     */
    private function convertChannels(): void
    {
        $now = now();
        $defaultId = DB::table('mail_transport_profiles')->insertGetId([
            'customer_id' => null,
            'name' => 'Server mail settings (.env)',
            'description' => 'Created by the update: uses the MAIL_* settings of the server.',
            'method' => 'smtp',
            'config' => Crypt::encryptString((string) json_encode(['use_server_settings' => true])),
            'is_enabled' => true,
            'is_default' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        /** @var array<int, array{kind: string, id: int}> $map channel id => new target */
        $map = [];
        foreach (DB::table('notification_channels')->orderBy('id')->get() as $channel) {
            if ($channel->type === 'webhook') {
                $map[$channel->id] = ['kind' => 'webhook', 'id' => DB::table('mail_transport_profiles')->insertGetId([
                    'customer_id' => $channel->customer_id,
                    'name' => $channel->name,
                    'method' => 'webhook',
                    'config' => $channel->config, // same encrypted structure {url, secret}
                    'is_enabled' => $channel->is_enabled,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])];

                continue;
            }
            $config = json_decode(Crypt::decryptString($channel->config), true) ?: [];
            $groupId = DB::table('notification_recipient_groups')->insertGetId([
                'customer_id' => $channel->customer_id,
                'name' => $channel->name,
                'description' => 'Created by the update from e-mail channel "'.$channel->name.'".',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            foreach ((array) ($config['recipients'] ?? []) as $address) {
                if (! is_string($address) || ! filter_var($address, FILTER_VALIDATE_EMAIL)) {
                    continue;
                }
                $recipientId = DB::table('notification_recipients')->where('customer_id', $channel->customer_id)
                    ->where('email', strtolower($address))->value('id')
                    ?? DB::table('notification_recipients')->insertGetId([
                        'customer_id' => $channel->customer_id,
                        'name' => $address,
                        'email' => strtolower($address),
                        'locale' => (string) config('app.locale', 'de'),
                        'is_enabled' => (bool) $channel->is_enabled,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                DB::table('notification_recipient_group_members')->insertOrIgnore([
                    'notification_recipient_group_id' => $groupId,
                    'notification_recipient_id' => $recipientId,
                ]);
            }
            $map[$channel->id] = ['kind' => 'group', 'id' => $groupId];
        }

        foreach (DB::table('notification_channel_rule')->get() as $link) {
            $target = $map[$link->notification_channel_id] ?? null;
            if ($target === null) {
                continue;
            }
            if ($target['kind'] === 'webhook') {
                DB::table('notification_rule_webhooks')->insertOrIgnore([
                    'notification_rule_id' => $link->notification_rule_id,
                    'transport_profile_id' => $target['id'],
                ]);
            } else {
                DB::table('notification_recipient_assignments')->insert([
                    'assignable_type' => 'rule',
                    'assignable_id' => $link->notification_rule_id,
                    'step' => 0,
                    'field' => 'to',
                    'notification_recipient_group_id' => $target['id'],
                ]);
            }
        }

        foreach (DB::table('notification_rules')->whereNotNull('escalation_channel_id')->get() as $rule) {
            $target = $map[$rule->escalation_channel_id] ?? null;
            if ($target === null || ! $rule->escalation_after_seconds) {
                continue;
            }
            $step = ['after_seconds' => (int) $rule->escalation_after_seconds, 'webhook_profile_ids' => []];
            if ($target['kind'] === 'webhook') {
                $step['webhook_profile_ids'] = [$target['id']];
            } else {
                DB::table('notification_recipient_assignments')->insert([
                    'assignable_type' => 'rule',
                    'assignable_id' => $rule->id,
                    'step' => 1,
                    'field' => 'to',
                    'notification_recipient_group_id' => $target['id'],
                ]);
            }
            DB::table('notification_rules')->where('id', $rule->id)->update(['escalation_steps' => json_encode([$step])]);
        }

        foreach ($map as $channelId => $target) {
            DB::table('notification_deliveries')->where('notification_channel_id', $channelId)->update([
                'transport_profile_id' => $target['kind'] === 'webhook' ? $target['id'] : $defaultId,
                'method' => $target['kind'] === 'webhook' ? 'webhook' : 'smtp',
            ]);
        }
        DB::table('notification_deliveries')->where('status', 'sent')->update(['status' => 'accepted']);
        DB::table('notification_deliveries')->where('kind', 'test')->update(['is_test' => true]);
    }

    public function down(): void
    {
        // Forward-only (ADR-0009): restore the database backup taken before the update.
    }
};
