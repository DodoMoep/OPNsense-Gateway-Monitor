<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Firewall;
use App\Models\Gateway;
use App\Models\Site;
use App\Models\User;
use App\Services\EventRecorder;
use App\Support\Roles;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class TenancyAndApiTest extends TestCase
{
    private Firewall $ownFw;

    private Firewall $foreignFw;

    private User $viewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ownFw = $this->firewall();
        $this->foreignFw = $this->firewall();
        Gateway::factory()->create(['firewall_id' => $this->ownFw->id, 'name' => 'OWN_GW']);
        Gateway::factory()->create(['firewall_id' => $this->foreignFw->id, 'name' => 'FOREIGN_GW']);
        $this->viewer = $this->userWithRole(Roles::VIEWER, [$this->ownFw->customer_id]);
    }

    public function test_web_lists_only_show_own_tenant(): void
    {
        $this->actingAs($this->viewer)->get('/firewalls')->assertOk()->assertSee($this->ownFw->name)->assertDontSee($this->foreignFw->name);
        $this->actingAs($this->viewer)->get('/gateways')->assertOk()->assertSee('OWN_GW')->assertDontSee('FOREIGN_GW');
        $this->actingAs($this->viewer)->get('/firewalls/'.$this->foreignFw->id)->assertNotFound();
        $this->actingAs($this->viewer)->get('/gateways/'.Gateway::where('name', 'FOREIGN_GW')->value('id'))->assertNotFound();
    }

    public function test_viewer_cannot_modify(): void
    {
        $this->actingAs($this->viewer)->get('/firewalls/create')->assertForbidden();
        $this->actingAs($this->viewer)->delete('/firewalls/'.$this->ownFw->id)->assertForbidden();
        $this->actingAs($this->viewer)->post('/firewalls/'.$this->ownFw->id.'/test')->assertForbidden();
    }

    public function test_site_scoped_user_sees_only_that_site(): void
    {
        $otherSiteFw = Firewall::factory()->create(['customer_id' => $this->ownFw->customer_id, 'site_id' => Site::factory()->create(['customer_id' => $this->ownFw->customer_id])->id]);
        $siteUser = $this->userWithRole(Roles::CUSTOMER_VIEWER, [], [$this->ownFw->site_id]);

        $this->actingAs($siteUser)->get('/firewalls')->assertOk()->assertSee($this->ownFw->name)->assertDontSee($otherSiteFw->name);
    }

    public function test_admin_cannot_create_firewall_for_foreign_customer(): void
    {
        $admin = $this->userWithRole(Roles::ADMIN, [$this->ownFw->customer_id]);
        $this->actingAs($admin)->post('/firewalls', [
            'site_id' => $this->foreignFw->site_id, 'name' => 'x', 'base_url' => 'https://10.0.0.1', 'api_key' => 'k', 'api_secret' => 's',
            'monitoring_mode' => 'direct', 'timeout_seconds' => 10,
        ])->assertForbidden();

        $this->actingAs($admin)->post('/firewalls', [
            'site_id' => $this->ownFw->site_id, 'name' => 'metadata', 'base_url' => 'https://169.254.169.254', 'api_key' => 'k', 'api_secret' => 's',
            'monitoring_mode' => 'direct', 'timeout_seconds' => 10,
        ])->assertSessionHasErrors('base_url');
    }

    public function test_api_requires_token_and_enforces_tenancy_without_secrets(): void
    {
        $this->getJson('/api/v1/firewalls')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');

        $token = $this->viewer->createToken('zabbix', ['read'])->plainTextToken;
        $response = $this->withToken($token)->getJson('/api/v1/firewalls')->assertOk();
        $this->assertSame([$this->ownFw->id], array_column($response->json('data'), 'id'));
        $this->assertStringNotContainsString('test-secret', $response->getContent());
        $this->assertStringNotContainsString('api_key', $response->getContent());

        $this->withToken($token)->getJson('/api/v1/firewalls/'.$this->foreignFw->id.'/status')->assertNotFound()->assertJsonPath('error.code', 'not_found');
        $this->withToken($token)->getJson('/api/v1/firewalls/'.$this->ownFw->id.'/gateways')->assertOk()->assertJsonPath('data.0.name', 'OWN_GW');
        $this->withToken($token)->getJson('/api/v1/firewalls/'.$this->ownFw->id.'/default-gateways')->assertOk();
        $this->withToken($token)->getJson('/api/v1/firewalls/'.$this->ownFw->id.'/gateway-groups')->assertOk();

        $gw = Gateway::where('name', 'OWN_GW')->first();
        foreach (['status', 'measurements', 'outages', 'statistics'] as $path) {
            $this->withToken($token)->getJson("/api/v1/gateways/{$gw->id}/{$path}")->assertOk();
        }
        foreach (['customers', 'sites', 'events', 'failover-events', 'collectors', 'system/summary'] as $path) {
            $this->withToken($token)->getJson("/api/v1/{$path}")->assertOk();
        }
        $this->withToken($token)->getJson('/api/v1/gateways/'.$gw->id.'/statistics?from=2026-01-02&to=2026-01-01')->assertStatus(422);
    }

    public function test_api_token_without_ability_is_rejected(): void
    {
        $token = $this->viewer->createToken('no-read', ['something-else'])->plainTextToken;
        $this->withToken($token)->getJson('/api/v1/firewalls')->assertForbidden();
    }

    public function test_api_events_pagination_and_filters(): void
    {
        $recorder = app(EventRecorder::class);
        foreach (range(1, 5) as $i) {
            $recorder->record(Event::CONFIGURATION_CHANGED, CarbonImmutable::now()->subMinutes($i), 'info', 'confirmed', "own {$i}", "own-{$i}", firewall: $this->ownFw);
            $recorder->record(Event::CONFIGURATION_CHANGED, CarbonImmutable::now()->subMinutes($i), 'info', 'confirmed', "foreign {$i}", "foreign-{$i}", firewall: $this->foreignFw);
        }
        $token = $this->viewer->createToken('t', ['read'])->plainTextToken;
        $page = $this->withToken($token)->getJson('/api/v1/events?per_page=2&type=configuration_changed')->assertOk();
        $this->assertSame(5, $page->json('meta.total'));
        $this->assertCount(2, $page->json('data'));
        $this->assertStringStartsWith('own', $page->json('data.0.summary'));
    }

    public function test_inactive_user_cannot_use_api_or_web(): void
    {
        $token = $this->viewer->createToken('t', ['read'])->plainTextToken;
        $this->viewer->update(['is_active' => false]);
        $this->withToken($token)->getJson('/api/v1/firewalls')->assertForbidden();
        $this->actingAs($this->viewer->fresh())->get('/')->assertRedirect('/login');
    }

    public function test_public_health_endpoints_reveal_no_details(): void
    {
        $this->get('/health/live')->assertOk()->assertExactJson(['status' => 'ok']);
        $this->get('/health/ready')->assertOk()->assertExactJson(['status' => 'ok']);
        $this->getJson('/api/v1/health')->assertOk()->assertExactJson(['status' => 'ok']);
    }
}
