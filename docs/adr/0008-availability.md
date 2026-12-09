# ADR-0008: Availability and coverage statistics

Status: accepted

For a period P:
* `known` = time covered by status observations (segments extended while consecutive
  observations are not further apart than the stale threshold) ∪ confirmed outage intervals.
* `down` = union of outage intervals and status segments in state `down`.
* `maintenance` = overlap with maintenance windows (reported separately; optionally excluded
  from SLA).
* `availability = (known − down) / known` (maintenance excluded from numerator and denominator
  when SLA exclusion is enabled).
* `coverage = known / |P|`.

Unknown time is never counted as available. Example: 99.95 % availability at 98.70 % coverage.
