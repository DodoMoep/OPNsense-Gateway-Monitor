-- Collector local buffer schema (SQLite, WAL mode).

-- Key/value store: identity, encrypted configuration, misc state.
CREATE TABLE kv (
    key        TEXT PRIMARY KEY,
    value      BLOB NOT NULL,
    updated_at TEXT NOT NULL
);

-- Outbound queue of observation records (ADR-0002). Records are deleted only after the
-- server durably acknowledged the batch that contained them.
CREATE TABLE records (
    seq          INTEGER PRIMARY KEY AUTOINCREMENT,
    record_id    TEXT NOT NULL UNIQUE,
    firewall_id  INTEGER NOT NULL,
    kind         TEXT NOT NULL,
    observed_at  TEXT NOT NULL,
    body         BLOB NOT NULL, -- gzip compressed JSON envelope
    size         INTEGER NOT NULL,
    batch_id     TEXT,
    created_at   TEXT NOT NULL
);
CREATE INDEX records_batch ON records(batch_id, seq);
CREATE INDEX records_observed ON records(observed_at);

-- Batches are persisted before sending so a re-send after a lost acknowledgement reuses the
-- same batch id (at-least-once, idempotent on the server).
CREATE TABLE batches (
    batch_id     TEXT PRIMARY KEY,
    created_at   TEXT NOT NULL,
    record_count INTEGER NOT NULL,
    attempts     INTEGER NOT NULL DEFAULT 0,
    last_error   TEXT,
    next_attempt TEXT
);

-- Log watermarks per firewall and stream (local firewall time).
CREATE TABLE log_state (
    firewall_id     INTEGER NOT NULL,
    stream          TEXT NOT NULL,
    watermark_local TEXT,
    updated_at      TEXT NOT NULL,
    PRIMARY KEY (firewall_id, stream)
);

-- Fingerprints of log rows already queued (avoids re-sending overlap windows).
CREATE TABLE sent_fingerprints (
    firewall_id INTEGER NOT NULL,
    fingerprint TEXT NOT NULL,
    local_ts    TEXT NOT NULL,
    PRIMARY KEY (firewall_id, fingerprint)
);
CREATE INDEX sent_fingerprints_ts ON sent_fingerprints(local_ts);

-- Last payload hash per endpoint (routes/config are only queued when changed or periodically).
CREATE TABLE poll_state (
    firewall_id  INTEGER NOT NULL,
    endpoint     TEXT NOT NULL,
    last_hash    TEXT,
    last_full_at TEXT,
    PRIMARY KEY (firewall_id, endpoint)
);

-- Explicit data loss (buffer limits, disk full) to be reported with the heartbeat.
CREATE TABLE gaps (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    firewall_id INTEGER,
    data_type   TEXT NOT NULL,
    from_ts     TEXT NOT NULL,
    to_ts       TEXT,
    reason      TEXT NOT NULL,
    reported_at TEXT
);

-- Completed manual re-imports to be reported with the heartbeat.
CREATE TABLE reimports (
    id          TEXT PRIMARY KEY,
    firewall_id INTEGER NOT NULL,
    done_at     TEXT NOT NULL,
    reported_at TEXT
);
