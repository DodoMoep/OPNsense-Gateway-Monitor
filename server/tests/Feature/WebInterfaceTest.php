<?php

namespace Tests\Feature;

use App\Http\Controllers\Web\FirewallController;
use App\Ingestion\IngestionService;
use App\Models\AuditLog;
use App\Models\Collector;
use App\Models\ConfigurationWarning;
use App\Models\Customer;
use App\Models\Event;
use App\Models\FailoverEpisode;
use App\Models\Firewall;
use App\Models\Gateway;
use App\Models\GatewayGroup;
use App\Models\NotificationDelivery;
use App\Models\NotificationRecipient;
use App\Models\NotificationRecipientGroup;
use App\Models\NotificationRule;
use App\Models\Setting;
use App\Models\Site;
use App\Models\TransportProfile;
use App\Models\User;
use App\Security\Totp;
use App\Services\Collectors\CollectorTokens;
use App\Support\Roles;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Every page renders with realistic data (from real fixtures) in German and English, every form
 * action used by buttons exists and works.
 */
class WebInterfaceTest extends TestCase
{
    private User $admin;

    private Firewall $fw;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-09T09:00:00Z'));
        $this->admin = $this->superAdmin();
        $this->fw = $this->firewall();
        $ingestion = app(IngestionService::class);
        $ingestion->ingest($this->fw, [
            $this->record($this->fw, 'gateway_config', $this->fixture('real-26.7/configuration/GatewaySearch.json'), '2026-12-09T08:54:42Z'),
            $this->record($this->fw, 'group_config', $this->fixture('real-26.7/configuration/GatewayGroupSearch.json'), '2026-12-09T08:54:43Z'),
            $this->record($this->fw, 'gateway_status', $this->fixture('real-26.7/logs-and-status/GatewayStatus.json'), '2026-12-09T08:49:40Z'),
            $this->record($this->fw, 'routes', $this->fixture('real-26.7/logs-and-status/RoutingTable.json'), '2026-12-09T08:49:41Z'),
            $this->record($this->fw, 'log_rows', $this->logPayload('system', 'ROUTING:', $this->fixture('real-26.7/logs-and-status/system_filter_1.json')['rows']), '2026-12-09T08:50:00Z'),
            $this->record($this->fw, 'log_rows', $this->logPayload('gateways', 'ALERT', $this->fixture('real-26.7/logs-and-status/gateways_filter_1.json')['rows']), '2026-12-09T08:50:00Z'),
        ], 'direct', historical: true);
        $this->collectorFor($this->firewall(['site_id' => $this->fw->site_id, 'customer_id' => $this->fw->customer_id]));
    }

    public function test_all_pages_render_in_both_languages(): void
    {
        $gateway = Gateway::query()->where('name', 'WAN1_DHCP')->first();
        $group = GatewayGroup::query()->where('name', 'WAN2_GWG')->first();
        $episode = FailoverEpisode::query()->first();
        $event = Event::query()->first();
        $collector = Collector::query()->first();

        $pages = [
            '/', '/customers', '/customers/create', '/customers/'.$this->fw->customer_id, '/customers/'.$this->fw->customer_id.'/edit',
            '/sites', '/sites/create', '/sites/'.$this->fw->site_id, '/sites/'.$this->fw->site_id.'/edit',
            '/firewalls', '/firewalls/create', '/firewalls/'.$this->fw->id.'/edit',
            '/gateways', '/gateways/'.$gateway->id, '/gateways/'.$gateway->id.'?range=7d',
            '/groups', '/groups/'.$group->id, '/failover', '/failover?status=open', '/failover/'.$episode->id,
            '/outages', '/events', '/events/'.$event->id, '/statistics', '/statistics?range=custom&from=2026-12-08T00:00&to=2026-12-09T00:00',
            '/collectors', '/collectors/create', '/collectors/'.$collector->id, '/collectors/'.$collector->id.'/edit',
            '/warnings', '/warnings?resolved=1', '/notifications', '/maintenance', '/users', '/users/create',
            '/notifications/rules', '/notifications/rules/create', '/notifications/recipients', '/notifications/profiles',
            '/notifications/profiles/create', '/notifications/templates', '/notifications/templates/edit?key=incident_resolved&locale=de',
            '/notifications/templates/edit?key=report&locale=en', '/notifications/reports', '/notifications/reports/create',
            '/notifications/deliveries', '/notifications/deliveries?status=failed&q=x',
            '/profile', '/settings', '/system', '/audit',
        ];
        foreach (FirewallController::TABS as $tab) {
            $pages[] = '/firewalls/'.$this->fw->id.'?tab='.$tab;
        }

        foreach (['de', 'en'] as $locale) {
            $this->admin->update(['locale' => $locale]);
            foreach ($pages as $page) {
                $response = $this->actingAs($this->admin->fresh())->get($page);
                $this->assertSame(200, $response->status(), "{$page} ({$locale}): ".substr(strip_tags($response->getContent()), 0, 300));
                $this->assertStringNotContainsString('state.', strip_tags($response->getContent()), "untranslated state key on {$page}");
            }
        }
        $this->actingAs($this->admin)->get('/')->assertSee('WAN1_DHCP');
        $this->actingAs($this->admin)->get('/gateways/'.$gateway->id.'/chart?range=24h')->assertOk()->assertJsonStructure(['bucket_seconds', 'points']);
        $this->actingAs($this->admin)->get('/statistics/export?range=24h')->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
    }

    public function test_crud_forms_work(): void
    {
        $this->actingAs($this->admin)->post('/customers', [
            'name' => 'ACME', 'customer_number' => 'K-1', 'status' => 'active', 'timezone' => 'Europe/Berlin',
        ])->assertRedirect();
        $customerId = Customer::where('customer_number', 'K-1')->value('id');
        $this->actingAs($this->admin)->post('/sites', ['customer_id' => $customerId, 'name' => 'HQ', 'code' => 'HQ', 'status' => 'active'])->assertRedirect();
        $siteId = Site::where('code', 'HQ')->value('id');

        $this->actingAs($this->admin)->post('/collectors', [
            'site_id' => $siteId, 'name' => 'col-hq', 'buffer_days' => 30, 'buffer_max_mb' => 1024, 'batch_size' => 500, 'sync_parallelism' => 1, 'heartbeat_interval' => 30,
        ])->assertRedirect()->assertSessionHas('registration_token');
        $collector = Collector::where('name', 'col-hq')->first();
        $this->actingAs($this->admin)->get('/collectors/'.$collector->id)->assertOk();

        $this->actingAs($this->admin)->post('/firewalls', [
            'site_id' => $siteId, 'name' => 'fw-hq', 'base_url' => 'https://10.1.1.1', 'api_key' => 'key', 'api_secret' => 'secret',
            'monitoring_mode' => 'collector', 'collector_id' => $collector->id, 'timeout_seconds' => 10, 'verify_tls' => 1, 'is_enabled' => 1,
            'intervals' => ['gateway_status' => 60],
        ])->assertRedirect();
        $fw = Firewall::where('name', 'fw-hq')->first();
        $this->assertSame('secret', $fw->api_secret);
        $this->assertNotSame('secret', DB::table('firewalls')->where('id', $fw->id)->value('api_secret'), 'stored encrypted');
        $this->assertSame(60, $fw->interval('gateway_status'));

        // Editing without credentials keeps them.
        $this->actingAs($this->admin)->put('/firewalls/'.$fw->id, [
            'site_id' => $siteId, 'name' => 'fw-hq2', 'base_url' => 'https://10.1.1.1', 'monitoring_mode' => 'direct', 'timeout_seconds' => 10,
        ])->assertRedirect();
        $this->assertSame('secret', $fw->fresh()->api_secret);
        $this->assertTrue($fw->fresh()->verify_tls, 'TLS verification stays on without explicit insecure flag');

        $this->actingAs($this->admin)->post('/collectors/'.$collector->id.'/rotate')->assertRedirect();
        $this->actingAs($this->admin)->post('/collectors/'.$collector->id.'/toggle')->assertRedirect();
        $this->actingAs($this->admin)->post('/collectors/'.$collector->id.'/revoke')->assertRedirect();
        $this->assertSame('revoked', $collector->fresh()->status);

        // Notification administration: recipient, group, profile, rule, test message, delivery log.
        $this->actingAs($this->admin)->post('/notifications/recipients', ['name' => 'NOC', 'email' => 'NOC@example.com', 'customer_id' => $customerId, 'locale' => 'de', 'is_enabled' => 1])
            ->assertRedirect()->assertSessionHasNoErrors();
        $recipient = NotificationRecipient::query()->sole();
        $this->assertSame('noc@example.com', $recipient->email);
        $this->actingAs($this->admin)->post('/notifications/groups', ['name' => 'Bereitschaft', 'customer_id' => $customerId, 'members' => [$recipient->id]])
            ->assertRedirect()->assertSessionHasNoErrors();
        $group = NotificationRecipientGroup::query()->sole();
        $this->assertSame([$recipient->id], $group->members()->pluck('notification_recipients.id')->all());
        $this->actingAs($this->admin)->post('/notifications/profiles', [
            'name' => 'Relay', 'method' => 'smtp', 'customer_id' => $customerId, 'is_enabled' => 1,
            'smtp' => ['use_server_settings' => 1, 'encryption' => 'starttls', 'port' => 587, 'verify_peer' => 1],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $profile = TransportProfile::query()->where('name', 'Relay')->sole();
        $this->actingAs($this->admin)->post('/notifications/profiles', [
            'name' => 'evil', 'method' => 'webhook', 'customer_id' => $customerId, 'webhook' => ['url' => 'http://169.254.169.254/x'],
        ])->assertSessionHasErrors('webhook.url');
        $this->actingAs($this->admin)->post('/notifications/rules', [
            'name' => 'down', 'customer_id' => $customerId, 'event_types' => ['gateway_down'], 'min_severity' => 'warning',
            'min_duration_seconds' => 60, 'repeat_interval_minutes' => 0, 'transport_profile_id' => $profile->id,
            'recipients' => [0 => ['to' => ['g:'.$group->id], 'cc' => [], 'bcc' => []]], 'notify_recovery' => 1, 'is_enabled' => 1,
            'correlation_enabled' => 1, 'respect_maintenance' => 1,
            'windows' => [['days' => [1, 2, 3, 4, 5], 'from' => '07:00', 'to' => '19:00']], 'window_timezone' => 'Europe/Berlin',
            'steps' => [['after_minutes' => 30]],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $rule = NotificationRule::query()->where('name', 'down')->sole();
        $this->assertSame(['timezone' => 'Europe/Berlin', 'windows' => [['days' => [1, 2, 3, 4, 5], 'from' => '07:00', 'to' => '19:00']]], $rule->time_windows);
        $this->assertSame([['after_seconds' => 1800, 'webhook_profile_ids' => []]], $rule->escalation_steps);
        $this->get('/notifications/rules/'.$rule->id.'/edit')->assertOk();
        $this->get('/notifications/profiles/'.$profile->id.'/edit')->assertOk()->assertDontSee('use_server_settings":true');
        $this->actingAs($this->admin)->post('/notifications/profiles/'.$profile->id.'/test', ['address' => 'noc@example.com', 'mode' => 'send', 'locale' => 'de'])
            ->assertRedirect()->assertSessionHas('test_result', fn ($r) => $r['ok'] === true && $r['status'] === 'accepted');
        $delivery = NotificationDelivery::query()->where('is_test', true)->latest('id')->first();
        $this->get('/notifications/deliveries/'.$delivery->id)->assertOk()->assertSee('noc@example.com');
        $this->get('/notifications/deliveries/export')->assertOk();
        $this->post('/notifications/templates/preview', [
            'key' => 'incident_opened', 'locale' => 'de', 'subject' => '[{{subject_tag}}] {{scope_label}} – {{incident.headline}}',
            'body_html' => '<p onclick="x()">{{incident.headline}}</p><script>alert(1)</script>', 'body_text' => '{{incident.headline}}',
        ])->assertOk()->assertJsonPath('subject', '[KRITISCH] RGT – Mehrere WAN-Ausfälle, Failover auf WAN2 LTE')
            ->assertJsonMissingPath('error');

        $this->actingAs($this->admin)->post('/maintenance', [
            'customer_id' => $customerId, 'title' => 'Wartung', 'starts_at' => '2026-12-10T10:00', 'ends_at' => '2026-12-10T12:00',
            'suppress_notifications' => 1, 'exclude_from_sla' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->post('/users', [
            'name' => 'Op', 'email' => 'op@example.com', 'password' => 'Very-Secret-123', 'password_confirmation' => 'Very-Secret-123',
            'role' => Roles::OPERATOR, 'locale' => 'en', 'scopes' => ['c:'.$customerId], 'is_active' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue(User::where('email', 'op@example.com')->first()->hasRole(Roles::OPERATOR));

        $warning = ConfigurationWarning::first();
        $this->actingAs($this->admin)->post('/warnings/'.$warning->id.'/acknowledge')->assertRedirect();
        $this->actingAs($this->admin)->post('/firewalls/'.$this->fw->id.'/rebuild', ['from' => '2026-12-09T00:00'])->assertRedirect();
        $this->actingAs($this->admin)->put('/settings', ['ogm__retention__raw_logs_days' => 120])->assertRedirect();
        $this->assertSame(120, Setting::read('ogm.retention.raw_logs_days'));
        $this->assertGreaterThan(5, AuditLog::count());
    }

    public function test_admin_cannot_escalate_roles(): void
    {
        $admin = $this->userWithRole(Roles::ADMIN, [$this->fw->customer_id]);
        $this->actingAs($admin)->post('/users', [
            'name' => 'x', 'email' => 'x@example.com', 'role' => Roles::SUPER_ADMIN, 'locale' => 'de', 'scopes' => ['c:'.$this->fw->customer_id],
        ])->assertSessionHasErrors('role');
    }

    public function test_login_two_factor_and_rate_limit(): void
    {
        $user = User::factory()->create(['email' => 'u@example.com']);
        $user->assignRole(Roles::VIEWER);

        $this->post('/login', ['email' => 'u@example.com', 'password' => 'Password-1234'])->assertRedirect('/');
        $this->post('/logout');

        $secret = Totp::generateSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now(), 'two_factor_recovery_codes' => ['aaaa-bbbb']])->save();
        $this->post('/login', ['email' => 'u@example.com', 'password' => 'Password-1234'])->assertRedirect('/two-factor');
        $this->get('/')->assertRedirect('/two-factor');
        $this->post('/two-factor', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->post('/two-factor', ['code' => Totp::code($secret)])->assertRedirect('/');
        $this->get('/')->assertOk();
        $this->post('/logout');

        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => 'u@example.com', 'password' => 'wrong']);
        }
        $this->post('/login', ['email' => 'u@example.com', 'password' => 'Password-1234'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_registration_is_disabled_and_reset_does_not_enumerate(): void
    {
        $this->get('/register')->assertNotFound();
        $this->post('/forgot-password', ['email' => 'nobody@example.com'])->assertSessionHas('status');
    }

    public function test_collector_compose_snippet_contains_token_once(): void
    {
        $collector = Collector::first();
        $response = $this->actingAs($this->admin)->post('/collectors/'.$collector->id.'/registration-token');
        $token = session('registration_token');
        $this->assertStringStartsWith('ogmc_reg_', $token);
        $this->actingAs($this->admin)->get('/collectors/'.$collector->id)->assertSee($token)->assertSee('SERVER_URL');
        $this->actingAs($this->admin)->get('/collectors/'.$collector->id)->assertDontSee($token);
        $this->assertNotNull(app(CollectorTokens::class)->find($token, CollectorTokens::TYPE_REGISTRATION));
    }
}
