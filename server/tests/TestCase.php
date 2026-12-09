<?php

namespace Tests;

use App\Ingestion\Logs\LogPager;
use App\Models\Collector;
use App\Models\Customer;
use App\Models\Firewall;
use App\Models\Site;
use App\Models\User;
use App\Models\UserScope;
use App\Security\TargetGuard;
use App\Support\Roles;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Str;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);
        // Never resolve DNS in tests: hostnames map to a documentation address.
        $this->app->instance(TargetGuard::class, new TargetGuard(fn (string $host) => ['192.0.2.10']));
    }

    /**
     * Real (anonymized) OPNsense 26.7 fixture.
     *
     * @return array<mixed>
     */
    protected function fixture(string $relative): array
    {
        $path = dirname(base_path()).'/test-fixtures/opnsense/'.$relative;
        $this->assertFileExists($path, 'fixture missing: '.$relative);

        return json_decode(ltrim((string) file_get_contents($path), "\xEF\xBB\xBF"), true, 512, JSON_THROW_ON_ERROR);
    }

    protected function fixtureRaw(string $relative): string
    {
        return (string) file_get_contents(dirname(base_path()).'/test-fixtures/opnsense/'.$relative);
    }

    /**
     * @param  list<int>  $customerIds
     * @param  list<int>  $siteIds
     */
    protected function userWithRole(string $role, array $customerIds = [], array $siteIds = []): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);
        foreach ($customerIds as $id) {
            UserScope::create(['user_id' => $user->id, 'customer_id' => $id]);
        }
        foreach ($siteIds as $id) {
            UserScope::create(['user_id' => $user->id, 'customer_id' => Site::findOrFail($id)->customer_id, 'site_id' => $id]);
        }

        return $user->fresh();
    }

    protected function superAdmin(): User
    {
        return $this->userWithRole(Roles::SUPER_ADMIN);
    }

    protected function firewall(array $attributes = []): Firewall
    {
        return Firewall::factory()->create($attributes + ['timezone' => 'Europe/Berlin']);
    }

    protected function collectorFor(Firewall $firewall): Collector
    {
        $collector = Collector::factory()->active()->create([
            'site_id' => $firewall->site_id,
            'customer_id' => $firewall->customer_id,
        ]);
        $firewall->update(['monitoring_mode' => Firewall::MODE_COLLECTOR, 'collector_id' => $collector->id]);

        return $collector;
    }

    /**
     * Observation record envelope (ADR-0002).
     *
     * @param  array<mixed>|null  $payload
     * @return array<string,mixed>
     */
    protected function record(Firewall $firewall, string $kind, ?array $payload, string $observedAt, array $extra = []): array
    {
        return array_merge([
            'record_id' => (string) Str::uuid(),
            'firewall_id' => $firewall->id,
            'kind' => $kind,
            'observed_at' => $observedAt,
            'payload' => $payload,
        ], $extra);
    }

    /**
     * Log rows payload as produced by the pager.
     *
     * @param  list<array<string,mixed>>  $rows  newest first
     * @return array<string,mixed>
     */
    protected function logPayload(string $type, string $phrase, array $rows): array
    {
        $rows = LogPager::withOccurrences($rows);

        return ['log_type' => $type, 'search_phrase' => $phrase, 'rows' => $rows, 'window' => ['complete' => true, 'newest' => $rows[0]['timestamp'] ?? null]];
    }

    /**
     * Synthetic log row (clearly synthetic: process "synthetic-test").
     *
     * @return array<string,mixed>
     */
    protected function row(string $timestamp, string $line, string $process = 'dpinger', string $pid = '100'): array
    {
        return ['timestamp' => $timestamp, 'facility' => 1, 'severity' => 'Notice', 'process_name' => $process, 'pid' => $pid, 'line' => ' '.$line];
    }

    protected function newCustomerWithSite(): Site
    {
        return Site::factory()->for(Customer::factory())->create();
    }
}
