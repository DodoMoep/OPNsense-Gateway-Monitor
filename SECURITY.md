# Security Policy

## Reporting a vulnerability

Please report vulnerabilities privately via GitHub Security Advisories
("Report a vulnerability" on the repository's Security tab). Do not open public issues for
security problems. You will receive an acknowledgement within 7 days.

## Supported versions

Only the latest minor release receives security fixes.

## Security design (summary)

* Read-only OPNsense access with a dedicated API user and minimal privileges
  (see `docs/opnsense-api.md`); the application never changes firewall configuration.
* API credentials encrypted at rest (Laravel encryption with `APP_KEY`), never logged or exported.
* TLS verification on by default, custom CA per firewall, insecure mode only explicitly per firewall.
* No credential forwarding on redirects (redirects are not followed).
* SSRF protection for firewall and webhook targets (blocks loopback, link-local/cloud metadata,
  multicast, non-HTTP schemes; DNS results pinned).
* Strict tenant isolation in every query, API and export; 404 for foreign objects.
* Collectors: outbound HTTPS only, individual revocable and rotatable tokens (only hashes
  stored server-side), AES-256-GCM encrypted local secrets, non-root distroless container,
  no Docker socket, no remote command execution.
* Sessions: secure/HttpOnly/SameSite cookies, CSRF protection, login rate limiting, optional TOTP 2FA,
  strict Content-Security-Policy without inline scripts.

Details: `docs/security.md`.
