#!/usr/bin/env node
// One-off scaffolding helper used during initial development to create the simple
// Eloquent models consistently. Re-running overwrites only the files listed here.
import fs from 'node:fs';
import path from 'node:path';

const dir = path.resolve(process.argv[2] ?? 'server/app/Models');

const fw = { firewall: 'firewall_id' };
const models = [
  ['UserScope', 'user_scopes', { casts: {}, rel: [['user', 'belongsTo', 'User'], ['customer', 'belongsTo', 'Customer'], ['site', 'belongsTo', 'Site']] }],
  ['CollectorCredential', 'collector_credentials', { casts: { expires_at: 'datetime', used_at: 'datetime', revoked_at: 'datetime', last_used_at: 'datetime' }, rel: [['collector', 'belongsTo', 'Collector']], hidden: ['token_hash'] }],
  ['CollectorConfiguration', 'collector_configurations', { casts: { config: 'array', created_at: 'datetime', delivered_at: 'datetime', applied_at: 'datetime' }, rel: [['collector', 'belongsTo', 'Collector']], noTimestamps: true }],
  ['CollectorHeartbeat', 'collector_heartbeats', { casts: { payload: 'array', sent_at: 'datetime', received_at: 'datetime' }, rel: [['collector', 'belongsTo', 'Collector']], noTimestamps: true }],
  ['CollectorAvailability', 'collector_availability_history', { casts: { started_at: 'datetime', ended_at: 'datetime', last_observed_at: 'datetime' }, rel: [['collector', 'belongsTo', 'Collector']], noTimestamps: true }],
  ['CollectorBatch', 'collector_batches', { casts: { result: 'array', received_at: 'datetime', processed_at: 'datetime', oldest_observed_at: 'datetime', newest_observed_at: 'datetime' }, rel: [['collector', 'belongsTo', 'Collector']], noTimestamps: true }],
  ['FirewallCapability', 'firewall_capabilities', { casts: { checked_at: 'datetime' }, rel: [['firewall', 'belongsTo', 'Firewall']], noTimestamps: true, tenant: fw }],
  ['FirewallConfigurationSnapshot', 'firewall_configuration_snapshots', { casts: { payload: 'array', captured_at: 'datetime', last_seen_at: 'datetime', received_at: 'datetime' }, rel: [['firewall', 'belongsTo', 'Firewall']], noTimestamps: true, tenant: fw }],
  ['FirewallAvailability', 'firewall_availability_history', { casts: { started_at: 'datetime', ended_at: 'datetime', last_observed_at: 'datetime' }, rel: [['firewall', 'belongsTo', 'Firewall']], noTimestamps: true, tenant: fw }],
  ['SyncState', 'sync_states', { casts: { watermark_at: 'datetime', last_observed_at: 'datetime', last_success_at: 'datetime', last_attempt_at: 'datetime', next_attempt_at: 'datetime' }, rel: [['firewall', 'belongsTo', 'Firewall']], tenant: fw }],
  ['ImportRun', 'import_runs', { casts: { anomalies: 'array', started_at: 'datetime', finished_at: 'datetime', reached_watermark: 'boolean', reached_end: 'boolean', gap_detected: 'boolean' }, rel: [['firewall', 'belongsTo', 'Firewall']], noTimestamps: true, tenant: fw }],
  ['MonitoringRun', 'monitoring_runs', { casts: { observed_at: 'datetime', received_at: 'datetime' }, rel: [['firewall', 'belongsTo', 'Firewall']], noTimestamps: true, tenant: fw }],
  ['IngestedRecord', 'ingested_records', { casts: { observed_at: 'datetime', received_at: 'datetime' }, rel: [], noTimestamps: true, tenant: fw }],
  ['GatewayAddress', 'gateway_addresses', { casts: { first_seen_at: 'datetime', last_seen_at: 'datetime' }, rel: [['gateway', 'belongsTo', 'Gateway']], noTimestamps: true }],
  ['GatewayConfigurationSnapshot', 'gateway_configuration_snapshots', { casts: { config: 'array', changes: 'array', valid_from: 'datetime', valid_to: 'datetime' }, rel: [['gateway', 'belongsTo', 'Gateway']], noTimestamps: true }],
  ['GatewayGroupMember', 'gateway_group_members', { casts: { is_missing: 'boolean', tier: 'integer' }, rel: [['group', 'belongsTo', 'GatewayGroup', 'gateway_group_id'], ['gateway', 'belongsTo', 'Gateway']] }],
  ['GatewayGroupConfigurationSnapshot', 'gateway_group_configuration_snapshots', { casts: { config: 'array', changes: 'array', valid_from: 'datetime', valid_to: 'datetime' }, rel: [['group', 'belongsTo', 'GatewayGroup', 'gateway_group_id']], noTimestamps: true }],
  ['GatewayMeasurement', 'gateway_measurements', { casts: { measured_at: 'datetime', rtt_ms: 'float', rttd_ms: 'float', loss_pct: 'float' }, rel: [['gateway', 'belongsTo', 'Gateway']], noTimestamps: true }],
  ['GatewayStatusHistory', 'gateway_status_history', { casts: { started_at: 'datetime', ended_at: 'datetime', last_observed_at: 'datetime' }, rel: [['gateway', 'belongsTo', 'Gateway']], noTimestamps: true }],
  ['RoutingSnapshot', 'routing_snapshots', { casts: { default_routes: 'array', valid_from: 'datetime', valid_to: 'datetime', last_seen_at: 'datetime' }, rel: [['firewall', 'belongsTo', 'Firewall']], noTimestamps: true, tenant: fw }],
  ['RawLog', 'raw_logs', { casts: { logged_at: 'datetime', received_at: 'datetime', processed_at: 'datetime', timestamp_ambiguous: 'boolean' }, rel: [['firewall', 'belongsTo', 'Firewall'], ['importRun', 'belongsTo', 'ImportRun']], noTimestamps: true, tenant: fw }],
  ['GatewayOutage', 'gateway_outages', { casts: { started_at: 'datetime', start_lower_bound: 'datetime', ended_at: 'datetime', evidence: 'array' }, rel: [['gateway', 'belongsTo', 'Gateway'], ['firewall', 'belongsTo', 'Firewall'], ['startLog', 'belongsTo', 'RawLog', 'start_raw_log_id'], ['endLog', 'belongsTo', 'RawLog', 'end_raw_log_id']], tenant: fw }],
  ['FailoverEpisode', 'failover_episodes', { casts: { started_at: 'datetime', ended_at: 'datetime', path: 'array' }, rel: [['firewall', 'belongsTo', 'Firewall'], ['originGateway', 'belongsTo', 'Gateway', 'origin_gateway_id'], ['events', 'hasMany', 'FailoverEvent'], ['routeChanges', 'hasMany', 'RouteChange']], tenant: fw }],
  ['RouteChange', 'route_changes', { casts: { changed_at: 'datetime', down_gateways: 'array' }, rel: [['firewall', 'belongsTo', 'Firewall'], ['fromGateway', 'belongsTo', 'Gateway', 'from_gateway_id'], ['toGateway', 'belongsTo', 'Gateway', 'to_gateway_id'], ['rawLog', 'belongsTo', 'RawLog'], ['episode', 'belongsTo', 'FailoverEpisode', 'failover_episode_id']], tenant: fw }],
  ['FailoverEvent', 'failover_events', { casts: { started_at: 'datetime', ended_at: 'datetime', related_outage_ids: 'array' }, rel: [['episode', 'belongsTo', 'FailoverEpisode', 'failover_episode_id'], ['firewall', 'belongsTo', 'Firewall'], ['fromGateway', 'belongsTo', 'Gateway', 'from_gateway_id'], ['toGateway', 'belongsTo', 'Gateway', 'to_gateway_id'], ['routeChange', 'belongsTo', 'RouteChange']], tenant: fw }],
  ['DataGap', 'data_gaps', { casts: { started_at: 'datetime', ended_at: 'datetime', detected_at: 'datetime', reconstructable: 'boolean' }, rel: [['firewall', 'belongsTo', 'Firewall'], ['collector', 'belongsTo', 'Collector']], tenant: fw }],
  ['ConfigurationWarning', 'configuration_warnings', { casts: { context: 'array', first_detected_at: 'datetime', last_detected_at: 'datetime', resolved_at: 'datetime', acknowledged_at: 'datetime' }, rel: [['firewall', 'belongsTo', 'Firewall'], ['gateway', 'belongsTo', 'Gateway'], ['group', 'belongsTo', 'GatewayGroup', 'gateway_group_id']], tenant: fw }],
  ['NotificationDelivery', 'notification_deliveries', { casts: { scheduled_for: 'datetime', sent_at: 'datetime', payload: 'array' }, rel: [['rule', 'belongsTo', 'NotificationRule', 'notification_rule_id'], ['channel', 'belongsTo', 'NotificationChannel', 'notification_channel_id'], ['event', 'belongsTo', 'Event']] }],
  ['MaintenanceWindow', 'maintenance_windows', { casts: { starts_at: 'datetime', ends_at: 'datetime', suppress_notifications: 'boolean', exclude_from_sla: 'boolean' }, rel: [['customer', 'belongsTo', 'Customer'], ['site', 'belongsTo', 'Site'], ['firewall', 'belongsTo', 'Firewall'], ['gateway', 'belongsTo', 'Gateway']], tenant: { customer: 'customer_id', site: 'site_id' } }],
  ['AuditLog', 'audit_logs', { casts: { changes: 'array', created_at: 'datetime' }, rel: [['user', 'belongsTo', 'User']], noTimestamps: true, tenant: { customer: 'customer_id' } }],
  ['SystemRun', 'system_runs', { casts: { result: 'array', started_at: 'datetime', finished_at: 'datetime' }, rel: [], noTimestamps: true }],
];

for (const [name, table, opt] of models) {
  const uses = new Set(['Illuminate\\Database\\Eloquent\\Model']);
  const relTypes = { belongsTo: 'BelongsTo', hasMany: 'HasMany' };
  let body = '';
  for (const [method, type, related, fk] of opt.rel) {
    uses.add(`Illuminate\\Database\\Eloquent\\Relations\\${relTypes[type]}`);
    body += `\n    /** @return ${relTypes[type]}<${related}, $this> */\n    public function ${method}(): ${relTypes[type]}\n    {\n        return $this->${type}(${related}::class${fk ? `, '${fk}'` : ''});\n    }\n`;
  }
  let traits = '';
  let tenant = '';
  if (opt.tenant) {
    uses.add('App\\Models\\Concerns\\TenantScoped');
    traits = '    use TenantScoped;\n\n';
    const cols = Object.entries(opt.tenant).map(([k, v]) => `'${k}' => '${v}'`).join(', ');
    tenant = `\n    public static function tenantColumns(): array\n    {\n        return [${cols}];\n    }\n`;
  }
  const casts = Object.entries(opt.casts).map(([k, v]) => `        '${k}' => '${v}',`).join('\n');
  const php = `<?php

namespace App\\Models;

${[...uses].sort().map((u) => `use ${u};`).join('\n')}

class ${name} extends Model
{
${traits}    protected $table = '${table}';

    protected $guarded = ['id'];
${opt.hidden ? `\n    protected $hidden = [${opt.hidden.map((h) => `'${h}'`).join(', ')}];\n` : ''}${opt.noTimestamps ? '\n    public $timestamps = false;\n' : ''}
    protected $casts = [
${casts}
    ];
${tenant}${body}}
`;
  fs.writeFileSync(path.join(dir, `${name}.php`), php);
}
console.log(`generated ${models.length} models`);
