#!/usr/bin/env node
// Source of the grouped translation files (lang/{de,en}/*.php). Run after changes:
//   node scripts/dev/translations.mjs server/lang
import fs from 'node:fs';
import path from 'node:path';

const out = path.resolve(process.argv[2] ?? 'server/lang');

// [key, de, en]
const groups = {
  state: [
    ['online', 'Online', 'Online'], ['degraded', 'Beeinträchtigt', 'Degraded'], ['high_latency', 'Hohe Latenz', 'High latency'],
    ['packet_loss', 'Paketverlust', 'Packet loss'], ['down', 'Ausgefallen', 'Down'], ['disabled', 'Deaktiviert', 'Disabled'],
    ['monitoring_disabled', 'Monitoring aus', 'Monitoring disabled'], ['unknown', 'Unbekannt', 'Unknown'], ['stale', 'Veraltet', 'Stale'],
    ['reachable', 'Erreichbar', 'Reachable'], ['unreachable', 'Nicht erreichbar', 'Unreachable'], ['api_error', 'API-Fehler', 'API error'],
    ['active', 'Aktiv', 'Active'], ['inactive', 'Inaktiv', 'Inactive'], ['pending', 'Ausstehend', 'Pending'], ['revoked', 'Widerrufen', 'Revoked'],
    ['online_sync', 'Online', 'Online'], ['offline', 'Offline', 'Offline'], ['synchronizing', 'Synchronisiert', 'Synchronizing'],
    ['ok', 'OK', 'OK'], ['failed', 'Fehler', 'Failed'], ['supported', 'Unterstützt', 'Supported'], ['open', 'Offen', 'Open'], ['closed', 'Geschlossen', 'Closed'],
  ],
  confidence: [
    ['confirmed', 'bestätigt', 'confirmed'], ['derived', 'abgeleitet', 'derived'], ['assumed', 'Vermutung', 'assumed'], ['unknown', 'unbekannt', 'unknown'],
  ],
  confidence_help: [
    ['confirmed', 'Direkt durch Logzeile oder Statusmessung der Firewall belegt', 'Directly evidenced by a firewall log line or status reading'],
    ['derived', 'Nach dokumentierten Regeln aus bestätigten Fakten berechnet', 'Computed from confirmed facts by documented rules'],
    ['assumed', 'Heuristische Einschätzung ohne direkten Nachweis', 'Heuristic interpretation without direct evidence'],
    ['unknown', 'Nicht bestimmbar', 'Not determinable'],
  ],
  event: [
    ['gateway_down', 'Gateway ausgefallen', 'Gateway down'], ['gateway_recovered', 'Gateway wiederhergestellt', 'Gateway recovered'],
    ['gateway_degraded', 'Gateway beeinträchtigt', 'Gateway degraded'], ['gateway_high_latency', 'Hohe Latenz', 'High latency'],
    ['gateway_packet_loss', 'Paketverlust', 'Packet loss'], ['default_route_changed', 'Default-Route geändert', 'Default route changed'],
    ['failover', 'Failover', 'Failover'], ['failback', 'Failback', 'Failback'], ['all_monitored_gateways_down', 'Alle überwachten Gateways ausgefallen', 'All monitored gateways down'],
    ['firewall_unreachable', 'Firewall nicht erreichbar', 'Firewall unreachable'], ['firewall_recovered', 'Firewall wieder erreichbar', 'Firewall recovered'],
    ['collector_offline', 'Collector offline', 'Collector offline'], ['collector_online', 'Collector online', 'Collector online'],
    ['collector_synchronizing', 'Collector synchronisiert', 'Collector synchronizing'], ['configuration_changed', 'Konfiguration geändert', 'Configuration changed'],
    ['configuration_warning', 'Konfigurationswarnung', 'Configuration warning'], ['data_gap', 'Datenlücke', 'Data gap'],
  ],
  severity: [['info', 'Info', 'Info'], ['warning', 'Warnung', 'Warning'], ['critical', 'Kritisch', 'Critical']],
  mode: [['direct', 'Direct Monitoring', 'Direct monitoring'], ['collector', 'Collector Monitoring', 'Collector monitoring']],
  tab: [
    ['overview', 'Übersicht', 'Overview'], ['gateways', 'Gateways', 'Gateways'], ['groups', 'Gruppen', 'Groups'], ['routing', 'Routing-Tabelle', 'Routing table'],
    ['measurements', 'Messwerte', 'Measurements'], ['outages', 'Ausfälle', 'Outages'], ['failover', 'Failover', 'Failover'], ['events', 'Ereignisse', 'Events'],
    ['configuration', 'Konfiguration', 'Configuration'], ['sync', 'Synchronisierung', 'Synchronization'], ['diagnostics', 'API-Diagnose', 'API diagnostics'],
  ],
  capability: [
    ['gateway_status', 'Gateway-Status', 'Gateway status'], ['routes', 'Routing-Tabelle', 'Routing table'], ['gateway_log', 'Gateway-Log', 'Gateway log'],
    ['system_log', 'System-Log', 'System log'], ['gateway_config', 'Gateway-Konfiguration', 'Gateway configuration'],
    ['routing_settings', 'Routing-Einstellungen', 'Routing settings'], ['group_config', 'Gateway-Gruppen', 'Gateway groups'],
    ['collector_heartbeat', 'Collector-Heartbeat', 'Collector heartbeat'], ['collector_config_check', 'Collector-Konfigurationsprüfung', 'Collector configuration check'],
  ],
  capstatus: [
    ['supported', 'Unterstützt', 'Supported'], ['unsupported', 'Nicht unterstützt (404)', 'Not supported (404)'], ['auth_error', 'Authentifizierung fehlgeschlagen', 'Authentication failed'],
    ['forbidden', 'Keine Berechtigung', 'Forbidden'], ['tls_error', 'TLS-Fehler', 'TLS error'], ['network_error', 'Netzwerkfehler', 'Network error'],
    ['timeout', 'Zeitüberschreitung', 'Timeout'], ['format_error', 'Ungültiges Format', 'Invalid format'], ['server_error', 'Serverfehler', 'Server error'],
    ['rate_limited', 'Rate-Limit', 'Rate limited'], ['redirect', 'Weiterleitung (nicht gefolgt)', 'Redirect (not followed)'], ['api_error', 'API-Fehler', 'API error'],
    ['blocked_target', 'Ziel blockiert', 'Target blocked'], ['config_error', 'Konfiguration unvollständig', 'Configuration incomplete'], ['unknown', 'Unbekannt', 'Unknown'],
  ],
  class: [
    ['failover', 'Failover', 'Failover'], ['failback', 'Failback', 'Failback'], ['switch', 'Wechsel in Episode', 'Switch within episode'],
    ['unclassified', 'Nicht klassifiziert', 'Unclassified'], ['initial', 'Initial', 'Initial'], ['unchanged', 'Unverändert', 'Unchanged'],
  ],
  source: [
    ['system_log', 'System-Log', 'System log'], ['routing_table', 'Routing-Tabelle', 'Routing table'], ['gateway_log', 'Gateway-Log', 'Gateway log'],
    ['status', 'Statusabfrage', 'Status reading'],
  ],
  episode: [['open', 'Aktiv', 'Active'], ['closed', 'Abgeschlossen', 'Completed']],
  groupstate: [
    ['ok', 'Primärer Tier aktiv', 'Primary tier active'], ['failover_active', 'Ersatz-Tier aktiv', 'Fallback tier active'],
    ['unavailable', 'Kein Mitglied verfügbar', 'No member available'], ['unknown', 'Unbekannt', 'Unknown'],
  ],
  trigger: [
    ['down', 'Mitglied ausgefallen', 'Member down'], ['downloss', 'Paketverlust', 'Packet loss'], ['downlatency', 'Hohe Latenz', 'High latency'],
    ['downlosslatency', 'Paketverlust und hohe Latenz', 'Packet loss and high latency'],
  ],
  conn: [
    ['fiber', 'Glasfaser', 'Fiber'], ['dsl', 'DSL', 'DSL'], ['cable', 'Kabel', 'Cable'], ['lte', 'LTE', 'LTE'], ['5g', '5G', '5G'],
    ['leased_line', 'Standleitung', 'Leased line'], ['satellite', 'Satellit', 'Satellite'], ['other', 'Sonstige', 'Other'],
  ],
  addr: [['gateway_ip', 'Gateway-IP', 'Gateway IP'], ['monitor_ip', 'Monitoring-IP', 'Monitor IP'], ['name', 'Name', 'Name']],
  range: [
    ['1h', '1 Stunde', '1 hour'], ['24h', '24 Stunden', '24 hours'], ['7d', '7 Tage', '7 days'], ['30d', '30 Tage', '30 days'], ['90d', '90 Tage', '90 days'],
    ['month', 'Aktueller Monat', 'Current month'], ['year', 'Aktuelles Jahr', 'Current year'], ['custom', 'Benutzerdefiniert', 'Custom'],
  ],
  role: [
    ['super-admin', 'Super-Administrator', 'Super administrator'], ['admin', 'Administrator', 'Administrator'], ['operator', 'Operator', 'Operator'],
    ['viewer', 'Viewer', 'Viewer'], ['customer-viewer', 'Kunden-Viewer', 'Customer viewer'],
  ],
  theme: [['auto', 'Automatisch', 'Automatic'], ['light', 'Hell', 'Light'], ['dark', 'Dunkel', 'Dark']],
  threshold: [
    ['latencylow', 'Latenz unten (ms)', 'Latency low (ms)'], ['latencyhigh', 'Latenz oben (ms)', 'Latency high (ms)'],
    ['losslow', 'Paketverlust unten (%)', 'Packet loss low (%)'], ['losshigh', 'Paketverlust oben (%)', 'Packet loss high (%)'],
    ['interval', 'Probe-Intervall (s)', 'Probe interval (s)'], ['time_period', 'Auswertungszeitraum (s)', 'Time period (s)'],
    ['loss_interval', 'Loss Interval (s)', 'Loss interval (s)'], ['data_length', 'Data Length (Bytes)', 'Data length (bytes)'],
  ],
  warning: [
    ['gateway_not_in_configuration', 'Gateway :gateway erscheint im Status, aber nicht in der Konfiguration', 'Gateway :gateway appears in status but not in configuration'],
    ['monitoring_disabled', 'Monitoring für :gateway ist deaktiviert', 'Monitoring of :gateway is disabled'],
    ['monitor_ip_missing', 'Keine Monitoring-IP für :gateway konfiguriert (Gateway-Adresse wird überwacht)', 'No monitor IP configured for :gateway (gateway address is monitored)'],
    ['ambiguous_gateway_name', 'Gateway-Name :gateway ist mehrdeutig (:count Einträge)', 'Gateway name :gateway is ambiguous (:count entries)'],
    ['ambiguous_gateway_ip', 'Gateway-IP :ip wird von mehreren Gateways verwendet: :gateways', 'Gateway IP :ip is used by several gateways: :gateways'],
    ['group_member_missing', 'Gruppe :group verweist in Tier :tier auf nicht vorhandenes Gateway :gateway', 'Group :group references missing gateway :gateway in tier :tier'],
    ['group_member_disabled', 'Gruppe :group: Mitglied :gateway (Tier :tier) ist deaktiviert oder inaktiv', 'Group :group: member :gateway (tier :tier) is disabled or inactive'],
    ['group_member_unmonitored', 'Gruppe :group: Mitglied :gateway (Tier :tier) wird nicht überwacht', 'Group :group: member :gateway (tier :tier) is not monitored'],
    ['group_without_members', 'Gruppe :group hat keine Mitglieder', 'Group :group has no members'],
    ['group_without_available_members', 'Gruppe :group hat keine verfügbaren Mitglieder', 'Group :group has no available members'],
    ['configuration_stale', 'Konfiguration veraltet (zuletzt gelesen :last_seen)', 'Configuration is stale (last read :last_seen)'],
  ],
  setting: [
    ['ogm_retention_measurements_days', 'Hochauflösende Messwerte (Tage)', 'High-resolution measurements (days)'],
    ['ogm_retention_hourly_months', 'Stündliche Statistik (Monate)', 'Hourly statistics (months)'],
    ['ogm_retention_daily_years', 'Tägliche Statistik (Jahre)', 'Daily statistics (years)'],
    ['ogm_retention_raw_logs_days', 'Rohlogs (Tage)', 'Raw logs (days)'],
    ['ogm_retention_heartbeats_days', 'Heartbeats (Tage)', 'Heartbeats (days)'],
    ['ogm_state_historical_threshold_seconds', 'Als historisch gilt Verzögerung über (s)', 'Treat as historical when delayed more than (s)'],
    ['ogm_state_failover_correlation_seconds', 'Korrelationsfenster Failover (s)', 'Failover correlation window (s)'],
    ['ogm_statistics_sla_exclude_maintenance', 'Wartungsfenster aus SLA ausnehmen', 'Exclude maintenance windows from SLA'],
    ['ogm_logs_initial_lookback_days', 'Initialer Lognachimport (Tage)', 'Initial log import (days)'],
  ],
  ui: [['saved', 'Gespeichert.', 'Saved.'], ['deleted', 'Gelöscht.', 'Deleted.']],
  firewalls: [
    ['test_done', 'Verbindungstest abgeschlossen.', 'Connection test completed.'],
    ['import_requested', 'Nachimport angefordert.', 'Historical import requested.'],
    ['rebuild_requested', 'Neuberechnung angefordert.', 'Rebuild requested.'],
    ['collector_customer_mismatch', 'Der Collector gehört nicht zum Kunden des Standorts.', 'The collector does not belong to the customer of the site.'],
    ['target_blocked', 'Ziel nicht erlaubt (:reason).', 'Target not allowed (:reason).'],
    ['invalid_ca', 'Ungültiges CA-Zertifikat (PEM erwartet).', 'Invalid CA certificate (PEM expected).'],
  ],
  collectors: [
    ['rotation_requested', 'Rotation angefordert; der Collector holt beim nächsten Heartbeat neue Zugangsdaten.', 'Rotation requested; the collector fetches new credentials with its next heartbeat.'],
    ['revoked', 'Alle Zugangsdaten widerrufen.', 'All credentials revoked.'],
  ],
  notifications: [
    ['test_queued', 'Testbenachrichtigung eingereiht.', 'Test notification queued.'],
    ['invalid_recipient', 'Ungültiger Empfänger: :address', 'Invalid recipient: :address'],
  ],
  profile: [['2fa_enabled', 'Zwei-Faktor-Authentifizierung aktiviert.', 'Two-factor authentication enabled.'], ['2fa_disabled', 'Zwei-Faktor-Authentifizierung deaktiviert.', 'Two-factor authentication disabled.']],
  users: [['scope_required', 'Mindestens ein Kunde oder Standort muss zugeordnet werden.', 'At least one customer or site must be assigned.']],
  auth: [
    ['failed', 'Diese Zugangsdaten sind ungültig.', 'These credentials do not match our records.'],
    ['password', 'Das Passwort ist falsch.', 'The provided password is incorrect.'],
    ['throttle', 'Zu viele Anmeldeversuche. Bitte in :seconds Sekunden erneut versuchen.', 'Too many login attempts. Please try again in :seconds seconds.'],
    ['two_factor_invalid', 'Ungültiger Code.', 'Invalid code.'],
    ['disabled', 'Dieses Konto ist deaktiviert.', 'This account is disabled.'],
  ],
  passwords: [
    ['reset', 'Das Passwort wurde zurückgesetzt.', 'Your password has been reset.'],
    ['sent', 'Link zum Zurücksetzen wurde gesendet.', 'We have emailed your password reset link.'],
    ['sent_generic', 'Falls ein Konto existiert, wurde ein Link versendet.', 'If an account exists, a reset link has been sent.'],
    ['throttled', 'Bitte warten Sie, bevor Sie es erneut versuchen.', 'Please wait before retrying.'],
    ['token', 'Der Link zum Zurücksetzen ist ungültig.', 'This password reset token is invalid.'],
    ['user', 'Kein Benutzer mit dieser E-Mail-Adresse gefunden.', "We can't find a user with that email address."],
  ],
};

const esc = (s) => s.replace(/\\/g, '\\\\').replace(/'/g, "\\'");
for (const [lang, idx] of [['de', 1], ['en', 2]]) {
  fs.mkdirSync(path.join(out, lang), { recursive: true });
  for (const [group, entries] of Object.entries(groups)) {
    const lines = entries.map((e) => `    '${esc(e[0])}' => '${esc(e[idx])}',`).join('\n');
    fs.writeFileSync(path.join(out, lang, `${group}.php`), `<?php\n\n// Generated by scripts/dev/translations.mjs – edit there.\nreturn [\n${lines}\n];\n`);
  }
}
console.log(`wrote ${Object.keys(groups).length} groups for de/en`);
