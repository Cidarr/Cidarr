# syntax=docker/dockerfile:1

ARG AMD64_DIGEST
ARG ARM64_DIGEST

FROM ghcr.io/cidarr/cidarr@${AMD64_DIGEST} AS amd64

FROM ghcr.io/cidarr/cidarr@${ARM64_DIGEST} AS arm64

FROM ${TARGETARCH}

# An image can't contain its own digest, so it gets the digest of the image it is made from.
# Cidarr copies that one to Cloudflare, which only runs amd64.
ARG AMD64_DIGEST
ENV CIDARR_IMAGE_DIGEST=${AMD64_DIGEST}
