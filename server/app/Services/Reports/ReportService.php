<?php

namespace App\Services\Reports;

use App\Jobs\SendNotification;
use App\Models\NotificationDelivery;
use App\Models\NotificationRecipientAssignment;
use App\Models\ReportRun;
use App\Models\Setting;
use App\Models\TransportProfile;
use App\Services\Notifications\Format;
use App\Services\Notifications\MessageComposer;
use App\Services\Notifications\RecipientResolver;
use App\Services\Notifications\Templates\TemplateRenderer;
use App\Services\Notifications\Templates\TemplateRepository;
use Carbon\CarbonImmutable;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Generates a report run (metrics, optional PDF/CSV inside the container) and queues the
 * deliveries to the schedule's recipients.
 */
class ReportService
{
    public function __construct(
        private readonly ReportBuilder $builder,
        private readonly ReportPresenter $presenter,
        private readonly TemplateRepository $templates,
        private readonly TemplateRenderer $renderer,
        private readonly RecipientResolver $recipients,
    ) {}

    public function generate(ReportRun $run, bool $send = true): ReportRun
    {
        $schedule = $run->schedule;
        if ($schedule === null) {
            $run->forceFill(['status' => 'failed', 'error' => 'schedule deleted'])->save();

            return $run;
        }
        $run->forceFill(['status' => 'generating'])->save();
        try {
            $summary = $this->builder->summary($schedule, CarbonImmutable::parse($run->period_start), CarbonImmutable::parse($run->period_end));
            $run->forceFill(['summary' => $summary])->save();

            $files = [];
            $formats = (array) ($schedule->formats ?: ['html']);
            $base = 'reports/'.$run->id.'/'.Str::slug($schedule->name ?: 'report').'-'.CarbonImmutable::parse($run->period_start)->setTimezone($schedule->timezone)->format('Y-m-d');
            if (in_array('csv', $formats, true)) {
                Storage::disk(ReportPresenter::DISK)->put($base.'.csv', $this->csv($run));
                $files[] = ['format' => 'csv', 'name' => basename($base).'.csv', 'mime' => 'text/csv', 'path' => $base.'.csv'];
            }
            if (in_array('pdf', $formats, true)) {
                Storage::disk(ReportPresenter::DISK)->put($base.'.pdf', $this->pdf($run));
                $files[] = ['format' => 'pdf', 'name' => basename($base).'.pdf', 'mime' => 'application/pdf', 'path' => $base.'.pdf'];
            }
            foreach ($files as $i => $file) {
                $files[$i]['bytes'] = Storage::disk(ReportPresenter::DISK)->size($file['path']);
            }
            $run->forceFill([
                'files' => $files,
                'files_expire_at' => now()->addDays((int) config('ogm.reports.file_retention_days', 7)),
                'status' => 'generated',
                'generated_at' => now(),
                'error' => null,
            ])->save();
        } catch (Throwable $e) {
            report($e);
            $run->forceFill(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 1000)])->save();

            return $run;
        }

        if ($send) {
            $this->queueDeliveries($run);
        }

        return $run;
    }

    public function queueDeliveries(ReportRun $run, ?string $onlyAddress = null): int
    {
        $schedule = $run->schedule;
        if ($schedule === null) {
            return 0;
        }
        $profile = $schedule->transportProfile && $schedule->transportProfile->is_enabled
            ? $schedule->transportProfile : TransportProfile::defaultFor($schedule->customer_id);
        $lists = $onlyAddress !== null
            ? [$schedule->locale => ['to' => [$onlyAddress], 'cc' => [], 'bcc' => [], 'timezone' => $schedule->timezone]]
            : $this->recipients->resolve(NotificationRecipientAssignment::REPORT, $schedule->id, 0, $schedule->customer_id, $schedule->site_id, $schedule->locale);
        $created = 0;
        foreach ($lists as $locale => $list) {
            $delivery = NotificationDelivery::query()->firstOrCreate(
                ['dedup_key' => mb_substr('report:'.$run->id.':'.$locale.($onlyAddress !== null ? ':test:'.Str::uuid7() : ''), 0, 191)],
                [
                    'report_run_id' => $run->id,
                    'customer_id' => $schedule->customer_id,
                    'site_id' => $schedule->site_id,
                    'firewall_id' => $schedule->firewall_id,
                    'transport_profile_id' => $profile?->id,
                    'method' => $profile?->method,
                    'kind' => 'report',
                    'locale' => $locale,
                    'recipients' => ['to' => $list['to'], 'cc' => $list['cc'], 'bcc' => $list['bcc']],
                    'resolution' => ['timezone' => $schedule->timezone],
                    'status' => $profile ? NotificationDelivery::QUEUED : NotificationDelivery::SUPPRESSED,
                    'suppression_reason' => $profile ? null : 'no_transport_profile',
                    'scheduled_for' => now(),
                    'queued_at' => now(),
                    'is_test' => $run->is_test,
                ],
            );
            if ($delivery->wasRecentlyCreated && $delivery->status === NotificationDelivery::QUEUED) {
                SendNotification::dispatch($delivery->id);
                $created++;
            }
        }
        if ($created > 0) {
            $run->forceFill(['status' => 'sent'])->save();
        }

        return $created;
    }

    /**
     * Report HTML (template "report" inside the layout), as used for the e-mail body and the PDF.
     */
    public function html(ReportRun $run, bool $embedLogos = false): string
    {
        $schedule = $run->schedule;
        $locale = $schedule->locale ?? 'de';
        $format = new Format($locale, $schedule->timezone ?? (string) config('app.display_timezone'));
        $composer = app(MessageComposer::class);
        $data = array_replace_recursive($composer->common($schedule?->customer, $format), $this->presenter->forRun($run, $format), ['is_test' => (bool) $run->is_test]);
        if ($embedLogos) {
            // The PDF renderer makes no network requests: logos are embedded as data URIs.
            $customer = $schedule?->customer;
            $data['customer']['logo_url'] = $customer?->logo_data ? 'data:'.$customer->logo_mime.';base64,'.$customer->logo_data : '';
            $appLogo = Setting::read('ogm.branding.app_logo_data');
            $data['app']['logo_url'] = is_string($appLogo) && $appLogo !== '' ? 'data:'.Setting::read('ogm.branding.app_logo_mime').';base64,'.$appLogo : '';
        }
        $template = $this->templates->resolve($schedule?->customer_id, $schedule?->template_set, 'report', $locale);

        return $this->renderer->render($template, $data)['html'];
    }

    private function pdf(ReportRun $run): string
    {
        $options = new Options;
        $options->set('isRemoteEnabled', false); // no outbound requests while rendering
        $options->set('isPhpEnabled', false);
        $options->set('isJavascriptEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');
        $options->setChroot([storage_path('app')]);
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($this->html($run, true), 'UTF-8');
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        return (string) $dompdf->output();
    }

    private function csv(ReportRun $run): string
    {
        $schedule = $run->schedule;
        $f = new Format($schedule->locale ?? 'de', $schedule->timezone ?? 'UTC');
        $s = $run->summary ?? [];
        $out = fopen('php://temp', 'r+');
        if ($out === false) {
            throw new RuntimeException('cannot open temporary stream');
        }
        fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM for spreadsheet applications
        fputcsv($out, ['gateway', 'availability_pct', 'coverage_pct', 'outages', 'outage_seconds', 'outage_avg_seconds', 'outage_max_seconds',
            'rtt_avg_ms', 'loss_avg_pct', 'failovers', 'failbacks', 'replacement_route_seconds', 'maintenance_seconds', 'unknown_seconds'], ';');
        foreach ($s['gateways'] ?? [] as $g) {
            fputcsv($out, [self::csvSafe((string) $g['label']), $g['availability_pct'], $g['coverage_pct'], $g['outage_count'], $g['outage_seconds'], $g['outage_avg_seconds'],
                $g['outage_max_seconds'], $g['rtt_avg_ms'], $g['loss_avg_pct'], $g['failover_count'], $g['failback_count'],
                $g['replacement_route_seconds'], $g['maintenance_seconds'], $g['unknown_seconds']], ';');
        }
        fwrite($out, "\n");
        fputcsv($out, ['outage_start_local', 'outage_end_local', 'seconds', 'gateway'], ';');
        foreach ($s['timeline'] ?? [] as $o) {
            fputcsv($out, [
                $f->dateTime(CarbonImmutable::parse($o['from'])),
                $o['to'] ? $f->dateTime(CarbonImmutable::parse($o['to'])) : '',
                $o['seconds'], self::csvSafe((string) $o['gateway']),
            ], ';');
        }
        rewind($out);

        return (string) stream_get_contents($out);
    }

    /**
     * Prevents spreadsheet formula injection.
     */
    private static function csvSafe(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }
}
