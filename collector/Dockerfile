# syntax=docker/dockerfile:1.7
# OPNsense Gateway Monitor – collector. Static, CGO-free build (pure-Go SQLite) for
# linux/amd64 and linux/arm64, distroless non-root runtime without shell.

FROM --platform=$BUILDPLATFORM golang:1.27-alpine AS build
ARG TARGETOS
ARG TARGETARCH
ARG VERSION=dev
WORKDIR /src
COPY go.mod go.sum ./
RUN go mod download && go mod verify
COPY . .
RUN CGO_ENABLED=0 GOOS=$TARGETOS GOARCH=$TARGETARCH \
    go build -trimpath -buildvcs=false -ldflags "-s -w -X main.version=${VERSION}" -o /out/ogm-collector ./cmd/ogm-collector \
    && mkdir -p /out/data

FROM gcr.io/distroless/static-debian12:nonroot
ARG VERSION=dev
ARG VCS_REF=unknown
LABEL org.opencontainers.image.title="opnsense-gateway-monitor-collector" \
      org.opencontainers.image.description="OPNsense Gateway Monitor – decentral collector with offline buffer" \
      org.opencontainers.image.source="https://github.com/DodoMoep/OPNsense-Gateway-Monitor" \
      org.opencontainers.image.licenses="MIT" \
      org.opencontainers.image.version="${VERSION}" \
      org.opencontainers.image.revision="${VCS_REF}"
COPY --from=build /out/ogm-collector /usr/local/bin/ogm-collector
COPY --from=build --chown=65532:65532 /out/data /data
ENV DATA_DIR=/data
USER 65532:65532
VOLUME ["/data"]
HEALTHCHECK --interval=30s --timeout=5s --start-period=60s --retries=3 CMD ["/usr/local/bin/ogm-collector", "healthcheck"]
ENTRYPOINT ["/usr/local/bin/ogm-collector"]
CMD ["run"]
