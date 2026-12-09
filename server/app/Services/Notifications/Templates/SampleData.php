<?php

namespace App\Services\Notifications\Templates;

use App\Services\Notifications\Format;
use Carbon\CarbonImmutable;

/**
 * Synthetic example data for template previews and test messages (multi-stage WAN outage
 * with failover to LTE). Always marked as test data.
 */
final class SampleData
{
    /**
     * @return array<string, mixed>
     */
    public static function build(string $key, Format $f): array
    {
        $de = $f->locale === 'de';
        $start = CarbonImmutable::parse('2026-12-09 09:15:32', 'UTC');
        $end = CarbonImmutable::parse('2026-12-09 09:48:15', 'UTC');
        $resolved = $key === 'incident_resolved';
        $events = [
            ['time' => $f->dateTime($start), 'type' => 'gateway_down', 'type_label' => $de ? 'Gateway ausgefallen' : 'Gateway down', 'summary' => 'WAN1_DHCP down (dpinger)'],
            ['time' => $f->dateTime($start->addSeconds(4)), 'type' => 'failover', 'type_label' => 'Failover', 'summary' => 'RGT-FW01: failover WAN1_DHCP -> WAN3_PPPOE'],
            ['time' => $f->dateTime($start->addSeconds(95)), 'type' => 'gateway_down', 'type_label' => $de ? 'Gateway ausgefallen' : 'Gateway down', 'summary' => 'WAN3_PPPOE down (dpinger)'],
            ['time' => $f->dateTime($start->addSeconds(99)), 'type' => 'failover', 'type_label' => 'Failover', 'summary' => 'RGT-FW01: failover WAN3_PPPOE -> WAN2_LTE'],
        ];
        $gateways = [
            ['name' => 'WAN1_DHCP', 'label' => 'WAN1 FRITZ!Box', 'status' => 'down', 'status_label' => $resolved ? 'Online' : ($de ? 'Ausgefallen' : 'Down'), 'latency' => $f->unknown(), 'packet_loss' => '100 %',
                'outage_started_at' => $f->dateTime($start), 'outage_ended_at' => $resolved ? $f->dateTime($end) : '', 'outage_duration' => $resolved ? $f->duration(1963) : ''],
            ['name' => 'WAN3_PPPOE', 'label' => $de ? 'WAN3 öffentliche IPv4' : 'WAN3 public IPv4', 'status' => 'down', 'status_label' => $resolved ? 'Online' : ($de ? 'Ausgefallen' : 'Down'), 'latency' => $f->unknown(), 'packet_loss' => '100 %',
                'outage_started_at' => $f->dateTime($start->addSeconds(95)), 'outage_ended_at' => $resolved ? $f->dateTime($end->subSeconds(120)) : '', 'outage_duration' => $resolved ? $f->duration(1748) : ''],
            ['name' => 'WAN2_LTE', 'label' => 'WAN2 LTE', 'status' => 'online', 'status_label' => 'Online', 'latency' => $f->number(48.3, 1, ' ms'), 'packet_loss' => $f->number(0.0, 1, ' %'),
                'outage_started_at' => '', 'outage_ended_at' => '', 'outage_duration' => ''],
        ];
        $base = [
            'scope_label' => 'RGT',
            'customer' => ['name' => 'RGT Example GmbH'],
            'site' => ['name' => $de ? 'Hauptsitz' : 'Head office', 'code' => 'RGT'],
            'firewall' => ['name' => 'RGT-FW01'],
            'collector' => ['name' => 'RGT-COL01', 'last_seen' => $f->dateTime($end)],
            'incident' => [
                'headline' => $resolved
                    ? ($de ? 'Internetanbindungen wieder verfügbar' : 'Internet connections available again')
                    : ($de ? 'Mehrere WAN-Ausfälle, Failover auf WAN2 LTE' : 'Multiple WAN outages, failover to WAN2 LTE'),
                'title' => 'WAN1_DHCP down',
                'status_label' => $resolved ? ($de ? 'Geschlossen' : 'Closed') : ($de ? 'Offen' : 'Open'),
                'severity_label' => $de ? 'Kritisch' : 'Critical',
                'started_at' => $f->dateTime($start),
                'ended_at' => $resolved ? $f->dateTime($end) : '',
                'duration' => $f->duration($resolved ? 1963 : 754),
                'is_historical' => false,
                'events_count' => count($events),
                'url' => url('/notifications'),
                'reference' => 'test0000',
            ],
            'subject_tag' => match ($key) {
                'incident_resolved' => $de ? 'ENTWARNUNG' : 'ALL CLEAR',
                'incident_updated' => 'UPDATE',
                'incident_repeat' => $de ? 'ERINNERUNG' : 'REMINDER',
                'incident_escalated' => $de ? 'ESKALATION' : 'ESCALATION',
                'offline_review' => $de ? 'RÜCKBLICK' : 'REVIEW',
                'report' => $de ? 'MONATSBERICHT' : 'MONTHLY REPORT',
                default => $de ? 'KRITISCH' : 'CRITICAL',
            },
            'intro' => '',
            'accent' => $resolved ? '#198754' : '#dc3545',
            'events' => $events,
            'event' => ['type' => 'gateway_down', 'type_label' => $events[0]['type_label'], 'severity' => 'critical', 'severity_label' => $de ? 'Kritisch' : 'Critical',
                'summary' => $events[0]['summary'], 'started_at' => $events[0]['time'], 'ended_at' => $resolved ? $f->dateTime($end) : '', 'duration' => $f->duration(1963)],
            'gateways' => $gateways,
            'gateway' => ['name' => 'WAN1_DHCP', 'label' => 'WAN1 FRITZ!Box', 'status' => $gateways[0]['status_label'], 'latency' => $f->unknown(), 'packet_loss' => '100 %'],
            'affected_gateways' => 'WAN1 FRITZ!Box, '.($de ? 'WAN3 öffentliche IPv4' : 'WAN3 public IPv4'),
            'default_route' => ['current' => $resolved ? 'WAN1 FRITZ!Box' : 'WAN2 LTE', 'confirmed' => true],
            'failover' => [
                'detected' => true, 'previous_gateway' => 'WAN1 FRITZ!Box', 'current_gateway' => 'WAN2 LTE', 'multi_stage' => true,
                'failback_detected' => $resolved, 'replacement_gateway' => 'WAN2 LTE', 'replacement_duration' => $resolved ? $f->duration(1857) : '',
            ],
            'replacement_routes' => $resolved ? [
                ['gateway' => $de ? 'WAN3 öffentliche IPv4' : 'WAN3 public IPv4', 'from' => $f->dateTime($start->addSeconds(4)), 'to' => $f->dateTime($start->addSeconds(99)), 'duration' => $f->duration(95)],
                ['gateway' => 'WAN2 LTE', 'from' => $f->dateTime($start->addSeconds(99)), 'to' => $f->dateTime($end), 'duration' => $f->duration(1864)],
            ] : [],
            'escalation' => ['step' => $key === 'incident_escalated' ? 1 : ''],
            'test' => ['profile' => $de ? 'Beispielprofil' : 'Example profile', 'method' => 'smtp', 'sent_at' => $f->dateTime(CarbonImmutable::now('UTC'))],
        ];

        if ($key === 'offline_review') {
            $base['offline'] = [
                'started_at' => $f->dateTime($start->subSeconds(30)), 'ended_at' => $f->dateTime($end), 'duration' => $f->duration(1993),
                'events_count' => 7, 'measurements_count' => 1184, 'outages_count' => 3, 'failovers_count' => 2,
                'incomplete' => false, 'incomplete_reason' => '', 'sync_status' => $de ? 'abgeschlossen' : 'completed',
                'chronology' => array_merge($events, [
                    ['time' => $f->dateTime($start->addSeconds(600)), 'type_label' => $de ? 'Gateway ausgefallen' : 'Gateway down', 'summary' => 'WAN2_LTE down (dpinger)'],
                    ['time' => $f->dateTime($start->addSeconds(1500)), 'type_label' => $de ? 'Gateway wiederhergestellt' : 'Gateway recovered', 'summary' => 'WAN1_DHCP online'],
                    ['time' => $f->dateTime($end), 'type_label' => 'Collector online', 'summary' => $de ? 'Verbindung wiederhergestellt' : 'Connection restored'],
                ]),
                'gaps' => [['from' => $f->dateTime($start->addSeconds(610)), 'to' => $f->dateTime($start->addSeconds(700)), 'duration' => $f->duration(90), 'reason' => 'buffer_limit']],
            ];
        }
        if ($key === 'report') {
            $base['report'] = [
                'title' => $de ? 'Gateway-Verfügbarkeit November 2026' : 'Gateway availability November 2026',
                'period_label' => $de ? '01.11.2026 00:00:00 – 01.12.2026 00:00:00' : '2026-11-01 00:00:00 – 2026-12-01 00:00:00',
                'inventory' => ['sites' => 1, 'firewalls' => 1, 'gateways' => 3],
                'gateways' => [
                    ['label' => 'WAN1 FRITZ!Box', 'availability' => $f->percent(99.871, 3), 'outages' => '2', 'downtime' => $f->duration(3341), 'avg_outage' => $f->duration(1670), 'max_outage' => $f->duration(1963), 'latency' => $f->number(12.4, 1, ' ms'), 'loss' => $f->number(0.08, 2, ' %'), 'coverage' => $f->percent(99.2)],
                    ['label' => 'WAN2 LTE', 'availability' => $f->percent(99.993, 3), 'outages' => '1', 'downtime' => $f->duration(180), 'avg_outage' => $f->duration(180), 'max_outage' => $f->duration(180), 'latency' => $f->number(47.9, 1, ' ms'), 'loss' => $f->number(0.4, 2, ' %'), 'coverage' => $f->percent(99.2)],
                ],
                'maintenance' => $f->duration(3600), 'unknown' => $f->duration(20736),
                'failover' => ['failovers' => '3', 'failbacks' => '3', 'replacement' => $f->duration(3410)],
                'reachability' => [['name' => 'Firewall RGT-FW01', 'availability' => $f->percent(99.95, 3), 'outages' => '1']],
                'gaps' => ['count' => '1', 'duration' => $f->duration(90)],
                'warnings' => '1',
                'timeline' => [['from' => $f->dateTime($start), 'to' => $f->dateTime($end), 'duration' => $f->duration(1963), 'gateway' => 'WAN1_DHCP']],
                'attachments' => 'report.pdf, report.csv',
            ];
        }

        return $base;
    }
}
