<?php

namespace Tests\Unit;

use App\Ingestion\Logs\Fingerprint;
use App\Ingestion\Processors\ConfigProcessor;
use App\Ingestion\StateMapper;
use App\OpnSense\Endpoint;
use App\OpnSense\ErrorClass;
use App\OpnSense\OpnSenseClient;
use App\OpnSense\ResponseValidator;
use App\Security\BlockedTargetException;
use App\Security\TargetGuard;
use App\Security\Totp;
use App\Support\Intervals;
use App\Support\IpUtils;
use Tests\TestCase;

class SupportTest extends TestCase
{
    public function test_fingerprint_matches_shared_vectors(): void
    {
        foreach ($this->fixture('synthetic/fingerprint-vectors.json')['cases'] as $case) {
            $this->assertSame($case['expected'], Fingerprint::compute($case['firewall_id'], $case['log_type'], $case['row'], $case['occurrence']));
        }
    }

    public function test_intervals(): void
    {
        $this->assertSame([[0, 10], [20, 30]], Intervals::union([[20, 30], [0, 5], [4, 10]]));
        $this->assertSame(20, Intervals::length([[0, 10], [5, 15], [20, 25]]));
        $this->assertSame([[5, 10]], Intervals::intersect([[0, 10]], [[5, 20]]));
        $this->assertSame([[0, 5], [8, 10]], Intervals::subtract([[0, 10]], [[5, 8]]));
        $this->assertSame([[2, 4]], Intervals::clip([[0, 4]], 2, 10));
    }

    public function test_totp_rfc6238_vectors(): void
    {
        $secret = Totp::base32Encode('12345678901234567890');
        $this->assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', $secret);
        $this->assertSame('287082', Totp::code($secret, 59));
        $this->assertSame('081804', Totp::code($secret, 1111111109));
        $this->assertSame('005924', Totp::code($secret, 1234567890));
        $this->assertTrue(Totp::verify($secret, '287082', 1, 59));
        $this->assertFalse(Totp::verify($secret, '000000', 1, 59));
        $this->assertSame('12345678901234567890', Totp::base32Decode($secret));
    }

    public function test_response_validator_with_real_fixtures(): void
    {
        $this->assertNull(ResponseValidator::validate(Endpoint::GatewayStatus, $this->fixture('real-26.7/logs-and-status/GatewayStatus.json')));
        $this->assertNull(ResponseValidator::validate(Endpoint::Routes, $this->fixture('real-26.7/logs-and-status/RoutingTable.json')));
        $this->assertNull(ResponseValidator::validate(Endpoint::GatewayLog, $this->fixture('real-26.7/logs-and-status/gateways_limit_10.json')));
        $this->assertNull(ResponseValidator::validate(Endpoint::SystemLog, $this->fixture('real-26.7/logs-and-status/system_limit_10.json')));
        $this->assertNull(ResponseValidator::validate(Endpoint::GatewayConfig, $this->fixture('real-26.7/configuration/GatewaySearch.json')));
        $this->assertNull(ResponseValidator::validate(Endpoint::RoutingSettings, $this->fixture('real-26.7/configuration/RoutingSettings.json')));
        $this->assertNull(ResponseValidator::validate(Endpoint::GroupConfig, $this->fixture('real-26.7/configuration/GatewayGroupSearch.json')));
    }

    public function test_response_validator_rejects_invalid_payloads(): void
    {
        $this->assertNotNull(ResponseValidator::validate(Endpoint::GatewayStatus, ['status' => 'ok']));
        $this->assertNotNull(ResponseValidator::validate(Endpoint::GatewayStatus, ['items' => 'x']));
        $this->assertStringStartsWith('api:', (string) ResponseValidator::validate(Endpoint::GatewayStatus, ['errorMessage' => 'Endpoint not found']));
        $this->assertNotNull(ResponseValidator::validate(Endpoint::GatewayLog, ['rows' => [['line' => 'x']]]));
        $this->assertNull(ResponseValidator::decode(''));
        $this->assertNull(ResponseValidator::decode('<html>'));
        // BOM, empty property names and unknown fields are tolerated.
        $decoded = ResponseValidator::decode("\xEF\xBB\xBF".'{"items":[{"name":"A","":"x","new_field":1}],"status":"ok"}');
        $this->assertNull(ResponseValidator::validate(Endpoint::GatewayStatus, (array) $decoded));
        $this->assertSame('x', $decoded['items'][0]['']);
    }

    public function test_error_classes(): void
    {
        $this->assertSame(ErrorClass::AUTH, ErrorClass::fromHttpStatus(401));
        $this->assertSame(ErrorClass::FORBIDDEN, ErrorClass::fromHttpStatus(403));
        $this->assertSame(ErrorClass::NOT_FOUND, ErrorClass::fromHttpStatus(404));
        $this->assertSame(ErrorClass::RATE_LIMITED, ErrorClass::fromHttpStatus(429));
        $this->assertSame(ErrorClass::SERVER, ErrorClass::fromHttpStatus(500));
        $this->assertSame(ErrorClass::REDIRECT, ErrorClass::fromHttpStatus(302));
        $this->assertNull(ErrorClass::fromHttpStatus(200));
        $this->assertSame(ErrorClass::TIMEOUT, OpnSenseClient::classifyTransport('cURL error 28: Operation timed out'));
        $this->assertSame(ErrorClass::TLS, OpnSenseClient::classifyTransport('cURL error 60: SSL certificate problem'));
        $this->assertSame(ErrorClass::NETWORK, OpnSenseClient::classifyTransport('cURL error 7: Failed to connect'));
        $this->assertStringNotContainsString('secret', OpnSenseClient::sanitize('failed for https://key:secret@10.0.0.1/api'));
    }

    public function test_target_guard(): void
    {
        $guard = new TargetGuard(fn (string $host) => match ($host) {
            'metadata.example' => ['169.254.169.254'],
            'fw.example' => ['10.1.2.3'],
            default => [],
        });

        $this->assertSame(['10.1.2.3'], $guard->check('https://fw.example:8443')['ips']);
        $this->assertSame('10.0.0.1', $guard->check('https://10.0.0.1')['host']);
        foreach (['https://metadata.example', 'https://169.254.169.254/latest', 'ftp://10.0.0.1', 'file:///etc/passwd',
            'https://127.0.0.1', 'https://[::1]', 'https://user:pw@10.0.0.1', 'https://unresolvable.example'] as $url) {
            try {
                $guard->check($url);
                $this->fail("not blocked: {$url}");
            } catch (BlockedTargetException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(BlockedTargetException::class);
        $guard->check('https://fw.example', allowPrivate: false);
    }

    public function test_ip_utils(): void
    {
        $this->assertTrue(IpUtils::inCidr('192.168.1.5', '192.168.0.0/16'));
        $this->assertFalse(IpUtils::inCidr('192.169.1.5', '192.168.0.0/16'));
        $this->assertTrue(IpUtils::inCidr('fe80::1', 'fe80::/10'));
        $this->assertSame('inet6', IpUtils::family('2001:db8::1'));
    }

    public function test_state_mapper(): void
    {
        $this->assertSame('online', StateMapper::fromStatus('none'));
        $this->assertSame('down', StateMapper::fromStatus('down'));
        $this->assertSame('down', StateMapper::fromStatus('force_down'));
        $this->assertSame('packet_loss', StateMapper::fromStatus('loss'));
        $this->assertSame('high_latency', StateMapper::fromStatus('delay'));
        $this->assertSame('degraded', StateMapper::fromStatus('delay+loss'));
        $this->assertSame('unknown', StateMapper::fromStatus('something-new'));
        $this->assertSame(3.1, StateMapper::number('3.1 ms'));
        $this->assertSame(10.0, StateMapper::number('10.0 %'));
        $this->assertNull(StateMapper::number('~'));
    }

    public function test_group_members_from_real_fixture(): void
    {
        $rows = collect($this->fixture('real-26.7/configuration/GatewayGroupSearch.json')['rows'])->keyBy('name');

        $this->assertSame([
            ['name' => 'WAN1_DHCP', 'tier' => 1, 'status' => 'Online'],
            ['name' => 'WAN3_DHCP', 'tier' => 2, 'status' => 'Online'],
            ['name' => 'WAN2_STATIC', 'tier' => 3, 'status' => 'Online'],
        ], ConfigProcessor::groupMembers($rows['GWG_PROD_FAILOVER_LTE']));
        $this->assertSame('WAN3_DHCP', ConfigProcessor::groupMembers($rows['GWG_MARQUIS'])[0]['name']);
        $this->assertSame('Disabled or inactive', ConfigProcessor::groupMembers($rows['WAN2_GWG'])[0]['status']);

        // Fallback to item fields with several members per tier.
        $members = ConfigProcessor::groupMembers(['item' => 'A,B', 'item2' => 'C', 'item3' => '']);
        $this->assertSame([['name' => 'A', 'tier' => 1, 'status' => null], ['name' => 'B', 'tier' => 1, 'status' => null], ['name' => 'C', 'tier' => 2, 'status' => null]], $members);
    }
}
