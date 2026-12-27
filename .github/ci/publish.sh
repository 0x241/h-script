#!/usr/bin/env bash
# Runs only on an approved release from protected main.
set -euo pipefail
# This is a hosted Linux Actions job. Older shells handle failed tests differently.
if (( BASH_VERSINFO[0] < 5 )) || [[ ${GITHUB_ACTIONS:-} != true || ${RUNNER_OS:-} != Linux ]]; then
  echo 'Use the protected release workflow on a Linux runner with Bash 5+' >&2
  exit 1
fi
umask 077
[[ $GITHUB_REF == refs/heads/main && $GITHUB_REPOSITORY == 0x241/h-script ]]
[[ $(git rev-parse HEAD) == "$GITHUB_SHA" ]]
[[ $(gh api "repos/$GITHUB_REPOSITORY/commits/main" --jq .sha) == "$GITHUB_SHA" ]]
version=$(cat VERSION)
[[ $version =~ ^[0-9]+\.[0-9]+\.[0-9]+$ && v$version == "$RELEASE_TAG" ]]
# Require an existing, reviewed lightweight tag pointing to the tested main commit.
[[ $(gh api "repos/$GITHUB_REPOSITORY/git/ref/tags/$RELEASE_TAG" --jq .object.sha) == "$GITHUB_SHA" ]]
: "${DOCKERHUB_TOKEN:?Docker Hub release token missing}" "${GH_TOKEN:?GitHub token missing}"
source ci/supply-chain/common.sh
export DOCKER_CONFIG
DOCKER_CONFIG=$(mktemp -d)
trap 'rm -rf -- "$DOCKER_CONFIG"' EXIT
[[ $DOCKERHUB_USERNAME == 0x241 ]]
notes=$(cd "$DOCKER_CONFIG" && pwd)/release.md
python3 -B .github/ci/notes.py > "$notes"
printf '%s' "$DOCKERHUB_TOKEN" | docker login --username "$DOCKERHUB_USERNAME" --password-stdin docker.io
printf '%s' "$GH_TOKEN" | docker login --username "$GITHUB_ACTOR" --password-stdin ghcr.io
archive=h-script-$version-shared-hosting.tar.gz
(cd artifacts/report-archive && sha256sum -c SHA256SUMS && test -s "$archive")
# Do not promote over an existing version or when a registry fails to respond.
repos=(ghcr.io/0x241/h-script docker.io/0x241/h-script)
for repo in "${repos[@]}"; do
  if docker buildx imagetools inspect "$repo:$version" > /dev/null 2>"$DOCKER_CONFIG/check"; then
    echo 'Version already exists. Reconcile the existing release before continuing.' >&2; exit 1
  fi
  grep -Eq 'manifest unknown|: not found$' "$DOCKER_CONFIG/check"
done
# Publish the tested bytes, never rebuild under release credentials.
sources=()
for arch in amd64 arm64; do
  docker load -i "artifacts/image-$arch/app.tar"
  image=hscript:$GITHUB_SHA
  [[ $(docker image inspect "$image" --format '{{.Architecture}}') == "$arch" ]]
  docker tag "$image" "${repos[0]}:candidate-$GITHUB_RUN_ID-$arch"
  docker push "${repos[0]}:candidate-$GITHUB_RUN_ID-$arch"
  ref=$(docker buildx imagetools inspect "${repos[0]}:candidate-$GITHUB_RUN_ID-$arch" --format '{{.Manifest.Digest}}')
  [[ $ref =~ ^sha256:[a-f0-9]{64}$ ]]
  sources+=("${repos[0]}@$ref")
  docker image rm "$image"
done
docker buildx imagetools create -t "${repos[0]}:candidate-$GITHUB_RUN_ID" "${sources[@]}"
digest=$(docker buildx imagetools inspect "${repos[0]}:candidate-$GITHUB_RUN_ID" --format '{{.Manifest.Digest}}')
[[ $digest =~ ^sha256:[a-f0-9]{64}$ ]]
exact="${repos[0]}@$digest"
docker buildx imagetools create -t "${repos[1]}:candidate-$GITHUB_RUN_ID" "$exact"
signer="https://github.com/$GITHUB_REPOSITORY/.github/workflows/release.yml@refs/heads/main"
cosign() {
  docker run --rm --user "$(id -u):$(id -g)" -e HOME=/tmp -e GITHUB_ACTIONS -e CI -e ACTIONS_ID_TOKEN_REQUEST_URL -e ACTIONS_ID_TOKEN_REQUEST_TOKEN \
    -e DOCKER_CONFIG=/config -v "$DOCKER_CONFIG:/config:ro" -v "$PWD/artifacts/report-archive:/out" -w /out "$SC_COSIGN" "$@"
}
for repo in "${repos[@]}"; do
  [[ $(docker buildx imagetools inspect "$repo:candidate-$GITHUB_RUN_ID" --format '{{.Manifest.Digest}}') == "$digest" ]]
  cosign sign --yes -a "commit=$GITHUB_SHA" "$repo@$digest"
  # Allow a consistent read after a successful write. Require an actual valid signature.
  for delay in 0 5 15 30 60; do
    sleep "$delay"
    if cosign verify --certificate-identity "$signer" --certificate-oidc-issuer https://token.actions.githubusercontent.com -a "commit=$GITHUB_SHA" "$repo@$digest"; then break; fi
    if [[ $delay == 60 ]]; then exit 1; fi
  done
done
cd artifacts/report-archive
printf '%s\n' "$GITHUB_SHA" "$digest" > release.txt
for report in ../report-{composer,npm,source,boundary} ../image-{amd64,arm64}; do
  test -d "$report/evidence"
  cp -R "$report/evidence" "evidence/${report##*/}"
done
tar -czf release-evidence.tar.gz release.txt SHA256SUMS evidence
cd ../..
for file in "$archive" release-evidence.tar.gz; do
  cosign sign-blob --yes --bundle "$file.sigstore.json" "$file"
  cosign verify-blob --certificate-identity "$signer" --certificate-oidc-issuer https://token.actions.githubusercontent.com --bundle "$file.sigstore.json" "$file"
done
sh ci/supply-chain/promote.sh promote "$exact" "$digest" "$version" "${repos[@]}"
cd artifacts/report-archive
gh release create "$RELEASE_TAG" --verify-tag --title "H-Script $RELEASE_TAG" --notes-file "$notes" "$archive" "$archive.sigstore.json" SHA256SUMS release-evidence.tar.gz release-evidence.tar.gz.sigstore.json
