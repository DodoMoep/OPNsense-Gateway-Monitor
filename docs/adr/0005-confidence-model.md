# ADR-0005: Confidence model

Status: accepted

Every outage, route change, failover step and event carries `confidence`:

| Value | Meaning | Example |
|---|---|---|
| `confirmed` | Directly evidenced by a firewall log line or status reading | `ALERT ... Alarm: loss -> down`, `ROUTING: setting inet default route to X` |
| `derived` | Computed from confirmed facts by documented rules | Default route change seen only in routing-table snapshots; active group tier |
| `assumed` | Heuristic interpretation | Failover classification without an accompanying alarm |
| `unknown` | Not determinable | Gateway state while the firewall is unreachable |

Rules:
* Unreachability of a firewall never produces a gateway outage.
* A default-route change is not proof that traffic flowed through the new gateway.
* Gateway-group tiers are always `derived`; policy-based routing traffic is never `confirmed`.
* `keeping inet default route` is a confirmation of the current route, not a change.
