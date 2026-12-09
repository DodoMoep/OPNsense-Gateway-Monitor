# ADR-0002: Unified ingestion envelope for direct and collector mode

Status: accepted

## Context
Direct monitoring (server polls OPNsense) and collector monitoring (collector polls locally and
pushes later) must produce identical results. Duplicated parsing logic would diverge.

## Decision
Both modes produce *observation records* with the same envelope:

```json
{"record_id":"uuid","firewall_id":12,"kind":"gateway_status","observed_at":"RFC3339 UTC",
 "endpoint":"/api/routes/gateway/status","http_status":200,"duration_ms":41,
 "error_class":null,"payload":{...verbatim OPNsense JSON...}}
```

Kinds: `gateway_status`, `routes`, `log_rows`, `gateway_config`, `routing_settings`,
`group_config`, `poll_error`. The collector validates responses (HTTP status, JSON, expected
structure) and performs log pagination/watermarking, but **all semantic parsing, event
processing, outage and failover detection happens on the server** in `App\Ingestion`.
Direct mode calls the same `IngestionService` in-process.

## Consequences
* One event processor and one set of parser tests.
* Collector updates are rarely required when OPNsense output changes.
* Records are idempotent by `record_id` and by natural keys (fingerprint, gateway+timestamp).
