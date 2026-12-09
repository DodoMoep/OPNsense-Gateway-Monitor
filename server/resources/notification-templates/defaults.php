<?php

/*
 * Built-in default templates (restricted template language, see TemplateEngine).
 * Database templates override these per customer, template set and language.
 * The HTML part is inserted into layout.html.
 */

$incidentHtml = [
    'de' => <<<'HTML'
<p><span class="tag">{{subject_tag}}</span></p>
<h1>{{incident.headline}}</h1>
{{#if intro}}<p>{{intro}}</p>{{/if}}
<table class="data kv" role="presentation">
  <tr><td>Kunde / Standort</td><td>{{customer.name}}{{#if site.name}} / {{site.name}}{{/if}}</td></tr>
  {{#if firewall.name}}<tr><td>Firewall</td><td>{{firewall.name}}</td></tr>{{/if}}
  {{#if collector.name}}<tr><td>Collector</td><td>{{collector.name}}{{#if collector.last_seen}} (zuletzt gesehen {{collector.last_seen}}){{/if}}</td></tr>{{/if}}
  <tr><td>Schweregrad</td><td>{{incident.severity_label}}</td></tr>
  <tr><td>Beginn</td><td>{{incident.started_at}}</td></tr>
  <tr><td>Dauer bisher</td><td>{{incident.duration}}</td></tr>
  {{#if default_route.current}}<tr><td>Bestätigte Default-Route</td><td>{{default_route.current}}</td></tr>{{/if}}
  {{#if failover.detected}}<tr><td>Failover</td><td>erkannt: {{failover.previous_gateway}} → {{failover.current_gateway}}{{#if failover.multi_stage}} (mehrstufig){{/if}}</td></tr>{{/if}}
  {{#if escalation.step}}<tr><td>Eskalationsstufe</td><td>{{escalation.step}}</td></tr>{{/if}}
</table>
{{#if gateways}}
<h2>Gateways</h2>
<table class="data">
  <tr><th>Gateway</th><th>Status</th><th>Latenz</th><th>Paketverlust</th><th>Ausfall seit</th></tr>
  {{#each gateways}}<tr><td>{{label}}</td><td>{{status_label}}</td><td>{{latency}}</td><td>{{packet_loss}}</td><td>{{outage_started_at}}</td></tr>{{/each}}
</table>
{{/if}}
<h2>Ereignisse</h2>
<table class="data">
  <tr><th>Zeit</th><th>Ereignis</th><th>Details</th></tr>
  {{#each events}}<tr><td>{{time}}</td><td>{{type_label}}</td><td>{{summary}}</td></tr>{{/each}}
</table>
{{#if failover.detected}}<div class="note">Die Default-Route wurde umgeschaltet. Die erfolgreiche Übertragung von Internetverkehr ist dadurch nicht nachgewiesen.</div>{{/if}}
{{#if incident.is_historical}}<div class="note">Diese Ereignisse wurden verspätet übertragen (historische Daten).</div>{{/if}}
<p><a class="btn" href="{{incident.url}}">Störung in der WebGUI öffnen</a></p>
<p class="muted">Zeitangaben in {{timezone}}. Referenz {{incident.reference}}.</p>
HTML,
    'en' => <<<'HTML'
<p><span class="tag">{{subject_tag}}</span></p>
<h1>{{incident.headline}}</h1>
{{#if intro}}<p>{{intro}}</p>{{/if}}
<table class="data kv" role="presentation">
  <tr><td>Customer / site</td><td>{{customer.name}}{{#if site.name}} / {{site.name}}{{/if}}</td></tr>
  {{#if firewall.name}}<tr><td>Firewall</td><td>{{firewall.name}}</td></tr>{{/if}}
  {{#if collector.name}}<tr><td>Collector</td><td>{{collector.name}}{{#if collector.last_seen}} (last seen {{collector.last_seen}}){{/if}}</td></tr>{{/if}}
  <tr><td>Severity</td><td>{{incident.severity_label}}</td></tr>
  <tr><td>Start</td><td>{{incident.started_at}}</td></tr>
  <tr><td>Duration so far</td><td>{{incident.duration}}</td></tr>
  {{#if default_route.current}}<tr><td>Confirmed default route</td><td>{{default_route.current}}</td></tr>{{/if}}
  {{#if failover.detected}}<tr><td>Failover</td><td>detected: {{failover.previous_gateway}} → {{failover.current_gateway}}{{#if failover.multi_stage}} (multi-stage){{/if}}</td></tr>{{/if}}
  {{#if escalation.step}}<tr><td>Escalation level</td><td>{{escalation.step}}</td></tr>{{/if}}
</table>
{{#if gateways}}
<h2>Gateways</h2>
<table class="data">
  <tr><th>Gateway</th><th>State</th><th>Latency</th><th>Packet loss</th><th>Down since</th></tr>
  {{#each gateways}}<tr><td>{{label}}</td><td>{{status_label}}</td><td>{{latency}}</td><td>{{packet_loss}}</td><td>{{outage_started_at}}</td></tr>{{/each}}
</table>
{{/if}}
<h2>Events</h2>
<table class="data">
  <tr><th>Time</th><th>Event</th><th>Details</th></tr>
  {{#each events}}<tr><td>{{time}}</td><td>{{type_label}}</td><td>{{summary}}</td></tr>{{/each}}
</table>
{{#if failover.detected}}<div class="note">The default route was switched. This does not prove that internet traffic is actually transmitted.</div>{{/if}}
{{#if incident.is_historical}}<div class="note">These events were transmitted late (historical data).</div>{{/if}}
<p><a class="btn" href="{{incident.url}}">Open incident in the web interface</a></p>
<p class="muted">Times in {{timezone}}. Reference {{incident.reference}}.</p>
HTML,
];

$incidentText = [
    'de' => <<<'TEXT'
[{{subject_tag}}] {{incident.headline}}
{{#if intro}}{{intro}}
{{/if}}
Kunde/Standort: {{customer.name}}{{#if site.name}} / {{site.name}}{{/if}}
{{#if firewall.name}}Firewall: {{firewall.name}}
{{/if}}{{#if collector.name}}Collector: {{collector.name}}
{{/if}}Schweregrad: {{incident.severity_label}}
Beginn: {{incident.started_at}}
Dauer bisher: {{incident.duration}}
{{#if default_route.current}}Bestätigte Default-Route: {{default_route.current}}
{{/if}}{{#if failover.detected}}Failover erkannt: {{failover.previous_gateway}} -> {{failover.current_gateway}}
Hinweis: Die erfolgreiche Übertragung von Internetverkehr ist dadurch nicht nachgewiesen.
{{/if}}
Gateways:
{{#each gateways}}- {{label}}: {{status_label}}{{#if outage_started_at}} (seit {{outage_started_at}}){{/if}}
{{/each}}
Ereignisse:
{{#each events}}- {{time}} {{type_label}}: {{summary}}
{{/each}}
{{incident.url}}
Zeitangaben in {{timezone}}.
TEXT,
    'en' => <<<'TEXT'
[{{subject_tag}}] {{incident.headline}}
{{#if intro}}{{intro}}
{{/if}}
Customer/site: {{customer.name}}{{#if site.name}} / {{site.name}}{{/if}}
{{#if firewall.name}}Firewall: {{firewall.name}}
{{/if}}{{#if collector.name}}Collector: {{collector.name}}
{{/if}}Severity: {{incident.severity_label}}
Start: {{incident.started_at}}
Duration so far: {{incident.duration}}
{{#if default_route.current}}Confirmed default route: {{default_route.current}}
{{/if}}{{#if failover.detected}}Failover detected: {{failover.previous_gateway}} -> {{failover.current_gateway}}
Note: this does not prove that internet traffic is actually transmitted.
{{/if}}
Gateways:
{{#each gateways}}- {{label}}: {{status_label}}{{#if outage_started_at}} (since {{outage_started_at}}){{/if}}
{{/each}}
Events:
{{#each events}}- {{time}} {{type_label}}: {{summary}}
{{/each}}
{{incident.url}}
Times in {{timezone}}.
TEXT,
];

$incidentSubject = '[{{subject_tag}}] {{scope_label}} – {{incident.headline}}';

return [
    'de' => [
        'incident_opened' => ['subject' => $incidentSubject, 'html' => $incidentHtml['de'], 'text' => $incidentText['de']],
        'incident_updated' => ['subject' => $incidentSubject, 'html' => $incidentHtml['de'], 'text' => $incidentText['de']],
        'incident_repeat' => ['subject' => $incidentSubject, 'html' => $incidentHtml['de'], 'text' => $incidentText['de']],
        'incident_escalated' => ['subject' => $incidentSubject, 'html' => $incidentHtml['de'], 'text' => $incidentText['de']],
        'incident_resolved' => [
            'subject' => '[{{subject_tag}}] {{scope_label}} – {{incident.headline}}',
            'html' => <<<'HTML'
<p><span class="tag">{{subject_tag}}</span></p>
<h1>{{incident.headline}}</h1>
<table class="data kv" role="presentation">
  <tr><td>Kunde / Standort</td><td>{{customer.name}}{{#if site.name}} / {{site.name}}{{/if}}</td></tr>
  {{#if firewall.name}}<tr><td>Firewall</td><td>{{firewall.name}}</td></tr>{{/if}}
  <tr><td>Beginn</td><td>{{incident.started_at}}</td></tr>
  <tr><td>Ende</td><td>{{incident.ended_at}}</td></tr>
  <tr><td>Dauer</td><td>{{incident.duration}}</td></tr>
  {{#if affected_gateways}}<tr><td>Betroffene Gateways</td><td>{{affected_gateways}}</td></tr>{{/if}}
  {{#if failover.replacement_gateway}}<tr><td>Ersatzverbindung</td><td>{{failover.replacement_gateway}}{{#if failover.replacement_duration}} ({{failover.replacement_duration}}){{/if}}</td></tr>{{/if}}
  {{#if default_route.current}}<tr><td>Aktuelle Default-Route</td><td>{{default_route.current}}</td></tr>{{/if}}
  {{#if failover.failback_detected}}<tr><td>Failback</td><td>erkannt</td></tr>{{/if}}
</table>
{{#if gateways}}
<h2>Ausfallzeiten je Gateway</h2>
<table class="data">
  <tr><th>Gateway</th><th>Ausfall von</th><th>bis</th><th>Dauer</th></tr>
  {{#each gateways}}<tr><td>{{label}}</td><td>{{outage_started_at}}</td><td>{{outage_ended_at}}</td><td>{{outage_duration}}</td></tr>{{/each}}
</table>
{{/if}}
{{#if replacement_routes}}
<h2>Ersatz-Default-Routen</h2>
<table class="data">
  <tr><th>Route über</th><th>von</th><th>bis</th><th>Dauer</th></tr>
  {{#each replacement_routes}}<tr><td>{{gateway}}</td><td>{{from}}</td><td>{{to}}</td><td>{{duration}}</td></tr>{{/each}}
</table>
{{/if}}
<p class="muted">Nicht zuverlässig ermittelbare Werte werden als „unbekannt“ angezeigt.</p>
<p><a class="btn" href="{{incident.url}}">Störung in der WebGUI öffnen</a></p>
<p class="muted">Zeitangaben in {{timezone}}. Referenz {{incident.reference}}.</p>
HTML,
            'text' => <<<'TEXT'
[{{subject_tag}}] {{incident.headline}}

Kunde/Standort: {{customer.name}}{{#if site.name}} / {{site.name}}{{/if}}
{{#if firewall.name}}Firewall: {{firewall.name}}
{{/if}}Beginn: {{incident.started_at}}
Ende: {{incident.ended_at}}
Dauer: {{incident.duration}}
{{#if affected_gateways}}Betroffene Gateways: {{affected_gateways}}
{{/if}}{{#if failover.replacement_gateway}}Ersatzverbindung: {{failover.replacement_gateway}}{{#if failover.replacement_duration}} ({{failover.replacement_duration}}){{/if}}
{{/if}}{{#if default_route.current}}Aktuelle Default-Route: {{default_route.current}}
{{/if}}{{#if failover.failback_detected}}Failback erkannt.
{{/if}}
Ausfallzeiten:
{{#each gateways}}- {{label}}: {{outage_started_at}} – {{outage_ended_at}} ({{outage_duration}})
{{/each}}
{{incident.url}}
Zeitangaben in {{timezone}}.
TEXT,
        ],
        'notice' => [
            'subject' => '[{{subject_tag}}] {{scope_label}} – {{incident.headline}}',
            'html' => <<<'HTML'
<p><span class="tag">{{subject_tag}}</span></p>
<h1>{{incident.headline}}</h1>
<table class="data kv" role="presentation">
  <tr><td>Kunde / Standort</td><td>{{customer.name}}{{#if site.name}} / {{site.name}}{{/if}}</td></tr>
  {{#if firewall.name}}<tr><td>Firewall</td><td>{{firewall.name}}</td></tr>{{/if}}
  {{#if collector.name}}<tr><td>Collector</td><td>{{collector.name}}</td></tr>{{/if}}
  <tr><td>Zeitpunkt</td><td>{{event.started_at}}</td></tr>
  <tr><td>Ereignis</td><td>{{event.type_label}}</td></tr>
  <tr><td>Details</td><td>{{event.summary}}</td></tr>
</table>
<p><a class="btn" href="{{incident.url}}">In der WebGUI öffnen</a></p>
<p class="muted">Zeitangaben in {{timezone}}.</p>
HTML,
            'text' => "[{{subject_tag}}] {{incident.headline}}\n\nKunde/Standort: {{customer.name}}{{#if site.name}} / {{site.name}}{{/if}}\n{{#if firewall.name}}Firewall: {{firewall.name}}\n{{/if}}Zeitpunkt: {{event.started_at}}\nEreignis: {{event.type_label}}\nDetails: {{event.summary}}\n\n{{incident.url}}\n",
        ],
        'offline_review' => [
            'subject' => '[{{subject_tag}}] {{scope_label}} – Ereignisse während der Offline-Phase',
            'html' => <<<'HTML'
<p><span class="tag">{{subject_tag}}</span></p>
<h1>Ereignisse während der Offline-Phase</h1>
{{#if offline.incomplete}}<div class="note"><strong>Synchronisierung unvollständig.</strong> {{offline.incomplete_reason}}</div>{{/if}}
<table class="data kv" role="presentation">
  <tr><td>Kunde / Standort</td><td>{{customer.name}}{{#if site.name}} / {{site.name}}{{/if}}</td></tr>
  {{#if firewall.name}}<tr><td>Firewall</td><td>{{firewall.name}}</td></tr>{{/if}}
  {{#if collector.name}}<tr><td>Collector</td><td>{{collector.name}}</td></tr>{{/if}}
  <tr><td>Offline-Phase</td><td>{{offline.started_at}} – {{offline.ended_at}} ({{offline.duration}})</td></tr>
  <tr><td>Nachträglich übertragene Ereignisse</td><td>{{offline.events_count}}</td></tr>
  <tr><td>Messwerte im Zeitraum</td><td>{{offline.measurements_count}}</td></tr>
  <tr><td>Gateway-Ausfälle / Failover</td><td>{{offline.outages_count}} / {{offline.failovers_count}}</td></tr>
  <tr><td>Synchronisierung</td><td>{{offline.sync_status}}</td></tr>
</table>
<h2>Chronologie</h2>
<table class="data">
  <tr><th>Zeit</th><th>Ereignis</th><th>Details</th></tr>
  {{#each offline.chronology}}<tr><td>{{time}}</td><td>{{type_label}}</td><td>{{summary}}</td></tr>{{/each}}
</table>
{{#if offline.gaps}}
<h2>Nicht rekonstruierbare Datenlücken</h2>
<table class="data">
  <tr><th>von</th><th>bis</th><th>Dauer</th><th>Grund</th></tr>
  {{#each offline.gaps}}<tr><td>{{from}}</td><td>{{to}}</td><td>{{duration}}</td><td>{{reason}}</td></tr>{{/each}}
</table>
{{/if}}
{{#if gateways}}
<h2>Aktueller Status</h2>
<table class="data">
  <tr><th>Gateway</th><th>Status</th></tr>
  {{#each gateways}}<tr><td>{{label}}</td><td>{{status_label}}</td></tr>{{/each}}
</table>
{{/if}}
<p><a class="btn" href="{{incident.url}}">In der WebGUI öffnen</a></p>
<p class="muted">Zeitangaben in {{timezone}}.</p>
HTML,
            'text' => <<<'TEXT'
[{{subject_tag}}] Ereignisse während der Offline-Phase
{{#if offline.incomplete}}ACHTUNG: Synchronisierung unvollständig. {{offline.incomplete_reason}}
{{/if}}
Kunde/Standort: {{customer.name}}{{#if site.name}} / {{site.name}}{{/if}}
{{#if firewall.name}}Firewall: {{firewall.name}}
{{/if}}Offline-Phase: {{offline.started_at}} – {{offline.ended_at}} ({{offline.duration}})
Ereignisse: {{offline.events_count}}, Messwerte: {{offline.measurements_count}}
Gateway-Ausfälle: {{offline.outages_count}}, Failover: {{offline.failovers_count}}
Synchronisierung: {{offline.sync_status}}

Chronologie:
{{#each offline.chronology}}- {{time}} {{type_label}}: {{summary}}
{{/each}}
{{#if offline.gaps}}Nicht rekonstruierbare Datenlücken:
{{#each offline.gaps}}- {{from}} – {{to}} ({{duration}}) {{reason}}
{{/each}}{{/if}}
Aktueller Status:
{{#each gateways}}- {{label}}: {{status_label}}
{{/each}}
{{incident.url}}
TEXT,
        ],
        'report' => [
            'subject' => '[{{subject_tag}}] {{scope_label}} – {{report.title}}',
            'html' => <<<'HTML'
<h1>{{report.title}}</h1>
<p>Zeitraum: {{report.period_label}} ({{timezone}})</p>
{{#if report.inventory}}<p>{{report.inventory.sites}} Standorte · {{report.inventory.firewalls}} Firewalls · {{report.inventory.gateways}} Gateways</p>{{/if}}
<h2>Gateway-Verfügbarkeit</h2>
<table class="data">
  <tr><th>Gateway</th><th>Verfügbarkeit</th><th>Ausfälle</th><th>Ausfallzeit</th><th>Ø / max. Ausfall</th><th>Ø Latenz</th><th>Ø Paketverlust</th><th>Datenabdeckung</th></tr>
  {{#each report.gateways}}<tr><td>{{label}}</td><td>{{availability}}</td><td>{{outages}}</td><td>{{downtime}}</td><td>{{avg_outage}} / {{max_outage}}</td><td>{{latency}}</td><td>{{loss}}</td><td>{{coverage}}</td></tr>{{/each}}
</table>
<p class="muted">Unbekannte Zeiträume zählen nicht als verfügbar und sind in der Datenabdeckung ausgewiesen. Wartungszeiten: {{report.maintenance}}.</p>
{{#if report.failover}}<h2>Failover</h2><p>Failover: {{report.failover.failovers}} · Failback: {{report.failover.failbacks}} · Dauer Ersatz-Default-Routen: {{report.failover.replacement}}</p>{{/if}}
{{#if report.reachability}}
<h2>Erreichbarkeit</h2>
<table class="data"><tr><th>Objekt</th><th>Erreichbarkeit</th><th>Ausfälle</th></tr>
{{#each report.reachability}}<tr><td>{{name}}</td><td>{{availability}}</td><td>{{outages}}</td></tr>{{/each}}</table>
{{/if}}
{{#if report.gaps}}<p>Datenlücken: {{report.gaps.count}} ({{report.gaps.duration}})</p>{{/if}}
{{#if report.warnings}}<p>Offene Konfigurationswarnungen: {{report.warnings}}</p>{{/if}}
{{#if report.timeline}}
<h2>Störungen (chronologisch)</h2>
<table class="data"><tr><th>Beginn</th><th>Ende</th><th>Dauer</th><th>Gateway</th></tr>
{{#each report.timeline}}<tr><td>{{from}}</td><td>{{to}}</td><td>{{duration}}</td><td>{{gateway}}</td></tr>{{/each}}</table>
{{/if}}
{{#if report.attachments}}<p class="muted">Anhänge: {{report.attachments}}</p>{{/if}}
<p><a class="btn" href="{{dashboard.url}}">Zur WebGUI</a></p>
HTML,
            'text' => "{{report.title}}\nZeitraum: {{report.period_label}} ({{timezone}})\n\nGateway-Verfügbarkeit:\n{{#each report.gateways}}- {{label}}: {{availability}}, {{outages}} Ausfälle, {{downtime}} Ausfallzeit, Datenabdeckung {{coverage}}\n{{/each}}\n{{#if report.failover}}Failover: {{report.failover.failovers}}, Failback: {{report.failover.failbacks}}\n{{/if}}{{#if report.timeline}}\nStörungen:\n{{#each report.timeline}}- {{from}} – {{to}} ({{duration}}) {{gateway}}\n{{/each}}{{/if}}\nUnbekannte Zeiträume zählen nicht als verfügbar.\n{{dashboard.url}}\n",
        ],
        'test' => [
            'subject' => '[TEST] {{app.name}} – Testnachricht über {{test.profile}}',
            'html' => '<p><span class="tag">TEST</span></p><h1>Testnachricht</h1><p>Diese Nachricht wurde über das Versandprofil <strong>{{test.profile}}</strong> ({{test.method}}) am {{test.sent_at}} versendet.</p><p class="muted">Es handelt sich um eine Testbenachrichtigung ohne echtes Ereignis.</p>',
            'text' => "[TEST] Testnachricht\nVersandprofil: {{test.profile}} ({{test.method}})\nZeitpunkt: {{test.sent_at}}\nEs handelt sich um eine Testbenachrichtigung ohne echtes Ereignis.\n",
        ],
    ],
    'en' => [
        'incident_opened' => ['subject' => $incidentSubject, 'html' => $incidentHtml['en'], 'text' => $incidentText['en']],
        'incident_updated' => ['subject' => $incidentSubject, 'html' => $incidentHtml['en'], 'text' => $incidentText['en']],
        'incident_repeat' => ['subject' => $incidentSubject, 'html' => $incidentHtml['en'], 'text' => $incidentText['en']],
        'incident_escalated' => ['subject' => $incidentSubject, 'html' => $incidentHtml['en'], 'text' => $incidentText['en']],
        'incident_resolved' => [
            'subject' => '[{{subject_tag}}] {{scope_label}} – {{incident.headline}}',
            'html' => <<<'HTML'
<p><span class="tag">{{subject_tag}}</span></p>
<h1>{{incident.headline}}</h1>
<table class="data kv" role="presentation">
  <tr><td>Customer / site</td><td>{{customer.name}}{{#if site.name}} / {{site.name}}{{/if}}</td></tr>
  {{#if firewall.name}}<tr><td>Firewall</td><td>{{firewall.name}}</td></tr>{{/if}}
  <tr><td>Start</td><td>{{incident.started_at}}</td></tr>
  <tr><td>End</td><td>{{incident.ended_at}}</td></tr>
  <tr><td>Duration</td><td>{{incident.duration}}</td></tr>
  {{#if affected_gateways}}<tr><td>Affected gateways</td><td>{{affected_gateways}}</td></tr>{{/if}}
  {{#if failover.replacement_gateway}}<tr><td>Replacement connection</td><td>{{failover.replacement_gateway}}{{#if failover.replacement_duration}} ({{failover.replacement_duration}}){{/if}}</td></tr>{{/if}}
  {{#if default_route.current}}<tr><td>Current default route</td><td>{{default_route.current}}</td></tr>{{/if}}
  {{#if failover.failback_detected}}<tr><td>Failback</td><td>detected</td></tr>{{/if}}
</table>
{{#if gateways}}
<h2>Downtime per gateway</h2>
<table class="data">
  <tr><th>Gateway</th><th>Down from</th><th>until</th><th>Duration</th></tr>
  {{#each gateways}}<tr><td>{{label}}</td><td>{{outage_started_at}}</td><td>{{outage_ended_at}}</td><td>{{outage_duration}}</td></tr>{{/each}}
</table>
{{/if}}
{{#if replacement_routes}}
<h2>Replacement default routes</h2>
<table class="data">
  <tr><th>Route via</th><th>from</th><th>until</th><th>Duration</th></tr>
  {{#each replacement_routes}}<tr><td>{{gateway}}</td><td>{{from}}</td><td>{{to}}</td><td>{{duration}}</td></tr>{{/each}}
</table>
{{/if}}
<p class="muted">Values that cannot be determined reliably are shown as “unknown”.</p>
<p><a class="btn" href="{{incident.url}}">Open incident in the web interface</a></p>
<p class="muted">Times in {{timezone}}. Reference {{incident.reference}}.</p>
HTML,
            'text' => <<<'TEXT'
[{{subject_tag}}] {{incident.headline}}

Customer/site: {{customer.name}}{{#if site.name}} / {{site.name}}{{/if}}
{{#if firewall.name}}Firewall: {{firewall.name}}
{{/if}}Start: {{incident.started_at}}
End: {{incident.ended_at}}
Duration: {{incident.duration}}
{{#if affected_gateways}}Affected gateways: {{affected_gateways}}
{{/if}}{{#if failover.replacement_gateway}}Replacement connection: {{failover.replacement_gateway}}{{#if failover.replacement_duration}} ({{failover.replacement_duration}}){{/if}}
{{/if}}{{#if default_route.current}}Current default route: {{default_route.current}}
{{/if}}{{#if failover.failback_detected}}Failback detected.
{{/if}}
Downtime:
{{#each gateways}}- {{label}}: {{outage_started_at}} – {{outage_ended_at}} ({{outage_duration}})
{{/each}}
{{incident.url}}
Times in {{timezone}}.
TEXT,
        ],
        'notice' => [
            'subject' => '[{{subject_tag}}] {{scope_label}} – {{incident.headline}}',
            'html' => <<<'HTML'
<p><span class="tag">{{subject_tag}}</span></p>
<h1>{{incident.headline}}</h1>
<table class="data kv" role="presentation">
  <tr><td>Customer / site</td><td>{{customer.name}}{{#if site.name}} / {{site.name}}{{/if}}</td></tr>
  {{#if firewall.name}}<tr><td>Firewall</td><td>{{firewall.name}}</td></tr>{{/if}}
  {{#if collector.name}}<tr><td>Collector</td><td>{{collector.name}}</td></tr>{{/if}}
  <tr><td>Time</td><td>{{event.started_at}}</td></tr>
  <tr><td>Event</td><td>{{event.type_label}}</td></tr>
  <tr><td>Details</td><td>{{event.summary}}</td></tr>
</table>
<p><a class="btn" href="{{incident.url}}">Open in the web interface</a></p>
<p class="muted">Times in {{timezone}}.</p>
HTML,
            'text' => "[{{subject_tag}}] {{incident.headline}}\n\nCustomer/site: {{customer.name}}{{#if site.name}} / {{site.name}}{{/if}}\n{{#if firewall.name}}Firewall: {{firewall.name}}\n{{/if}}Time: {{event.started_at}}\nEvent: {{event.type_label}}\nDetails: {{event.summary}}\n\n{{incident.url}}\n",
        ],
        'offline_review' => [
            'subject' => '[{{subject_tag}}] {{scope_label}} – Events during the offline period',
            'html' => <<<'HTML'
<p><span class="tag">{{subject_tag}}</span></p>
<h1>Events during the offline period</h1>
{{#if offline.incomplete}}<div class="note"><strong>Synchronization incomplete.</strong> {{offline.incomplete_reason}}</div>{{/if}}
<table class="data kv" role="presentation">
  <tr><td>Customer / site</td><td>{{customer.name}}{{#if site.name}} / {{site.name}}{{/if}}</td></tr>
  {{#if firewall.name}}<tr><td>Firewall</td><td>{{firewall.name}}</td></tr>{{/if}}
  {{#if collector.name}}<tr><td>Collector</td><td>{{collector.name}}</td></tr>{{/if}}
  <tr><td>Offline period</td><td>{{offline.started_at}} – {{offline.ended_at}} ({{offline.duration}})</td></tr>
  <tr><td>Events transmitted late</td><td>{{offline.events_count}}</td></tr>
  <tr><td>Measurements in the period</td><td>{{offline.measurements_count}}</td></tr>
  <tr><td>Gateway outages / failovers</td><td>{{offline.outages_count}} / {{offline.failovers_count}}</td></tr>
  <tr><td>Synchronization</td><td>{{offline.sync_status}}</td></tr>
</table>
<h2>Chronology</h2>
<table class="data">
  <tr><th>Time</th><th>Event</th><th>Details</th></tr>
  {{#each offline.chronology}}<tr><td>{{time}}</td><td>{{type_label}}</td><td>{{summary}}</td></tr>{{/each}}
</table>
{{#if offline.gaps}}
<h2>Data gaps that cannot be reconstructed</h2>
<table class="data">
  <tr><th>from</th><th>until</th><th>Duration</th><th>Reason</th></tr>
  {{#each offline.gaps}}<tr><td>{{from}}</td><td>{{to}}</td><td>{{duration}}</td><td>{{reason}}</td></tr>{{/each}}
</table>
{{/if}}
{{#if gateways}}
<h2>Current state</h2>
<table class="data">
  <tr><th>Gateway</th><th>State</th></tr>
  {{#each gateways}}<tr><td>{{label}}</td><td>{{status_label}}</td></tr>{{/each}}
</table>
{{/if}}
<p><a class="btn" href="{{incident.url}}">Open in the web interface</a></p>
<p class="muted">Times in {{timezone}}.</p>
HTML,
            'text' => <<<'TEXT'
[{{subject_tag}}] Events during the offline period
{{#if offline.incomplete}}ATTENTION: synchronization incomplete. {{offline.incomplete_reason}}
{{/if}}
Customer/site: {{customer.name}}{{#if site.name}} / {{site.name}}{{/if}}
{{#if firewall.name}}Firewall: {{firewall.name}}
{{/if}}Offline period: {{offline.started_at}} – {{offline.ended_at}} ({{offline.duration}})
Events: {{offline.events_count}}, measurements: {{offline.measurements_count}}
Gateway outages: {{offline.outages_count}}, failovers: {{offline.failovers_count}}
Synchronization: {{offline.sync_status}}

Chronology:
{{#each offline.chronology}}- {{time}} {{type_label}}: {{summary}}
{{/each}}
{{#if offline.gaps}}Data gaps that cannot be reconstructed:
{{#each offline.gaps}}- {{from}} – {{to}} ({{duration}}) {{reason}}
{{/each}}{{/if}}
Current state:
{{#each gateways}}- {{label}}: {{status_label}}
{{/each}}
{{incident.url}}
TEXT,
        ],
        'report' => [
            'subject' => '[{{subject_tag}}] {{scope_label}} – {{report.title}}',
            'html' => <<<'HTML'
<h1>{{report.title}}</h1>
<p>Period: {{report.period_label}} ({{timezone}})</p>
{{#if report.inventory}}<p>{{report.inventory.sites}} sites · {{report.inventory.firewalls}} firewalls · {{report.inventory.gateways}} gateways</p>{{/if}}
<h2>Gateway availability</h2>
<table class="data">
  <tr><th>Gateway</th><th>Availability</th><th>Outages</th><th>Downtime</th><th>Avg / max outage</th><th>Avg latency</th><th>Avg packet loss</th><th>Data coverage</th></tr>
  {{#each report.gateways}}<tr><td>{{label}}</td><td>{{availability}}</td><td>{{outages}}</td><td>{{downtime}}</td><td>{{avg_outage}} / {{max_outage}}</td><td>{{latency}}</td><td>{{loss}}</td><td>{{coverage}}</td></tr>{{/each}}
</table>
<p class="muted">Unknown periods are not counted as available and are reported as data coverage. Maintenance: {{report.maintenance}}.</p>
{{#if report.failover}}<h2>Failover</h2><p>Failovers: {{report.failover.failovers}} · Failbacks: {{report.failover.failbacks}} · Replacement default routes: {{report.failover.replacement}}</p>{{/if}}
{{#if report.reachability}}
<h2>Reachability</h2>
<table class="data"><tr><th>Object</th><th>Reachability</th><th>Outages</th></tr>
{{#each report.reachability}}<tr><td>{{name}}</td><td>{{availability}}</td><td>{{outages}}</td></tr>{{/each}}</table>
{{/if}}
{{#if report.gaps}}<p>Data gaps: {{report.gaps.count}} ({{report.gaps.duration}})</p>{{/if}}
{{#if report.warnings}}<p>Open configuration warnings: {{report.warnings}}</p>{{/if}}
{{#if report.timeline}}
<h2>Outages (chronological)</h2>
<table class="data"><tr><th>Start</th><th>End</th><th>Duration</th><th>Gateway</th></tr>
{{#each report.timeline}}<tr><td>{{from}}</td><td>{{to}}</td><td>{{duration}}</td><td>{{gateway}}</td></tr>{{/each}}</table>
{{/if}}
{{#if report.attachments}}<p class="muted">Attachments: {{report.attachments}}</p>{{/if}}
<p><a class="btn" href="{{dashboard.url}}">Open the web interface</a></p>
HTML,
            'text' => "{{report.title}}\nPeriod: {{report.period_label}} ({{timezone}})\n\nGateway availability:\n{{#each report.gateways}}- {{label}}: {{availability}}, {{outages}} outages, {{downtime}} downtime, data coverage {{coverage}}\n{{/each}}\n{{#if report.failover}}Failovers: {{report.failover.failovers}}, failbacks: {{report.failover.failbacks}}\n{{/if}}{{#if report.timeline}}\nOutages:\n{{#each report.timeline}}- {{from}} – {{to}} ({{duration}}) {{gateway}}\n{{/each}}{{/if}}\nUnknown periods are not counted as available.\n{{dashboard.url}}\n",
        ],
        'test' => [
            'subject' => '[TEST] {{app.name}} – test message via {{test.profile}}',
            'html' => '<p><span class="tag">TEST</span></p><h1>Test message</h1><p>This message was sent via the sending profile <strong>{{test.profile}}</strong> ({{test.method}}) at {{test.sent_at}}.</p><p class="muted">This is a test notification without a real event.</p>',
            'text' => "[TEST] Test message\nSending profile: {{test.profile}} ({{test.method}})\nTime: {{test.sent_at}}\nThis is a test notification without a real event.\n",
        ],
    ],
];
