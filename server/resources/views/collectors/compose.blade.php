# docker-compose.yml – {!! $collector->name !!} ({!! $collector->uuid !!})
# Pin the image to a fixed version in production.
services:
  collector:
    image: {!! $image !!}
    restart: unless-stopped
    environment:
      TZ: {!! $collector->site?->effectiveTimezone() ?? 'Europe/Berlin' !!}
      SERVER_URL: {!! $serverUrl !!}
      # One-time registration token (valid {!! config('ogm.collector.registration_token_ttl_hours') !!} h).
      # Afterwards the collector uses its own revocable credentials stored in /data.
      COLLECTOR_TOKEN: {!! $token !!}
      # Optional: custom CA for the server certificate
      # SERVER_CA_FILE: /run/secrets/server_ca
      # Recommended: data encryption key as Docker secret (32 bytes, base64)
      # COLLECTOR_ENCRYPTION_KEY_FILE: /run/secrets/collector_key
    volumes:
      - collector_data:/data
    read_only: true
    tmpfs:
      - /tmp
    security_opt:
      - no-new-privileges:true
    cap_drop:
      - ALL
    logging:
      driver: json-file
      options:
        max-size: "10m"
        max-file: "5"
volumes:
  collector_data:
