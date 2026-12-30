#!/usr/bin/env bash
set -euo pipefail
task=${1:?suite required}
export CI_COMMIT_SHA=${GITHUB_SHA:-$(git rev-parse HEAD)}
export CI_JOB_ID=${GITHUB_RUN_ID:-1}
export TRIVY_DB_REPOSITORY=ghcr.io/aquasecurity/trivy-db:2
source ci/supply-chain/common.sh
mkdir -p dist
case "$task" in
  validate)
    python3 -B .github/ci/test_notes.py
    python3 -B .github/ci/test_stage.py
    python3 -B .github/ci/notes.py >/dev/null
    docker compose --env-file docker/env.example config --quiet
    for test in recovery_compose staging_recovery_env release_browser_logging supply_chain_promotion supply_chain_recovery staging_image; do
      sh "tests/$test.sh"
    done
    H_SCRIPT_DOCKER_AUTH_TEST=1 python3 -B -m unittest discover -s tests -p ci_tools_test.py
    phpcheck() {
      docker run --rm --network none --entrypoint php -v "$PWD:/src:ro" "$SC_COMPOSER" "$@"
    }
    phpcheck /src/tests/supply_chain.php
    phpcheck /src/tests/install_mail_config.php
    phpcheck /src/tests/demo_access.php
    phpcheck /src/ci/security/check-inventory.php --self-test
    phpcheck /src/ci/security/check-inventory.php --check
    ;;
  composer|npm) sh ci/supply-chain/audit.sh "$task" ;;
  boundary) sh ci/supply-chain/leak-test.sh ;;
  source) sh ci/supply-chain/scan-files.sh source ;;
  archive)
    version=$(tr -d '\r\n' < VERSION)
    [[ $version =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]
    docker build --target shared-release --build-arg APP_VERSION="$version" \
      --build-arg VCS_REF="$CI_COMMIT_SHA" --build-arg BUILD_DATE="$(git show -s --format=%cI HEAD)" \
      --build-arg SOURCE_DATE_EPOCH="$(git show -s --format=%ct HEAD)" --output type=local,dest=dist .
    (cd dist && sha256sum -c SHA256SUMS)
    tar -tzf "dist/h-script-$version-shared-hosting.tar.gz" > dist/entries
    for file in README.md LICENSE RELEASE SCHEMA_VERSION resources/release-baseline.json resources/update-compatibility.json vendor/autoload.php static/css/app.css module/hsid/admin.php tpl/hsid/admin.twig static/css/hsid.css module/_config/hub.php static/css/configurator-hub.css {logs,backup,tpl_c,upload}/.htaccess; do
      grep -Fxq "h-script/$file" dist/entries
    done
    sh ci/supply-chain/scan-files.sh shared "dist/h-script-$version-shared-hosting.tar.gz"
    ;;
  image)
    arch=$(docker version --format '{{.Server.Arch}}')
    case "$arch" in amd64|arm64) ;; *) exit 1 ;; esac
    docker buildx build --load --provenance=false --target app --build-arg APP_VERSION="$(cat VERSION)" --build-arg VCS_REF="$CI_COMMIT_SHA" \
      --build-arg BUILD_DATE="$(git show -s --format=%cI HEAD)" -t "hscript:$CI_COMMIT_SHA" .
    docker save "hscript:$CI_COMMIT_SHA" > dist/app.tar
    sc_init
    cp dist/app.tar "$SC_WORK/app.tar"
    chmod 600 "$SC_WORK/app.tar"
    sc_trivy image --input /work/app.tar --scanners vuln,secret --image-config-scanners secret --format json --output /work/raw.json
    sc_php /src/ci/supply-chain/gate.php trivy "image-$arch" /work/raw.json "/reports/evidence/image-$arch.report.json" 0
    sc_trivy image --input /work/app.tar --scanners vuln --format cyclonedx --output "/reports/evidence/image-$arch.cdx.json"
    ;;
  components|mysql84|mariadb1011|mariadb114|browser-a|browser-b)
    docker load -i dist/app.tar
    app="hscript:$CI_COMMIT_SHA"
    docker image inspect "$app" >/dev/null
    case "$task" in
      components)
        sh ci/components-local.sh "$app"
        docker pull mysql:8.4@sha256:85b9bf2e29cf836ecb8c2a15a935d4ba0c606631dff1dd79531a11983c638f2a
        sh tests/admin_user_status_isolated.sh "$app" mysql:8.4@sha256:85b9bf2e29cf836ecb8c2a15a935d4ba0c606631dff1dd79531a11983c638f2a
        ;;
      browser-*)
        export RELEASE_BROWSER_IMAGE="hscript-browser:$CI_JOB_ID"
        docker build -t "$RELEASE_BROWSER_IMAGE" tests/browser
        docker run --rm "$RELEASE_BROWSER_IMAGE" npm audit --include=dev --audit-level=high
        sh tests/browser_fixture_permissions.sh "$RELEASE_BROWSER_IMAGE"
        if [[ $task == browser-a ]]; then
          set -- update_isolated financial_http_isolated inbound_http_isolated ccapi_payout_http_isolated paw_http_isolated
        else
          set -- failed_login_isolated gateway_policy_http_isolated ccapi_http_isolated paykassa_http_isolated volet_http_isolated
        fi
        python3 ci/run-test-suites.py --jobs 2 --log-dir dist/browser --worker ci/release-browser-suite.sh --image "$app" --progress-fd 1 "$@"
        ;;
      *) sh ci/release-migrations-engine.sh "$app" "$task" ;;
    esac
    ;;
  *) exit 2 ;;
esac
