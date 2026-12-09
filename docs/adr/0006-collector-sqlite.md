# ADR-0006: Pure-Go SQLite for the collector

Status: accepted

The collector uses `modernc.org/sqlite` (pure Go, no CGO). This allows static
`CGO_ENABLED=0` builds for `linux/amd64` and `linux/arm64` from a single builder without
cross-compilers, and a distroless/static runtime image. WAL mode, `synchronous=FULL` for queue
commits, `busy_timeout` and explicit transactions are used. Performance is sufficient for the
expected write rate (a few records per firewall per 30 s).
