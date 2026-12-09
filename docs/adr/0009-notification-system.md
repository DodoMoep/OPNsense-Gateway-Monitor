# ADR-0009: Notification and reporting system (addendum)

Status: accepted

## Context

Version 1.0 sends one message per event and rule over two channel types: e-mail via the server-wide
Laravel mailer (`.env`) and signed webhooks. The addendum requires per-customer SMTP servers,
Microsoft Graph, recipients without user accounts, correlated incidents, templates, scheduled
reports, a delivery log with attempt history and honest delivery states.

## Decisions

### Transports and profiles

* `notification_channels` is replaced by **`mail_transport_profiles`** (method `smtp`, `graph`,
  `webhook`). Migration converts every channel: e-mail channels become recipients plus one
  recipient group per channel using the migrated global default profile; webhook channels become
  webhook profiles. Rules keep their targets. No parallel structure remains.
* A global default profile *“Server mail settings (.env)”* (`smtp`, `use_server_settings`) is
  created so existing installations keep sending without reconfiguration.
* All transports implement `App\Notifications\Transport\Transport::send(profile, message)` and
  return a `TransportResult` or throw a `TransportException` with a classification:
  `retryable`, `permanent`, `ambiguous` (request may have reached the server; delivery unknown),
  optional `retryAfter`.
* Credentials (SMTP password, Graph client secret, private key, webhook secret) are stored in the
  encrypted `config` column and are never returned to the browser; empty form fields keep the
  stored value.
* Profile resolution order: rule profile → customer default profile → global default profile.
  A fallback profile is used only if configured on the profile and only for failures that are
  *not* ambiguous (no double delivery from a fallback after an unclear send).

### Microsoft Graph

* OAuth 2.0 client credentials (secret or certificate with RS256 client assertion), token cached
  encrypted in the cache store until 5 minutes before expiry, re-requested once after HTTP 401.
* `POST /v1.0/users/{sender}/sendMail`; HTTP 202 = **accepted**, not delivered.
* 429/503/504 honour `Retry-After`; 400/403/404 are permanent (permission or mailbox problems
  are reported with Graph error code); connection errors after the request was sent are
  ambiguous.
* Inline attachments only (Graph limit ≈ 3 MB per request); larger reports fail with a clear error.

### Recipients and rule resolution

* Recipients and groups belong to a customer (or are global = internal, admin only).
  Assignments (`notification_recipient_assignments`) are shared by rules, escalation steps and
  report schedules: To/CC/BCC × recipient or group.
* Addresses are de-duplicated per message (To beats CC beats BCC).
* Global and specific rules: rules matching the same incident are processed from the most
  specific scope (gateway → gateway group → firewall → collector → site → customer → global).
  An address already covered by a more specific rule for the same incident and message kind is
  removed from less specific rules; deliveries without remaining recipients are stored as
  `suppressed` with reason `covered_by_more_specific_rule`. The delivery stores the resolution
  for traceability.

### Incidents and correlation

* Events stay unchanged in the history. Problem events are attached to a
  **`notification_incident`** per correlation scope (customer + firewall, or collector; failover
  episodes join the firewall incident). An incident is open until all its stateful problems are
  inactive (`ConditionChecker`).
* Messages per incident and rule: `initial` (after the correlation window, default 30 s, and the
  rule’s minimum duration; critical events immediately if the rule says so), `update` (new
  problem events after the initial message, debounced by the window), `repeat`, `escalation`
  (steps with own recipients), `resolved` (only if an initial message was accepted).
* Non-stateful events (configuration change, data gap, …) form single-event incidents that are
  resolved immediately (`notice`).
* Resolution summaries only use stored facts: outage intervals, failover episodes, route
  changes, current default route. Missing values are shown as “unknown”, never estimated.

### Offline review

Historical events (received late) are not sent individually. When no further historical events
arrived for a quiet period (default 5 min) and the collector backlog is empty (or a maximum
wait elapsed, then marked *incomplete*), one `offline_review` incident per firewall is created
with the chronology, counts, outages, failovers, non-reconstructable gaps and current state.

### Templates

* Built-in default templates (subject, HTML, text; de/en) live in
  `resources/notification-templates`. Database rows override them per customer and language
  with version history; *reset* deactivates the override.
* Rendering uses a restricted engine: `{{ path.to.value }}` (HTML-escaped in HTML parts),
  `{{#if path}}…{{/if}}`, `{{#each path}}…{{/each}}`. No PHP, Blade, functions or includes.
  Unknown placeholders render empty and are reported by the preview.
* Subjects are single-line (CR/LF removed) to prevent header injection; addresses are validated.

### Delivery log

* `notification_deliveries` is extended: profile, method, incident, recipients, message id,
  external request id, HTTP status, statuses `pending, queued, sending, accepted, failed,
  retry_scheduled, delivery_unknown, cancelled, suppressed` (former `sent` → `accepted`).
* Every attempt is stored in `notification_delivery_attempts`.
* Full message bodies are stored only if enabled, with a retention period.
* `delivery_unknown` is never retried automatically; an operator may resend explicitly.

### Reports

`report_schedules` + `report_runs`; generated in a separate `reports` queue by the existing
worker; HTML in the mail body, optional PDF (Dompdf, inside the container) and CSV attachments
stored temporarily under `storage/app/private/reports` and removed by retention.

### Queues

Queues `notifications` and `reports` on the existing Redis worker. Jobs are idempotent (state
checked in the database before sending, row lock while sending), exponential backoff, per-profile
rate limit. Monitoring queues (`polling`) are listed first so they are never blocked.

## Consequences

* Existing rules and channels continue to work after the migration; e-mail now goes through the
  migrated default profile.
* The old `NotificationChannel` model, its routes and pivot table are removed.
