<?php

namespace App\Services\Notifications;

use App\Models\Customer;
use App\Models\Event;
use App\Models\NotificationDelivery;
use App\Models\NotificationIncident;
use App\Models\Setting;
use App\Services\Notifications\Templates\SampleData;
use App\Services\Notifications\Templates\TemplateRenderer;
use App\Services\Notifications\Templates\TemplateRepository;
use App\Services\Notifications\Transport\OutgoingMessage;
use App\Services\Reports\ReportPresenter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Builds the placeholder data of a delivery, renders the template and creates the
 * transport-independent message.
 */
class MessageComposer
{
    public const TEMPLATE_KEYS = [
        'initial' => 'incident_opened',
        'update' => 'incident_updated',
        'repeat' => 'incident_repeat',
        'escalation' => 'incident_escalated',
        'recovery' => 'incident_resolved',
        'notice' => 'notice',
        'summary' => 'offline_review',
        'report' => 'report',
        'test' => 'test',
    ];

    public function __construct(
        private readonly TemplateRepository $templates,
        private readonly TemplateRenderer $renderer,
        private readonly IncidentFacts $facts,
        private readonly ReportPresenter $reports,
    ) {}

    /**
     * @return array{message: OutgoingMessage, subject: string, html: string, text: string, unknown: list<string>, template: string}
     */
    public function compose(NotificationDelivery $delivery): array
    {
        $locale = $delivery->locale ?: (string) config('app.locale', 'de');
        $format = new Format($locale, $this->timezone($delivery));
        $payload = $delivery->payload ?? [];
        if ($delivery->is_test && ! empty($payload['sample_key'])) {
            // Template test: synthetic example data, draft or stored template.
            $key = (string) $payload['sample_key'];
            $data = array_replace_recursive($this->common($delivery->customer, $format), SampleData::build($key, $format),
                ['is_test' => true, 'test_label' => __('notify.test_label', [], $locale)]);
            $template = isset($payload['draft']) && is_array($payload['draft'])
                ? ['subject' => (string) ($payload['draft']['subject'] ?? ''), 'html' => (string) ($payload['draft']['html'] ?? ''), 'text' => (string) ($payload['draft']['text'] ?? ''), 'source' => 'draft']
                : $this->templates->resolve($delivery->customer_id, $payload['set'] ?? null, $key, $locale);
        } else {
            $data = $this->data($delivery, $format);
            $key = self::TEMPLATE_KEYS[$delivery->kind] ?? 'notice';
            $set = $delivery->rule?->template_set ?? $delivery->reportRun?->schedule?->template_set;
            $template = $this->templates->resolve($delivery->customer_id, $set, $key, $locale);
        }
        $rendered = $this->renderer->render($template, $data);

        $recipients = $delivery->recipients ?? [];
        $message = new OutgoingMessage(
            subject: $rendered['subject'],
            html: $rendered['html'],
            text: $rendered['text'],
            to: array_values($recipients['to'] ?? []),
            cc: array_values($recipients['cc'] ?? []),
            bcc: array_values($recipients['bcc'] ?? []),
            attachments: $delivery->kind === 'report' ? $this->reports->attachments($delivery) : [],
            data: $this->webhookData($delivery, $data),
            kind: $delivery->kind,
            reference: 'ogm-delivery-'.$delivery->id,
        );

        return [
            'message' => $message,
            'subject' => $rendered['subject'],
            'html' => $rendered['html'],
            'text' => $rendered['text'],
            'unknown' => $rendered['unknown'],
            'template' => $template['source'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function data(NotificationDelivery $delivery, Format $f): array
    {
        $data = $this->common($delivery->customer, $f) + [
            'is_test' => (bool) $delivery->is_test,
            'test_label' => __('notify.test_label', [], $f->locale),
        ];
        $incident = $delivery->incident;

        return match ($delivery->kind) {
            'test' => $data + $this->testData($delivery, $f),
            'report' => array_replace_recursive($data, $this->reports->data($delivery, $f)),
            default => $incident !== null
                ? array_replace_recursive($data, $this->incidentData($incident, $delivery, $f))
                : throw new RuntimeException('delivery without incident'),
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function common(?Customer $customer, Format $f): array
    {
        return [
            'locale' => $f->locale,
            'timezone' => $f->timezone,
            'accent' => '#0d6efd',
            'app' => [
                'name' => (string) config('app.name', 'OPNsense Gateway Monitor'),
                'url' => url('/'),
                'logo_url' => Setting::read('ogm.branding.app_logo_key') ? url('/branding/logo/app-'.Setting::read('ogm.branding.app_logo_key')) : '',
            ],
            'customer' => [
                'name' => $customer->name ?? (string) config('app.name'),
                'logo_url' => $customer?->logo_key ? url('/branding/logo/'.$customer->logo_key) : '',
            ],
            'dashboard' => ['url' => url('/')],
            'footer' => (string) (Setting::read('ogm.notifications.footer') ?? ''),
            'scope_label' => $customer->name ?? (string) config('app.name'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function incidentData(NotificationIncident $incident, NotificationDelivery $delivery, Format $f): array
    {
        $events = $incident->events()->get();
        $facts = $this->facts->build($incident, $events, $f, $delivery->kind);
        $first = $events->first(fn (Event $e) => ! array_key_exists($e->type, Event::RECOVERIES)) ?? $events->first();
        $site = $incident->site;
        $end = $incident->resolved_at ? CarbonImmutable::parse($incident->resolved_at) : null;
        $start = CarbonImmutable::parse($incident->opened_at);
        $durationEnd = $end ?? CarbonImmutable::now('UTC');
        $step = $delivery->kind === 'escalation' ? (int) ($delivery->payload['n'] ?? 1) : null;

        $data = [
            'accent' => $this->accent($delivery->kind, $incident->severity),
            'subject_tag' => $this->tag($delivery->kind, $incident->severity, $f),
            'intro' => $this->intro($delivery->kind, $step, $start, $f),
            'scope_label' => $site?->code ?: ($incident->customer->name ?? (string) config('app.name')),
            'site' => ['name' => $site->name ?? '', 'code' => $site->code ?? ''],
            'firewall' => ['name' => $incident->firewall->name ?? ''],
            'collector' => [
                'name' => $incident->collector->name ?? '',
                'last_seen' => $incident->collector?->last_heartbeat_at ? $f->dateTime($incident->collector->last_heartbeat_at) : '',
            ],
            'incident' => [
                'headline' => $this->headline($incident, $events, $facts, $delivery->kind, $f),
                'title' => $incident->title,
                'status_label' => __('state.'.($incident->status === 'open' ? 'open' : 'closed'), [], $f->locale),
                'severity_label' => __('severity.'.$incident->severity, [], $f->locale),
                'started_at' => $f->dateTime($start),
                'ended_at' => $end ? $f->dateTime($end) : '',
                'duration' => $f->duration((int) $start->diffInSeconds($durationEnd, true)),
                'is_historical' => (bool) $incident->is_historical,
                'events_count' => $events->count(),
                'url' => route('notifications.incidents.show', $incident->uuid),
                'reference' => substr((string) $incident->uuid, 0, 8),
            ],
            'events' => $events->map(fn (Event $e) => [
                'time' => $f->dateTime($e->occurred_at),
                'type' => $e->type,
                'type_label' => __('event.'.$e->type, [], $f->locale),
                'severity_label' => __('severity.'.$e->severity, [], $f->locale),
                'summary' => $e->summary,
                'historical' => (bool) $e->is_historical,
            ])->values()->all(),
            'event' => $first ? [
                'type' => $first->type,
                'type_label' => __('event.'.$first->type, [], $f->locale),
                'severity' => $first->severity,
                'severity_label' => __('severity.'.$first->severity, [], $f->locale),
                'summary' => $first->summary,
                'started_at' => $f->dateTime($first->occurred_at),
                'ended_at' => $end ? $f->dateTime($end) : '',
                'duration' => $f->duration((int) $start->diffInSeconds($durationEnd, true)),
            ] : [],
            'escalation' => ['step' => $step ?: ''],
        ] + $facts;

        $primary = $facts['gateways'][0] ?? null;
        $data['gateway'] = $primary ? [
            'name' => $primary['name'], 'label' => $primary['label'], 'status' => $primary['status_label'],
            'latency' => $primary['latency'], 'packet_loss' => $primary['packet_loss'],
        ] : [];

        if ($delivery->kind === 'summary') {
            $data['offline'] = $this->offlineData($incident, $f);
            $data['subject_tag'] = __('notify.tag_review', [], $f->locale);
            $data['accent'] = '#6f42c1';
        }
        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function offlineData(NotificationIncident $incident, Format $f): array
    {
        $d = $incident->details ?? [];
        $parse = fn ($v) => $v ? CarbonImmutable::parse($v) : null;
        $chronology = $incident->events()->get()->map(fn (Event $e) => [
            'time' => $f->dateTime($e->occurred_at),
            'type_label' => __('event.'.$e->type, [], $f->locale),
            'summary' => $e->summary,
        ])->values()->all();

        return [
            'started_at' => $f->dateTime($parse($d['offline_from'] ?? null)),
            'ended_at' => $f->dateTime($parse($d['offline_to'] ?? null)),
            'duration' => $f->duration(isset($d['offline_seconds']) ? (int) $d['offline_seconds'] : null),
            'events_count' => (int) ($d['events_count'] ?? count($chronology)),
            'measurements_count' => (int) ($d['measurements_count'] ?? 0),
            'outages_count' => (int) ($d['outages_count'] ?? 0),
            'failovers_count' => (int) ($d['failovers_count'] ?? 0),
            'incomplete' => (bool) ($d['incomplete'] ?? false),
            'incomplete_reason' => ($d['incomplete'] ?? false)
                ? __('notify.offline_incomplete', ['pending' => (int) ($d['pending_records'] ?? 0)], $f->locale) : '',
            'sync_status' => ($d['incomplete'] ?? false)
                ? __('notify.sync_pending', ['pending' => (int) ($d['pending_records'] ?? 0)], $f->locale)
                : __('notify.sync_complete', [], $f->locale),
            'chronology' => $chronology,
            'gaps' => array_map(fn (array $gap) => [
                'from' => $f->dateTime($parse($gap['from'] ?? null)),
                'to' => $f->dateTime($parse($gap['to'] ?? null)),
                'duration' => $f->duration(isset($gap['seconds']) ? (int) $gap['seconds'] : null),
                'reason' => (string) ($gap['reason'] ?? ''),
            ], (array) ($d['gaps'] ?? [])),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function testData(NotificationDelivery $delivery, Format $f): array
    {
        $profile = $delivery->profile;

        return [
            'subject_tag' => 'TEST',
            'test' => [
                'profile' => $profile->name ?? '?',
                'method' => $profile->method ?? '?',
                'sent_at' => $f->dateTime(CarbonImmutable::now('UTC')),
            ],
        ];
    }

    /**
     * @param  Collection<int, Event>  $events
     * @param  array<string, mixed>  $facts
     */
    private function headline(NotificationIncident $incident, Collection $events, array $facts, string $kind, Format $f): string
    {
        $l = $f->locale;
        $types = $events->pluck('type')->unique()->all();
        $has = fn (string $type) => in_array($type, $types, true);
        $down = collect($facts['gateways'])->filter(fn ($g) => $events->contains(fn (Event $e) => $e->type === Event::GATEWAY_DOWN && $e->gateway?->name === $g['name']))
            ->pluck('label')->values();
        $current = $facts['failover']['current_gateway'] ?? '';
        $firewall = $incident->firewall->name ?? '';
        $collector = $incident->collector->name ?? '';

        if ($kind === 'recovery') {
            return match (true) {
                $down->isNotEmpty() || $facts['failover']['detected'] => __('notify.resolved_internet', [], $l),
                $has(Event::FIREWALL_UNREACHABLE) || $has(Event::FIREWALL_API_ERROR) => __('notify.resolved_firewall', ['firewall' => $firewall], $l),
                $collector !== '' => __('notify.resolved_collector', ['collector' => $collector], $l),
                default => __('notify.resolved_generic', [], $l),
            };
        }

        return match (true) {
            $has(Event::ALL_GATEWAYS_DOWN) => __('notify.all_down', [], $l),
            $down->count() >= 2 && $facts['failover']['detected'] && $current !== '' => __('notify.multi_down_failover', ['gateway' => $current], $l),
            $down->count() === 1 && $facts['failover']['detected'] && $current !== '' => __('notify.down_failover', ['down' => $down->first(), 'gateway' => $current], $l),
            $down->count() >= 2 => __('notify.multi_down', ['gateways' => $down->implode(', ')], $l),
            $down->count() === 1 => __('notify.down', ['gateway' => $down->first()], $l),
            $has(Event::FIREWALL_UNREACHABLE) => __('notify.firewall_unreachable', ['firewall' => $firewall], $l),
            $has(Event::FIREWALL_API_ERROR) => __('notify.firewall_api_error', ['firewall' => $firewall], $l),
            $has(Event::COLLECTOR_OFFLINE) => __('notify.collector_offline', ['collector' => $collector], $l),
            $has(Event::FAILOVER) && $current !== '' => __('notify.failover', ['gateway' => $current], $l),
            $has(Event::GATEWAY_PACKET_LOSS) => __('notify.packet_loss', ['gateway' => $facts['gateways'][0]['label'] ?? ''], $l),
            $has(Event::GATEWAY_HIGH_LATENCY) => __('notify.high_latency', ['gateway' => $facts['gateways'][0]['label'] ?? ''], $l),
            $has(Event::GATEWAY_DEGRADED) => __('notify.degraded', ['gateway' => $facts['gateways'][0]['label'] ?? ''], $l),
            default => __('event.'.($events->first()->type ?? 'data_gap'), [], $l).($events->first() ? ': '.$events->first()->summary : ''),
        };
    }

    private function tag(string $kind, string $severity, Format $f): string
    {
        $key = match ($kind) {
            'update' => 'tag_update',
            'repeat' => 'tag_repeat',
            'escalation' => 'tag_escalation',
            'recovery' => 'tag_resolved',
            'summary' => 'tag_review',
            default => 'tag_'.(in_array($severity, ['critical', 'warning', 'info'], true) ? $severity : 'info'),
        };

        return __('notify.'.$key, [], $f->locale);
    }

    private function intro(string $kind, ?int $step, CarbonImmutable $start, Format $f): string
    {
        return match ($kind) {
            'update' => __('notify.intro_update', [], $f->locale),
            'repeat' => __('notify.intro_repeat', [], $f->locale),
            'escalation' => __('notify.intro_escalation', ['step' => (string) $step, 'duration' => $f->duration((int) $start->diffInSeconds(CarbonImmutable::now('UTC'), true))], $f->locale),
            default => '',
        };
    }

    private function accent(string $kind, string $severity): string
    {
        return match (true) {
            $kind === 'recovery' => '#198754',
            $kind === 'summary' => '#6f42c1',
            $severity === 'critical' => '#dc3545',
            $severity === 'warning' => '#fd7e14',
            default => '#0d6efd',
        };
    }

    private function timezone(NotificationDelivery $delivery): string
    {
        $resolution = $delivery->resolution ?? [];

        return (string) ($resolution['timezone'] ?? null)
            ?: ($delivery->reportRun?->schedule?->timezone
                ?? $delivery->site?->timezone
                ?? $delivery->customer?->timezone
                ?? (string) config('app.display_timezone', 'Europe/Berlin'));
    }

    /**
     * Structured webhook payload (no secrets, no rendered HTML).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function webhookData(NotificationDelivery $delivery, array $data): array
    {
        $incident = $delivery->incident;

        return [
            'delivery_id' => $delivery->id,
            'incident_uuid' => $incident?->uuid,
            'incident_status' => $incident?->status,
            'severity' => $incident?->severity,
            'customer' => $data['customer']['name'] ?? null,
            'site' => $data['site']['name'] ?? null,
            'firewall' => $data['firewall']['name'] ?? null,
            'collector' => $data['collector']['name'] ?? null,
            'started_at' => $incident?->opened_at?->toIso8601ZuluString(),
            'ended_at' => $incident?->resolved_at?->toIso8601ZuluString(),
            'events' => $incident ? $incident->events()->get()->map(fn (Event $e) => [
                'uuid' => $e->uuid, 'type' => $e->type, 'severity' => $e->severity, 'confidence' => $e->confidence,
                'occurred_at' => $e->occurred_at->toIso8601ZuluString(), 'summary' => $e->summary,
                'gateway' => $e->gateway?->name, 'historical' => (bool) $e->is_historical,
            ])->values()->all() : [],
            'default_route' => $data['default_route']['current'] ?? null,
            'failover' => $data['failover'] ?? null,
            'url' => $data['incident']['url'] ?? ($data['dashboard']['url'] ?? null),
            'test' => (bool) $delivery->is_test,
        ];
    }
}
