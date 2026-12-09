# ADR-0004: Interpretation of log timestamps

Status: accepted

## Context
`/api/diagnostics/log/core/*` returns timestamps such as `2026-12-09T07:57:30` without offset.
Fixture evidence (`configctl` line with epoch) shows they are local firewall time.

## Decision
* The raw timestamp string is stored unchanged (`local_timestamp`).
* The server converts it to UTC using the firewall time zone (fallback: site, customer, app).
* During the DST fall-back hour the local time is ambiguous. Rows are processed newest-first
  (`rnum` ascending); the converter chooses the offset that keeps UTC timestamps monotonically
  non-increasing and flags `timestamp_ambiguous`. Non-existent times (spring-forward gap) are
  shifted forward and flagged.
* Incremental imports compare raw local strings against the watermark minus an overlap of
  **75 minutes**, which covers the 60-minute DST shift. Deduplication makes the overlap free of
  side effects.
* `valid_from` is not used because OPNsense 26.7 ignores it (fixture `*_time_candidate`).
