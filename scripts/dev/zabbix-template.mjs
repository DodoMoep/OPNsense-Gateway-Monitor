#!/usr/bin/env node
// Generates integrations/zabbix/ogm_zabbix_template.yaml (Zabbix 7.0 export format).
// UUIDs are derived deterministically from the item keys so re-generation is stable.
import crypto from 'node:crypto';
import fs from 'node:fs';

const T = 'OPNsense Gateway Monitor by HTTP';
const uuid = (s) => crypto.createHash('md5').update('ogm:' + s).digest('hex');

const dependent = [
  // key, name, jsonpath, units, trigger [expr suffix, priority, name]
  ['ogm.firewalls.total', 'Firewalls total', '$.data.firewalls_total', '', null],
  ['ogm.firewalls.unreachable', 'Firewalls unreachable', '$.data.firewalls_unreachable', '', ['>0', 'HIGH', 'OGM: {ITEM.LASTVALUE} firewall(s) unreachable']],
  ['ogm.gateways.total', 'Gateways total', '$.data.gateways_total', '', null],
  ['ogm.gateways.down', 'Gateways down', '$.data.gateways_down', '', ['>0', 'AVERAGE', 'OGM: {ITEM.LASTVALUE} gateway(s) down']],
  ['ogm.gateways.unknown', 'Gateways unknown/stale', '$.data.gateways_unknown', '', ['>0', 'WARNING', 'OGM: {ITEM.LASTVALUE} gateway(s) without current data']],
  ['ogm.outages.open', 'Open outages', '$.data.outages_open', '', null],
  ['ogm.failover.open', 'Active failover episodes', '$.data.failover_episodes_open', '', ['>0', 'WARNING', 'OGM: {ITEM.LASTVALUE} active failover episode(s)']],
  ['ogm.warnings.open', 'Open configuration warnings', '$.data.warnings_open', '', ['>0', 'INFO', 'OGM: {ITEM.LASTVALUE} configuration warning(s)']],
  ['ogm.collectors.total', 'Collectors total', '$.data.collectors_total', '', null],
  ['ogm.collectors.offline', 'Collectors offline', '$.data.collectors_offline', '', ['>0', 'HIGH', 'OGM: {ITEM.LASTVALUE} collector(s) offline']],
  ['ogm.collectors.pending', 'Collector records pending sync', '$.data.collector_pending_records', '', ['>{$OGM.PENDING.MAX}', 'WARNING', 'OGM: large collector backlog ({ITEM.LASTVALUE} records)']],
  ['ogm.server.scheduler', 'Scheduler running', '$.data.server.scheduler_ok', '', null, 'BOOL'],
  ['ogm.server.failed_jobs', 'Failed queue jobs', '$.data.server.failed_jobs', '', ['>0', 'WARNING', 'OGM: {ITEM.LASTVALUE} failed queue job(s)']],
  ['ogm.server.last_poll_age', 'Age of last poll/sync record', '$.data.server.last_poll_age_seconds', 's', ['>{$OGM.POLL.AGE.MAX}', 'HIGH', 'OGM: no monitoring data received for {ITEM.LASTVALUE}']],
];

let y = `zabbix_export:
  version: '7.0'
  template_groups:
    - uuid: ${uuid('group')}
      name: Templates/Applications
  templates:
    - uuid: ${uuid('template')}
      template: '${T}'
      name: '${T}'
      description: |
        Monitors the central OPNsense Gateway Monitor server from outside (brief section 18/24).
        Required macros: {$OGM.URL} (e.g. https://monitor.example.com) and {$OGM.TOKEN}
        (API token of a super administrator with ability "read"; other users only see their tenants
        and get no server internals).
      vendor:
        name: OPNsense Gateway Monitor
        version: 1.0.0
      groups:
        - name: Templates/Applications
      items:
        - uuid: ${uuid('ogm.ready')}
          name: 'OGM: Readiness HTTP status'
          type: HTTP_AGENT
          key: ogm.ready
          delay: 1m
          history: 7d
          value_type: UNSIGNED
          url: '{$OGM.URL}/health/ready'
          retrieve_mode: HEADERS
          output_format: RAW
          status_codes: ''
          preprocessing:
            - type: REGEX
              parameters:
                - 'HTTP\\/[0-9.]+ ([0-9]{3})'
                - '\\1'
          tags:
            - tag: component
              value: health
          triggers:
            - uuid: ${uuid('trigger:ogm.ready')}
              expression: 'last(/${T}/ogm.ready)<>200'
              name: 'OGM: server not ready (HTTP {ITEM.LASTVALUE})'
              priority: DISASTER
            - uuid: ${uuid('trigger:ogm.ready.nodata')}
              expression: 'nodata(/${T}/ogm.ready,5m)=1'
              name: 'OGM: readiness endpoint not reachable'
              priority: DISASTER
        - uuid: ${uuid('ogm.summary')}
          name: 'OGM: Summary (raw)'
          type: HTTP_AGENT
          key: ogm.summary
          delay: 1m
          history: '0'
          value_type: TEXT
          url: '{$OGM.URL}/api/v1/system/summary'
          headers:
            - name: Authorization
              value: 'Bearer {$OGM.TOKEN}'
            - name: Accept
              value: application/json
          tags:
            - tag: component
              value: raw
          triggers:
            - uuid: ${uuid('trigger:ogm.summary.nodata')}
              expression: 'nodata(/${T}/ogm.summary,10m)=1'
              name: 'OGM: API summary not available (token or server problem)'
              priority: HIGH
`;
for (const [key, name, path, units, trigger, type] of dependent) {
  y += `        - uuid: ${uuid(key)}
          name: 'OGM: ${name}'
          type: DEPENDENT
          key: ${key}
          delay: '0'
          history: 30d
          value_type: UNSIGNED
${units ? `          units: ${units}\n` : ''}          preprocessing:
            - type: JSONPATH
              parameters:
                - '${path}'
${type === 'BOOL' ? `            - type: BOOL_TO_DECIMAL
              parameters:
                - ''
` : ''}          master_item:
            key: ogm.summary
          tags:
            - tag: component
              value: monitoring
`;
  if (trigger) {
    y += `          triggers:
            - uuid: ${uuid('trigger:' + key)}
              expression: 'last(/${T}/${key})${trigger[0]}'
              name: '${trigger[2]}'
              priority: ${trigger[1]}
`;
  }
  if (key === 'ogm.server.scheduler') {
    y += `          triggers:
            - uuid: ${uuid('trigger:' + key)}
              expression: 'last(/${T}/${key})=0'
              name: 'OGM: scheduler not running'
              priority: HIGH
`;
  }
}
y += `      macros:
        - macro: '{$OGM.URL}'
          value: 'https://monitor.example.com'
        - macro: '{$OGM.TOKEN}'
          type: SECRET_TEXT
          description: 'API token (Profile -> API tokens, ability "read")'
        - macro: '{$OGM.PENDING.MAX}'
          value: '100000'
        - macro: '{$OGM.POLL.AGE.MAX}'
          value: '300'
`;
fs.mkdirSync('integrations/zabbix', { recursive: true });
fs.writeFileSync('integrations/zabbix/ogm_zabbix_template.yaml', y);
console.log('written');
