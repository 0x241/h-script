#!/bin/sh
# Host runner only. Supply reviewed local H-Script runtime and MySQL images.
set -eu
set +x
: "${1:?local application image required}" "${2:?local database image required}"
root=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
temporary=$(mktemp -d)
name="hscript-status-$(basename "$temporary" | tr '[:upper:].' '[:lower:]-')"
database="$name-db" application="$name-app"
network_created=0 database_created=0 application_created=0
cleanup() {
    if [ "$application_created" = 1 ]; then docker rm -fv "$application" >/dev/null; fi
    if [ "$database_created" = 1 ]; then docker rm -fv "$database" >/dev/null; fi
    if [ "$network_created" = 1 ]; then docker network rm "$name" >/dev/null; fi
    rmdir "$temporary"
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM
docker network create --internal "$name" >/dev/null
network_created=1
docker create --pull=never --name "$database" --network "$name" --network-alias database \
    --tmpfs /var/lib/mysql:rw,size=512m --env MYSQL_ROOT_PASSWORD=synthetic-status-root \
    --env MYSQL_DATABASE=fixture --env MYSQL_USER=fixture --env MYSQL_PASSWORD=synthetic-status-db "$2" >/dev/null
database_created=1
docker start "$database" >/dev/null
docker create --pull=never --name "$application" --network "$name" --network-alias fixture.invalid \
    --entrypoint /bin/sh -w /var/www/html --env H_SCRIPT_STATUS_TEST=1 --env APP_DOMAIN=fixture.invalid \
    --env APP_ENV=development --env REDIS_ENABLED=0 --env RECOVERY_ENABLED=0 \
    --env DB_HOST=database:3306 --env DB_NAME=fixture --env DB_USER=fixture --env DB_PASSWORD=synthetic-status-db \
    --env APP_DATA_KEY=synthetic-status-key --env CONFIGURATOR_PASSWORD=synthetic-status-configurator \
    --env INSTALL_ADMIN_PASSWORD=synthetic-status-admin --env INSTALL_ADMIN_SECRET_ANSWER=fixture --env INSTALL_ADMIN_PIN=123456 \
    --env TELEMETRY_ENDPOINT=http://127.0.0.1:9/api/v1/installations --env INSTALL_TELEMETRY_STATS=0 \
    -v "$root/src:/var/www/html/src:ro" -v "$root/lib:/var/www/html/lib:ro" \
    -v "$root/module/auth.php:/var/www/html/module/auth.php:ro" \
    -v "$root/module/captcha:/var/www/html/module/captcha:ro" \
    -v "$root/module/account:/var/www/html/module/account:ro" -v "$root/tpl:/var/www/html/tpl:ro" \
    -v "$root/lang:/var/www/html/lang:ro" -v "$root/tests:/var/www/html/tests:ro" "$1" -eu -c '
        php tests/admin_user_status.php
        attempt=0
        until php -r '\''require "vendor/autoload.php"; $db=new HScript\Database\Connection(); exit($db->open(getenv("DB_HOST"),"fixture","fixture",getenv("DB_PASSWORD"))?0:1);'\''; do
            attempt=$((attempt + 1)); test "$attempt" -lt 120; sleep 1
        done
        php /usr/local/share/hscript/write-config.php
        APP_AUTO_INSTALL=1 php /usr/local/share/hscript/install-db.php
        export APP_GENERATE_CONFIG=0 APP_AUTO_INSTALL=0
        exec docker-entrypoint-hscript httpd -DFOREGROUND -f /etc/apache2/httpd.conf
    ' >/dev/null
application_created=1
docker start "$application" >/dev/null
attempt=0
until docker exec "$application" curl -fsS --max-time 2 -H 'Host: fixture.invalid' http://127.0.0.1/login >/dev/null 2>&1; do
    attempt=$((attempt + 1))
    if [ "$attempt" -ge 180 ] || [ "$(docker inspect "$application" --format '{{.State.Running}}')" != true ]; then
        docker logs --tail 15 "$application"; exit 1
    fi
    sleep 1
done
docker exec "$application" php tests/admin_user_status_http.php
# The status suite has finished. Only seed the throwaway fixture in this network.
docker exec -e H_SCRIPT_SEO_TEST=1 "$application" sh -eu -c '
    for pair in en,ru ru,en; do
        for count in 0 17; do
            php tests/fixtures/seo_positive_setup.php "$pair" "$count"
            php tests/seo_positive_http.php http://127.0.0.1 fixture.invalid "$pair" "$count"
        done
    done
'
