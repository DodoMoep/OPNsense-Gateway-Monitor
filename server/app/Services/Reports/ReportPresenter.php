<?php

namespace App\Services\Reports;

use App\Models\NotificationDelivery;
use App\Models\ReportRun;
use App\Services\Notifications\Format;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

/**
 * Formats report metrics for templates (report.* placeholders) and loads attachments.
 */
class ReportPresenter
{
    public const DISK = 'local';

    /**
     * @return array<string, mixed>
     */
    public function data(NotificationDelivery $delivery, Format $f): array
    {
        $run = $delivery->reportRun;

        return $run === null ? [] : $this->forRun($run, $f);
    }

    /**
     * @return array<string, mixed>
     */
    public function forRun(ReportRun $run, Format $f): array
    {
        $s = $run->summary ?? [];
        $schedule = $run->schedule;
        $interval = (string) ($s['interval'] ?? $schedule->interval ?? 'monthly');
        $from = CarbonImmutable::parse($s['from'] ?? $run->period_start);
        $to = CarbonImmutable::parse($s['to'] ?? $run->period_end);
        $period = ReportPeriod::label($interval, $from, $f->timezone, $f->locale);
        $metrics = $schedule?->enabledMetrics() ?? [];
        $has = fn (string $m) => $metrics === [] || in_array($m, $metrics, true);
        $parse = fn ($v) => $v ? CarbonImmutable::parse($v) : null;
        $totals = $s['totals'] ?? [];

        $data = [
            'subject_tag' => __('notify.tag_report_'.$interval, [], $f->locale),
            'accent' => '#0d6efd',
            'scope_label' => $schedule?->site?->code ?: ($schedule?->customer?->name ?? (string) config('app.name')),
            'report' => [
                'title' => __('notify.report_title', ['period' => $period], $f->locale),
                'name' => $schedule->name ?? '',
                'period_label' => $f->dateTime($from).' – '.$f->dateTime($to),
                'interval' => $interval,
                'is_test' => (bool) $run->is_test,
                'inventory' => $has('inventory') ? $s['inventory'] ?? [] : [],
                'gateways' => $has('availability') ? array_map(fn (array $g) => [
                    'label' => $g['label'],
                    'availability' => $f->percent($g['availability_pct'] !== null ? (float) $g['availability_pct'] : null, 3),
                    'coverage' => $f->percent($g['coverage_pct'] !== null ? (float) $g['coverage_pct'] : null),
                    'outages' => (string) $g['outage_count'],
                    'downtime' => $f->duration((int) $g['outage_seconds']),
                    'avg_outage' => $g['outage_avg_seconds'] !== null ? $f->duration((int) $g['outage_avg_seconds']) : '–',
                    'max_outage' => $g['outage_max_seconds'] ? $f->duration((int) $g['outage_max_seconds']) : '–',
                    'latency' => $has('latency') ? $f->number($g['rtt_avg_ms'] !== null ? (float) $g['rtt_avg_ms'] : null, 1, ' ms') : '',
                    'loss' => $has('latency') ? $f->number($g['loss_avg_pct'] !== null ? (float) $g['loss_avg_pct'] : null, 2, ' %') : '',
                    'unknown' => $f->duration((int) $g['unknown_seconds']),
                    'maintenance' => $f->duration((int) $g['maintenance_seconds']),
                ], $s['gateways'] ?? []) : [],
                'maintenance' => $f->duration((int) ($totals['maintenance_seconds'] ?? 0)),
                'unknown' => $f->duration((int) ($totals['unknown_seconds'] ?? 0)),
                'failover' => $has('failover') ? [
                    'failovers' => (string) ($totals['failovers'] ?? 0),
                    'failbacks' => (string) ($totals['failbacks'] ?? 0),
                    'replacement' => $has('replacement_routes') ? $f->duration((int) ($totals['replacement_seconds'] ?? 0)) : '',
                ] : [],
                'reachability' => $has('reachability') ? array_map(fn (array $r) => [
                    'name' => ($r['type'] === 'collector' ? 'Collector ' : 'Firewall ').$r['name'],
                    'availability' => $f->percent($r['availability_pct'] !== null ? (float) $r['availability_pct'] : null, 3),
                    'outages' => (string) $r['outages'],
                ], $s['reachability'] ?? []) : [],
                'gaps' => $has('gaps') && ($s['gaps']['count'] ?? 0) > 0
                    ? ['count' => (string) $s['gaps']['count'], 'duration' => $f->duration((int) $s['gaps']['seconds'])] : [],
                'warnings' => $has('warnings') && ($s['warnings'] ?? 0) > 0 ? (string) $s['warnings'] : '',
                'timeline' => $has('timeline') ? array_map(fn (array $o) => [
                    'from' => $f->dateTime($parse($o['from'])),
                    'to' => $o['to'] ? $f->dateTime($parse($o['to'])) : ($f->locale === 'de' ? 'andauernd' : 'ongoing'),
                    'duration' => $f->duration($o['seconds'] ?? null),
                    'gateway' => $o['gateway'],
                ], array_slice($s['timeline'] ?? [], 0, 200)) : [],
                'attachments' => implode(', ', array_map(fn (array $file) => $file['name'], $run->files ?? [])),
            ],
        ];

        return $data;
    }

    /**
     * @return list<array{name: string, mime: string, content: string}>
     */
    public function attachments(NotificationDelivery $delivery): array
    {
        $run = $delivery->reportRun;
        $result = [];
        foreach ($run->files ?? [] as $file) {
            $content = Storage::disk(self::DISK)->get($file['path']);
            if (is_string($content)) {
                $result[] = ['name' => $file['name'], 'mime' => $file['mime'], 'content' => $content];
            }
        }

        return $result;
    }
}
