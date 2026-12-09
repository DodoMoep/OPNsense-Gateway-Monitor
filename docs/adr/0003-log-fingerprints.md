# ADR-0003: Log fingerprints and deduplication

Status: accepted

## Context
`rnum` is a row number relative to the newest entry and therefore not stable. OPNsense can log
identical lines in the same second (same process, PID and text) that are genuinely different
events.

## Decision
`fingerprint = sha256(firewall_id ␟ log_type ␟ timestamp ␟ facility ␟ severity ␟ process_name ␟ pid ␟ line ␟ occurrence)`
where `␟` is U+001F and `occurrence` is the 1-based index of identical base tuples inside one
fetched window. To keep occurrence numbers stable across overlapping windows, rows whose
timestamp equals the *oldest* timestamp of a window are discarded unless the window reached the
end of the available log (they will be fully contained in the next, older window or in the next
incremental run thanks to the overlap).

## Limitations
If OPNsense returns a different number of identical lines for the same second in two windows
(e.g. log rotation in the middle of that second), occurrence numbering can differ and a duplicate
or a missing row is possible for that single second. This is documented in `docs/limitations.md`.

## Observed pagination behaviour (OPNsense 26.7, fixtures `*_limit_100`, `*_page_2/3`)
Page 1 returns rows `rnum 1..100`, page 2 returns `rnum 100..199`, page 3 `rnum 200..299`.
The last row of page 1 is therefore repeated as first row of page 2; later pages are contiguous.
The pager removes the head of a page that repeats the tail of the previous page. Overlap larger
than this single row (or on later pages) is recorded as `page_shift` anomaly (new log lines
arrived during the import).
