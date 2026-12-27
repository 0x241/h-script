#!/bin/sh
# Component checks execute installed code from the candidate, not a source bind.
set -eu
set +x
umask 077
: "${CANDIDATE_REF:?}" "${CANDIDATE_DIGEST:?}" "${CI_COMMIT_SHA:?}"
printf '%s\n' "$CANDIDATE_DIGEST" | grep -Eq '^sha256:[a-f0-9]{64}$'
component_root=$(pwd)
component_credentials=$(mktemp -d)
trap 'rm -rf -- "$component_credentials"' EXIT HUP INT TERM
export DOCKER_CONFIG="$component_credentials"
export PATH="$component_root/ci:$PATH"
python3 ci/docker-credential-hscript-ci configure "$DOCKER_CONFIG"
exact="${CANDIDATE_REF%@*}@$CANDIDATE_DIGEST"
test "$(docker buildx imagetools inspect "$exact" --format '{{.Manifest.Digest}}')" = "$CANDIDATE_DIGEST"
mkdir -p dist
{
    printf 'source_sha=%s\nimage=%s\n' "$CI_COMMIT_SHA" "$exact"
    sh ci/components-local.sh "$exact"
    echo 'result=passed'
} > dist/release-components.txt 2>&1
cat dist/release-components.txt
