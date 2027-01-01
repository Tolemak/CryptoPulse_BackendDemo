#!/usr/bin/env bash
set -euo pipefail

image="$1"
cd "$(dirname "$0")/.."

docker build --target base -t cryptopulse-base container/php
docker build --provenance=false -f container/Dockerfile.app \
  --label "org.opencontainers.image.source=https://github.com/$GITHUB_REPOSITORY" \
  --label "org.opencontainers.image.revision=$GITHUB_SHA" \
  -t "$image:$GITHUB_SHA" -t "$image:latest" .
bash container/smoke.sh "$image:$GITHUB_SHA"
