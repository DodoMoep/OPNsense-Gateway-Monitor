# ADR-0007: Collector secret storage

Status: accepted

* The registration token is only used once; afterwards the collector stores its identity and
  access token in SQLite, encrypted with AES-256-GCM.
* The 32-byte data key comes from `COLLECTOR_ENCRYPTION_KEY` / `COLLECTOR_ENCRYPTION_KEY_FILE`
  (Docker secret, recommended). If none is supplied the collector generates `/data/keys/data.key`
  with mode 0600. This protects against accidental disclosure (backups of the DB alone, logs) but
  not against an attacker with full access to the volume — documented in `docs/security.md`.
* OPNsense API credentials delivered by the server are stored in the encrypted configuration
  blob only and never logged.
* Access tokens are revocable and rotatable from the server UI; the server stores only SHA-256
  hashes of tokens.
