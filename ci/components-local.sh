#!/bin/sh
set -eu
exact=${1:?image required}
component_root=$(pwd)
docker run --rm --network none --entrypoint /bin/sh \
    --env "EXPECTED_APPLICATION_VERSION=$(tr -d '\r\n' < VERSION)" \
    --env "EXPECTED_SCHEMA_VERSION=$(tr -d '\r\n' < SCHEMA_VERSION)" \
    -v "$component_root/tests:/var/www/html/tests:ro" \
    -v "$component_root/ci/security:/var/www/html/ci/security:ro" "$exact" -eu -c '
        cd /var/www/html
        test "$(tr -d "\r\n" < VERSION)" = "$EXPECTED_APPLICATION_VERSION"
        test "$(tr -d "\r\n" < SCHEMA_VERSION)" = "$EXPECTED_SCHEMA_VERSION"
        for suite in decimal_money decimal_exchange decimal_deposit decimal_referral decimal_output decimal_forecast decimal_aggregate decimal_plan decimal_configuration decimal_closure gateway_decimal_wire fiat_rates crypto_rates currency_rates rate_update update_foundation update_activation update_runtime api_v1 job_queue telemetry domain_proof telemetry_pagination_scale backup payment_gateways gateway_webhooks gateway_callback_policy notification_ip_lists paykassa_callbacks volet_callbacks ccapi_callbacks paw_provider paw_native paw_payout faq_categories locale_routing public_seo seo_positive stripe_provider token_routes token_catalog security_redaction recovery integrity configurator_lifecycle confirmation_codes translations configurator_translations template_runtime_helpers json_ld_output html_sanitizer admin_rich_text content_disposition session_security csp_policy csp_reports ndjson_retention csp_turnstile htmx_csp session_csrf cron_authentication failed_login_policy login_ga_authentication login_redirect account_registration account_forms avatar_limits image_upload client_ip configurator_security message_participants account_recovery_totp confirmation_scope mail_sender_policy recent_operations captcha_bypass test_access; do
            php "tests/$suite.php"
        done
        sh tests/recovery_scheduler.sh
        php tests/route_guards.php
        php tests/browser_mutation.php
        php tests/browser_mutation_http.php
        php tests/session_security.php
        php ci/security/check-inventory.php --self-test
        php ci/security/check-inventory.php --check
        php ci/security/check-route-matrix.php
        php tests/hsid_client.php
    '
docker run --rm --network none --entrypoint php \
    --env H_SCRIPT_NDJSON_DISK_TEST=1 \
    --tmpfs /full:rw,noexec,nosuid,size=64k \
    -v "$component_root/tests:/var/www/html/tests:ro" "$exact" tests/ndjson_disk_full.php
docker run --rm --network none --entrypoint php --user www-data \
    --env H_SCRIPT_NDJSON_RUNTIME_TEST=1 \
    -v "$component_root/tests:/var/www/html/tests:ro" "$exact" tests/ndjson_runtime_alias.php
sh tests/ndjson_upgrade_isolated.sh "$exact"
