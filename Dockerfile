# syntax=docker/dockerfile:1.7@sha256:a57df69d0ea827fb7266491f2813635de6f17269be881f696fbfdf2d83dda33e

FROM composer:2@sha256:da624c2c705d54e2f5a9bb77a5dc6c7d091711433ebefd7035672e84c2010fee AS vendor

WORKDIR /app
COPY composer.json composer.lock ./
RUN composer validate --no-interaction --strict \
    && composer install \
        --no-dev \
        --no-scripts \
        --no-plugins \
        --prefer-dist \
        --no-interaction \
        --no-progress \
        --optimize-autoloader \
    && rm -f vendor/endroid/qr-code/assets/noto_sans.otf \
    && test ! -e vendor/endroid/qr-code/assets/noto_sans.otf

FROM node:24.22.1-alpine3.24@sha256:06d7adf3e0ef61a13f1d28682726366f97a15aa1888c934d3ecec86c33918b53 AS frontend-build

WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci

COPY tailwind.config.js ./
COPY static/css/input.css ./static/css/input.css
COPY static/js ./static/js
COPY module ./module
COPY tpl ./tpl
COPY rw.php ./
RUN npm run css:build

# Keep the distributable application on an explicit allowlist. This prevents
# CI metadata, tests, local tools and future repository files from silently
# entering the runtime image or the shared-hosting archive.
FROM alpine:3.22@sha256:14358309a308569c32bdc37e2e0e9694be33a9d99e68afb0f5ff33cc1f695dce AS application-files

WORKDIR /opt/hscript
COPY .htaccess system-page.html VERSION SCHEMA_VERSION _dbstru.php favicon.ico favicon.svg rw.php ./
COPY bin ./bin
COPY lang ./lang
COPY lib ./lib
COPY migrations ./migrations
COPY module ./module
COPY resources ./resources
COPY src ./src
COPY static ./static
COPY tpl ./tpl
COPY logs/.htaccess ./logs/.htaccess
COPY backup/.htaccess ./backup/.htaccess
COPY tpl_c/.htaccess ./tpl_c/.htaccess
COPY upload/.htaccess ./upload/.htaccess

RUN rm -f static/css/input.css \
    && mkdir -p backup compile .cfg \
    && chmod 0750 backup compile logs tpl_c upload .cfg

FROM composer:2@sha256:da624c2c705d54e2f5a9bb77a5dc6c7d091711433ebefd7035672e84c2010fee AS shared-hosting-files

ARG APP_VERSION=0.0.0-dev
ARG VCS_REF=unknown
ARG BUILD_DATE=unknown

WORKDIR /release/h-script
COPY --from=application-files /opt/hscript ./
COPY --from=vendor /app/vendor ./vendor
COPY --from=frontend-build /app/static/css/app.css ./static/css/app.css
COPY README.md CHANGELOG.md LICENSE composer.json composer.lock ./

RUN printf '%s\n' \
        "H-Script ${APP_VERSION}" \
        "Revision: ${VCS_REF}" \
        "Built: ${BUILD_DATE}" \
        > RELEASE \
	&& php bin/build-release-baseline.php /release/h-script /release/h-script/resources/release-baseline.json \
    && chmod 0644 RELEASE

FROM scratch AS shared-hosting
COPY --from=shared-hosting-files /release/h-script /h-script

# The archive is assembled in a pinned GNU userspace so ordering, ownership and
# timestamps are normalized. The final target contains only release artifacts.
FROM debian:bookworm-slim@sha256:abd67ffcfa541b485a3dff59865ab629aa048a6c613e639d36e7456b0b229241 AS shared-archive

ARG APP_VERSION=0.0.0-dev
ARG SOURCE_DATE_EPOCH=0

WORKDIR /work
COPY --from=shared-hosting /h-script ./h-script

RUN case "${APP_VERSION}" in \
        *[!0-9A-Za-z._-]*|'') echo "Invalid APP_VERSION" >&2; exit 1 ;; \
    esac \
    && case "${SOURCE_DATE_EPOCH}" in \
        *[!0-9]*|'') echo "Invalid SOURCE_DATE_EPOCH" >&2; exit 1 ;; \
    esac \
    && find h-script -exec touch --date="@${SOURCE_DATE_EPOCH}" {} + \
    && mkdir -p /out \
    && tar \
        --sort=name \
        --mtime="@${SOURCE_DATE_EPOCH}" \
        --clamp-mtime \
        --owner=0 \
        --group=0 \
        --numeric-owner \
        --format=posix \
        -czf "/out/h-script-${APP_VERSION}-shared-hosting.tar.gz" \
        h-script \
    && cd /out \
    && sha256sum "h-script-${APP_VERSION}-shared-hosting.tar.gz" > SHA256SUMS

FROM scratch AS shared-release
COPY --from=shared-archive /out /

FROM php:8.4.29-fpm-alpine3.24@sha256:b17790ec7569d9df9ce72528112213ddb2fb2ee7710b09d5b766e6e1a26fd1eb AS runtime

WORKDIR /var/www/html

# Refresh inherited packages too: `apk add curl` alone keeps a vulnerable copy
# already present in a pinned base. Stay on the base's stable Alpine repositories.
RUN apk upgrade --no-cache --available \
    && apk add --no-cache \
        apache2 \
        apache2-proxy \
        ca-certificates \
        'curl>=8.23.0-r0' \
        'libcurl>=8.23.0-r0' \
        freetype \
        libjpeg-turbo \
        libpng \
        libwebp \
        mariadb-client \
        mariadb-connector-c \
        'pcre2>=10.49-r0' \
        tzdata \
    && test -r /usr/lib/mariadb/plugin/caching_sha2_password.so \
    && apk add --no-cache --virtual .build-deps \
        $PHPIZE_DEPS \
        freetype-dev \
        libjpeg-turbo-dev \
        libpng-dev \
        libwebp-dev \
        libxml2-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" \
        exif \
        gd \
        pdo_mysql \
        soap \
    && pecl install redis-6.3.0 \
    && docker-php-ext-enable redis \
    && php -r '$required = ["curl", "dom", "exif", "fileinfo", "gd", "mbstring", "openssl", "pdo_mysql", "redis", "simplexml", "soap", "sodium", "Zend OPcache"]; foreach ($required as $extension) { if (!extension_loaded($extension)) { fwrite(STDERR, "Missing PHP extension: {$extension}\\n"); exit(1); } }' \
    && apk del .build-deps \
    && rm -rf /tmp/pear /usr/src/php.tar.xz /usr/src/php.tar.xz.asc \
    && mkdir -p /run/apache2 /var/log/apache2

FROM runtime AS app

ARG APP_VERSION=0.0.0-dev
ARG VCS_REF=unknown
ARG BUILD_DATE=unknown
ENV APP_RELEASE_VERSION=${APP_VERSION} \
    HSID_PRIVATE_DIR=/var/www/shared/config/hsid \
    UPDATE_WORK_PATH=/var/www/shared/.cfg/update

WORKDIR /var/www/html
COPY --from=application-files /opt/hscript ./
COPY --from=vendor /app/vendor ./vendor
COPY --from=frontend-build /app/static/css/app.css ./static/css/app.css
COPY docker/apache/httpd.conf /etc/apache2/httpd.conf
COPY docker/php/conf.d/app.ini /usr/local/etc/php/conf.d/90-hscript.ini
COPY docker/entrypoint.sh /usr/local/bin/docker-entrypoint-hscript
COPY docker/runtime/cron.sh /usr/local/bin/hscript-cron
COPY docker/runtime/recovery.sh /usr/local/bin/hscript-recovery-scheduler
COPY docker/runtime/write-config.php /usr/local/share/hscript/write-config.php
COPY docker/runtime/install-db.php /usr/local/share/hscript/install-db.php
COPY docker/runtime/check-schema.php /usr/local/share/hscript/check-schema.php

RUN chmod +x /usr/local/bin/docker-entrypoint-hscript /usr/local/bin/hscript-cron /usr/local/bin/hscript-recovery-scheduler \
	&& php bin/build-release-baseline.php /var/www/html /var/www/html/resources/release-baseline.json \
    && mkdir -p /var/www/shared/config \
    && mv backup compile logs tpl_c upload .cfg /var/www/shared/ \
    && mv tpl/themes /var/www/shared/themes \
    && touch /var/www/shared/config/configurator-pass \
    && printf '<?php\n' > /var/www/shared/config/_config.php \
    && printf '<?php\n' > /var/www/shared/config/_config.local.php \
    && ln -s /var/www/shared/backup backup \
    && ln -s /var/www/shared/compile compile \
    && ln -s /var/www/shared/logs logs \
    && ln -s /var/www/shared/tpl_c tpl_c \
    && ln -s /var/www/shared/upload upload \
    && ln -s /var/www/shared/.cfg .cfg \
    && ln -s /var/www/shared/themes tpl/themes \
    && ln -s /var/www/shared/config/_config.php _config.php \
    && ln -s /var/www/shared/config/_config.local.php _config.local.php \
    && ln -s /var/www/shared/config/configurator-pass module/_config/pass \
    && chown -h www-data:www-data backup compile logs tpl_c upload .cfg tpl/themes _config.php _config.local.php module/_config/pass \
    && chown -R www-data:www-data /var/www/shared

LABEL org.opencontainers.image.title="H-Script" \
      org.opencontainers.image.source="https://github.com/0x241/h-script" \
      org.opencontainers.image.description="H-Script application runtime" \
      org.opencontainers.image.licenses="MIT" \
      org.opencontainers.image.version="${APP_VERSION}" \
      org.opencontainers.image.revision="${VCS_REF}" \
      org.opencontainers.image.created="${BUILD_DATE}"

EXPOSE 80

ENTRYPOINT ["docker-entrypoint-hscript"]
CMD ["httpd", "-DFOREGROUND", "-f", "/etc/apache2/httpd.conf"]
