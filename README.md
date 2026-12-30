# H-Script

H-Script 1.0.11 is a PHP CMS for financial projects. It includes user accounts,
deposits, payment gateways, a referral system, administration tools, installation
telemetry, and a versioned REST API.

## Technology stack

- PHP 8.4, PDO prepared statements, and PSR-4 (`HScript\` to `src/`)
- Twig 3, Tailwind CSS 4, and HTMX 2
- A custom design system without Franken UI or jQuery
- MySQL 8.4 and optional Redis 8 caching
- A MySQL-backed background job queue
- Apache and PHP-FPM in the production image

## Deployment options

| Environment | Recommended delivery | Upgrade method |
| --- | --- | --- |
| VPS or dedicated server | Published Docker Hub image (GHCR mirror) with Docker Compose | Change the SemVer tag, pull, and restart |
| Development or private build | Docker Compose from source | Pull Git changes and rebuild |
| VPS without Docker | Nginx/Apache, PHP-FPM, MySQL, and a release archive | Deploy a release or use Git and Composer |
| Shared hosting | Production release archive with `vendor/` and compiled CSS | Back up runtime data and upload the new release |

**This source tree targets H-Script 1.0.11.** Use the image tags and
shared-hosting archive below only after the [GitHub release](https://github.com/0x241/h-script/releases)
has been published and verified. Until then, keep production
on a verified published version. For isolated testing from source, clear
`APP_IMAGE_REF` and use `APP_IMAGE=h-script`, `APP_IMAGE_TAG=local` and
`APP_PULL_POLICY=build`. Do not use a floating `latest` tag.

Verify the image or archive signature before upgrading.
For Docker, replace any pinned `APP_IMAGE_REF` with the verified digest or
clear it and use the exact tag with `APP_PULL_POLICY=always`. For shared
hosting, check the target version before using `prepare --github` or supply
the verified archive with `prepare --package=/path/h-script-1.0.11-shared-hosting.tar.gz`.

From v1.0.10 on schema `1.0.16`, this is a code-only update. Keep
`APP_AUTO_INSTALL=0` and `ALLOW_EMPTY_CONFIGURATOR_PASSWORD=0` in production.
Check update status first and resume any unfinished run. Refresh and test
your backup manually because code-only updates skip the SQL backup. If the
installed schema is older, review the required migrations separately.
Before switching versions, check [proxy settings](#docker-with-a-published-image)
and [upload rules](#upload-rules). After switching, complete
the Configurator health check and verify the recorded version.

## Docker with a published image

Requirements:

- Docker Engine and Docker Compose v2
- A domain pointing to the server
- Cloudflare Turnstile keys
- An external Docker network used by the reverse proxy, or a dedicated network

Clone the repository because the Compose file and environment example are still
required:

```bash
git clone https://github.com/0x241/h-script.git
cd h-script
cp docker/env.example .env
docker network create external-proxy-network
```

If the reverse proxy already owns a network, set its name instead of creating
`external-proxy-network`.

Select the published image in `.env`:

```env
APP_IMAGE=docker.io/0x241/h-script
APP_IMAGE_TAG=1.0.11
APP_PULL_POLICY=always

APP_ENV=production
APP_DEBUG=0
APP_DOMAIN=example.com
APP_SYS_ID=change-me-stable-secret
# Fill both with independently generated secrets before starting.
APP_DATA_KEY=
CRON_TOKEN=
APP_SYS_MAIL=admin@example.com
APP_BIND_IP=127.0.0.1
APP_EXTERNAL_NETWORK=external-proxy-network
# With a TLS proxy, replace the loopback default as described below.
TRUSTED_PROXY_CIDRS=127.0.0.1/32,::1/128

DB_PASSWORD=change-me-db-password
MYSQL_ROOT_PASSWORD=change-me-root-password
CONFIGURATOR_PASSWORD=change-me-configurator-password

TURNSTILE_SITE_KEY=change-me-site-key
TURNSTILE_SECRET_KEY=change-me-secret-key
```

**Before starting or upgrading behind a TLS proxy**, preserve the public
`Host` header (including any nonstandard port). Overwrite incoming forwarded
headers at the proxy and set `X-Forwarded-Proto` to the original scheme.
Set `TRUSTED_PROXY_CIDRS` to the immediate proxy addresses seen by PHP,
using an exact `/32` or `/128` for each. The loopback default works only
for a loopback peer. Avoid trusting a shared Docker subnet. Recreate the
application container after changing its environment. Verify HTTPS detection
in the Configurator and test a sign-in and a form save. If the public site
is HTTPS but PHP detects HTTP, same-site POST requests can return 403.

Replace all placeholders before starting. For new installations generate
`APP_DATA_KEY` and `CRON_TOKEN` independently, for example with two separate
runs of `openssl rand -hex 32`. Save both in the host's private `.env` (mode
`0600`). The [key and cron guide](#keys-and-cron-on-shared-hosting) explains
what each value protects and how to preserve it during updates.

The release workflow publishes the same digest as `ghcr.io/0x241/h-script:1.0.11`.
Both public packages should allow end users to pull without `docker login`. A private GHCR
package requires a token with `read:packages` permission.

Use these variables only for the first bootstrap of an empty database:

```env
APP_AUTO_INSTALL=1
INSTALL_ADMIN_NAME=Administrator
INSTALL_ADMIN_LOGIN=admin
INSTALL_ADMIN_PASSWORD=change-me-admin-password
INSTALL_ADMIN_SECRET_ANSWER=change-me-secret-answer
INSTALL_ADMIN_PIN=change-me-pin

INSTALL_MAIL_HOST=smtp.example.com
INSTALL_MAIL_PORT=587
INSTALL_MAIL_SECURE=1
INSTALL_MAIL_USERNAME=mailer@example.com
INSTALL_MAIL_PASSWORD=change-me-smtp-password
INSTALL_MAIL_ADMIN_LANG=en

# Optional only when these addresses differ from APP_SYS_MAIL:
# INSTALL_ADMIN_MAIL=owner@example.com
# INSTALL_MAIL_FROM_ADDRESS=noreply@example.com
# INSTALL_MAIL_ADMIN_ADDRESS=notifications@example.com
```

Start the services:

```bash
docker compose pull app cron database redis
docker compose up -d --no-build
```

After the first successful installation, set:

```env
APP_AUTO_INSTALL=0
```

and apply the configuration:

```bash
docker compose up -d --no-build
```

`APP_AUTO_INSTALL=1` is not a migration mechanism. It works only with an empty
database and never recreates existing tables.

### Image upgrades and rollback

Back up MySQL and runtime volumes before an upgrade. Set `APP_IMAGE_REF` to the
verified `repository@sha256:...` (or clear it and set `APP_IMAGE_TAG` to the exact
version), pause cron/queue workers and drain processing jobs, then run:

```bash
docker compose pull app cron
docker compose up -d --no-build app
docker compose ps
docker compose logs --tail=200 app
```

The new container records lifecycle drift before Apache starts serving traffic.
When the schema is unchanged and the installed CMS version is a supported source,
normal routes stay available while the Configurator offers a one-click health
check that records the new CMS version. A confirmed schema mismatch, unsupported
source version, invalid lifecycle marker, or active update still gates normal
routes with HTTP 503 while the Configurator remains available. A schema update
creates a verified SQL backup and runs bundled migrations; a code-only update
skips both. Then start `cron` with
`docker compose up -d --no-build cron`. The Configurator never replaces Docker
image files or accesses the Docker socket. Changes made directly inside the old
container are not preserved; keep custom code in a derived image, local module,
custom theme, or an explicit volume.

Restore the previous image only if the schema/runtime state is still compatible.
After a schema migration has started, even an unchanged schema version is not
proof that DDL did not commit. Use the verified full-backup recovery procedure
or resume the idempotent migration; there is no automatic schema downgrade.

The Configurator and CLI can create a streamed, checksum-verified SQL backup.
Use `php bin/backup.php` without arguments to display the create, verify, list,
delete, and CLI-only restore commands. Docker updates use an exact image tag;
shared hosting uses the official release archive through `php bin/update.php`.

Before a schema-changing Docker update, create and independently verify a
backup. Keep the returned `id` outside the container logs:

```bash
docker compose exec -T app php bin/backup.php create
docker compose exec -T app php bin/backup.php verify <backup-id>
```

The common update service also creates and verifies a backup automatically
before its first database-changing migration. A `code-only` update intentionally
creates no SQL backup and runs no migration. If an update stops, inspect
`/_cfg?update` or `php bin/update.php status`, then resume the recorded run; do
not start a second update or enable auto-install.

Test recovery in a separate empty database before an emergency restore. The
target name must be repeated explicitly and restoring into the configured live
database is rejected unless the separate `--allow-current-database` safeguard is
also supplied:

```bash
docker compose exec -T app php bin/backup.php restore <backup-id> \
  --target-host=database:3306 \
  --target-database=hscript_restore_test \
  --target-user=hscript_restore \
  --confirm-target=hscript_restore_test
```

Provide the target password through `RESTORE_DB_PASSWORD_FILE` (preferred) or
`RESTORE_DB_PASSWORD`. The target is required to be empty unless the operator
adds `--allow-non-empty-target` explicitly.

Automated disaster recovery is provided by the separate `recovery` service. It
still invokes `bin/backup.php`, creates a checksum/allowlist runtime archive,
keeps SQL and runtime bundles in `backup/`, applies local retention, and restores
the latest local bundle into a random isolated database for read-only verification.
It remains disabled until row bounds, RPO/RTO and drill database are configured.
Copying, encryption and retention on another server are managed by external
operator tools, not by H-Script. Operator runbooks are maintained locally and
are not included in the source repository or release archives.

Application, API, HTMX, queue, cron, telemetry, database, payment and recovery
events use one bounded NDJSON schema and correlation ID. Low-cardinality metrics
are written separately for an operator-managed collector; process/readiness
checks remain CLI-only. Alert `runbook` fields identify sections in the local
operator documentation; they are not public application URLs or bundled files.

## Docker build from source

Use this mode for development or private changes:

```bash
git clone https://github.com/0x241/h-script.git
cd h-script
cp docker/env.example .env
docker network create external-proxy-network
```

Use local image settings:

```env
APP_IMAGE=h-script
APP_IMAGE_TAG=local
APP_PULL_POLICY=build
```

Build and start the stack:

```bash
docker compose up -d --build
```

The Dockerfile runs `composer install` and compiles Tailwind in a Node 20 build
stage. Node.js and `node_modules` are not included in the runtime image.

## VPS without Docker

Requirements:

- Linux with Nginx or Apache and PHP-FPM 8.4
- PHP extensions: `curl`, `dom`, `exif`, `fileinfo`, `gd` (JPEG, PNG, GIF and WebP),
  `mbstring`, `pdo_mysql`, `simplexml`,
  `sodium`, and `opcache`; the `redis` extension is optional
- MySQL 8.4 or a compatible MariaDB release
- Composer 2
- Node.js 20 only when compiling CSS from source
- HTTPS and system cron

Prepare the application:

```bash
git clone https://github.com/0x241/h-script.git
cd h-script
composer install --no-dev --prefer-dist --optimize-autoloader
npm ci
npm run css:build
```

The web root must point to the project root containing `rw.php` and `.htaccess`.
The PHP-FPM user needs write access to these runtime directories:

```text
logs/
tpl_c/
upload/
compile/
backup/
.cfg/
```

The first installation also needs permission to create `_config.php`.
[Prepare the configurator password](#prepare-the-configurator-password)
before opening the site. Restrict both files to the PHP account (`0600`, or
`0640` with a dedicated group if PHP needs group read access).
Do not grant `0777` to the entire project.

### Upload rules

For Apache, enable `mod_rewrite`, `mod_headers`, and `AllowOverride FileInfo
Options`. The project `.htaccess` blocks private directories and script execution
inside `upload/`. On shared hosting the updater preserves the upload directory.
Back up local rules and install both the root `.htaccess` and the new
`upload/.htaccess` from the release. Preserve local environment settings
and all user files. Only images in `upload/news/` and `upload/avatar/` are
served. Move any custom public assets elsewhere before upgrading. Give the
web server traversal access to the upload directories and read access to images.
Behind a TLS proxy, configure the trusted peer and forwarded protocol as in
the [Docker setup](#docker-with-a-published-image) before testing login.

Avatars accept JPEG, PNG and GIF up to 5 MiB. News and FAQ also accept WebP
and allow up to 10 MiB. Names may contain spaces, punctuation and dots.
The final extension must match the decoded image. Do not include paths,
control characters or spaces immediately before the extension. Files are
stored under server-generated names. Images are limited to
6000 pixels per side and 12.5 megapixels, subject to available memory. Uploads
are re-encoded without source metadata as static images. Enable PHP EXIF to
apply JPEG camera orientation before metadata removal. Avatar URLs stay the
same. Set `upload_max_filesize` and `post_max_size` to allow multipart overhead.

For Nginx, configure the front controller and reproduce the access restrictions:

```nginx
location / {
    try_files $uri $uri/ /rw.php?$query_string;
}

# Deny regexes must precede the generic PHP handler (first matching regex wins).
location ~* ^/(?:\.git|\.agents|\.codex|\.cfg|backup|compile|docker|lib|logs|module|tpl|tpl_c|vendor)(?:/|$) {
    deny all;
}

location ~* ^/upload/(?:news|avatar)/[a-z0-9_-]+\.(?:jpe?g|png|gif|webp)$ {
    types {
        image/jpeg jpg jpeg;
        image/png png;
        image/gif gif;
        image/webp webp;
    }
    add_header X-Content-Type-Options nosniff always;
    add_header X-Frame-Options DENY always;
    try_files $uri =404;
}
location ~* ^/upload(?:/|$) {
    deny all;
}

location ~ ^/(?:_config\.php|composer\.(?:json|lock)|memory\.md|tasks\.md)$ {
    deny all;
}

location ~ \.php$ {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    fastcgi_pass unix:/run/php/php8.4-fpm.sock;
}
```

### Prepare the configurator password

For a new installation without Docker, run these commands in Bash from the
extracted site directory. Use a unique password up to 72 bytes. Save it in
your password manager. The command reads it from standard input, writes only
the hash to `module/_config/pass` and refuses to overwrite an existing file.

```bash
read -r -s -p 'Configurator password: ' cfg_password
printf '\n'
printf '%s\n' "$cfg_password" | php module/_config/prepare-password.php
unset cfg_password
```

If the host has no shell, run this step on a trusted machine with PHP 8.4
and upload just the generated file via a secure channel. The file must be
readable by PHP and inaccessible over HTTP. A missing or invalid file makes
the configurator return HTTP 503. For an upgrade, preserve the existing
file. Docker provisions it from `CONFIGURATOR_PASSWORD` or
`CONFIGURATOR_PASSWORD_FILE`. An existing configurator session must sign
in again after updating.

On a non-Docker host, if the password file is empty or damaged, first
restrict access to the site and save the file outside the document root.
Restore a known good copy, or move the unusable file aside before running
the preparation command. Check the permissions and sign in before reopening
access.

Set `APP_DOMAIN` in the site's PHP environment before enabling confirmations.
Use the canonical hostname only, such as `example.com`. Forward that Host
from a trusted reverse proxy and reject other hostnames at the edge.
Production confirmation links use HTTPS. A missing domain or mismatched
Host prevents email confirmations. Include this setting when upgrading a
shared installation.

Open `https://example.com/_cfg`, configure the database, and run the initial
installation. Use the [key and cron guide](#keys-and-cron-on-shared-hosting)
below. For PHP-FPM, configure the variables for the site's pool. In a user
crontab prepend `* * * * * ` to the command shown in step 3.

If Redis is unavailable, set `REDIS_ENABLED=0`; the application continues
without cache. Otherwise configure `REDIS_HOST`, `REDIS_PORT`, `REDIS_DB`,
`REDIS_PASSWORD`, and `REDIS_PREFIX`.

## Shared hosting without Docker

Shared hosting is suitable only when it provides PHP 8.4, MySQL, cron, HTTPS,
and control over the web root or `.htaccess`. Redis is optional.

Use a production release archive that already contains:

- `vendor/` from a production Composer install
- compiled `static/css/app.css`
- application files without `.env`, `_config.php`, dumps, or local secrets

A normal GitHub source ZIP is not sufficient on hosting without SSH and Composer
because `vendor/` is not committed.

Download `h-script-<version>-shared-hosting.tar.gz` and `SHA256SUMS` from the
published GitHub release. Verify the archive checksum and Sigstore bundle.
Maintainers can build the same compiled package
locally with Docker. The `shared-release` target emits only the archive and
checksum:

```bash
docker buildx build \
  --target shared-release \
  --build-arg APP_VERSION=1.0.11 \
  --output type=local,dest=dist \
  .
(cd dist && sha256sum -c SHA256SUMS)
```

Installation procedure:

1. Create a dedicated MySQL database and user.
2. Extract the release into the site root.
3. Grant write access only to the runtime directories listed above.
4. Apply the [upload rules](#upload-rules). Confirm that `.htaccess` is active and private files return HTTP 403.
5. [Prepare the password and set `APP_DOMAIN`](#prepare-the-configurator-password).
6. Sign in at `/_cfg`, save the database connection, install and restrict file permissions.
7. [Configure the encryption key and cron token](#keys-and-cron-on-shared-hosting)
   before saving provider credentials. Enable the scheduler and check its statistics.
8. Test registration, login, mail delivery, and Turnstile over HTTPS.

Before an upgrade, back up MySQL, `upload/`, `_config.php`, and
`module/_config/pass`. Preserve your private key files and PHP environment
settings separately. Prefer the authenticated Configurator update page and an
official shared-hosting release archive: it verifies the archive, preserves
declared runtime paths, creates a verified backup before database changes, and
leaves a stopped run resumable. Never delete runtime data or use auto-install as
an updater. For CLI diagnosis use `php bin/update.php status`; test SQL recovery
against a separate empty database with `php bin/backup.php restore` before any
live restore.

### Keys and cron on shared hosting

**Use two independent random values.** You create both. There is no default
cron token to look up in the admin panel.

| Value | Where to put it | What it does |
| --- | --- | --- |
| `APP_DATA_KEY` | Save the key in a private file. Set `APP_DATA_KEY_FILE` to its absolute path in web PHP. | Encrypts saved integration credentials. Keep the original key across updates and restores. |
| `CRON_TOKEN` | Set the raw token in web PHP. Put the same token in the scheduler's private HTTP header file. | Authorizes `POST /cron`. It must be at least 32 characters. |

**Existing installation?** Back up the current key separately from the database
and reuse it. Replacing it can make stored secrets unreadable. A missing cron
token can be replaced on both sides without changing the encryption key.

#### 1. Create the files

Choose a private directory outside **all** web roots, for example
`/home/ACCOUNT/.hscript` next to `public_html`. Replace `ACCOUNT` with your
account name and use the absolute paths shown by your host. The examples assume
PHP and cron run as the account owner. Use permissions `0700` on the directory
and `0600` on both files. Ask the host for private access if the users differ.

**Hosting panel, no SSH.** In a password manager generate two separate random
64-character hexadecimal strings. Save the first alone in `hscript.key`.
Create `cron.header` with a single line, replacing `YOUR_CRON_TOKEN` with the
second string. Use plain text without quotes or a byte order mark.

```text
X-HScript-Cron-Token: YOUR_CRON_TOKEN
```

**Alternatively, with SSH.** For a fresh installation only, run this once.
It stops if the directory already exists and does not print either secret.

```sh
(
  set -euC
  umask 077
  dir="$HOME/.hscript"
  mkdir -m 700 "$dir"
  openssl rand -base64 32 > "$dir/hscript.key"
  token=$(openssl rand -hex 32)
  printf 'X-HScript-Cron-Token: %s\n' "$token" > "$dir/cron.header"
  unset token
  chmod 600 "$dir/hscript.key" "$dir/cron.header"
)
```

#### 2. Configure web PHP

In the host's private PHP environment settings, set `APP_DATA_KEY_FILE` to
`/home/ACCOUNT/.hscript/hscript.key` and `CRON_TOKEN` to just the value after
the space in `cron.header`. Do not include the header name, quotes or a newline.
Apply the settings to the site's PHP process. A shell export or a copied Docker
`.env` does not configure a shared installation.

If the host supports Apache `mod_env` and passes `SetEnv` to PHP, the directives
are shown below. Prefer private server configuration. The path directive can
also go in the site's `.htaccess` beside `rw.php`. Only put the token there if
the host protects that file from downloads and other accounts. Never commit it
or keep editor copies in the site. Recheck local directives after updates.

```apache
SetEnv APP_DOMAIN "example.com"
SetEnv APP_DATA_KEY_FILE "/home/ACCOUNT/.hscript/hscript.key"
SetEnv CRON_TOKEN "YOUR_CRON_TOKEN"
```

Use one configuration method per value. If PHP cannot read private files,
a protected `APP_DATA_KEY` environment value can replace `APP_DATA_KEY_FILE`.
The HTTP endpoint reads `CRON_TOKEN` directly. It does not read `CRON_TOKEN_FILE`.
The scheduler runs separately and cannot rely on inheriting Apache variables.

#### 3. Schedule and verify

Set the hosting panel to **every minute** (`* * * * *`). Paste only the command
in the command field. Replace the example path and URL with your own. Use the
final HTTPS URL, including the installation subdirectory if applicable. With
curl 7.55.0 or later, `-H @file` reads the header without exposing the token
in the command. Use the full path to curl if required by the host.

```sh
curl -q --proto '=https' -fsS --max-time 50 -X POST -H @/home/ACCOUNT/.hscript/cron.header -o /dev/null 'https://example.invalid/cron'
```

In **Admin > Settings > Scheduler**, enable the scheduler and save. Record
a module's last run, wait for its next scheduled interval and refresh without
clicking **Run manually**. A successful manual run only tests the admin path.
An empty HTTP response is normal. HTTP success alone does not prove that the
jobs finished.

| Symptom | What to check |
| --- | --- |
| Asked to configure `APP_DATA_KEY` | Check the absolute path, PHP file permissions, `open_basedir` and PHP OpenSSL. Restore the original key if encrypted settings already exist. |
| HTTP 403 | Check POST, the exact header and raw token on the PHP side. Verify that the host forwards the header. |
| Redirect or 404 | Use the final HTTPS host and correct path. Check rewrite rules. Do not follow redirects with this header or disable TLS verification. |
| HTTP 500 after `SetEnv` | Undo only the new directives and ask the provider to set the variables for PHP. |
| Last run stays unchanged | Check the enable switch, module interval, hosting cron log, curl path and version, and header file ownership. |

Keep secrets out of URLs, support messages, verbose traces and public files.
Rotate a disclosed cron token in PHP and the header file together.

#### Other credentials

- Create a dedicated MySQL user in the host panel. Enter its credentials in
  `/_cfg`. The configurator writes the installation ID into `_config.php`.
  Preserve this file and `module/_config/pass`. Set different passwords for
  the configurator and the administrator account.
- Obtain Turnstile keys from Cloudflare for the site domain. Only the site
  key is public. Enter SMTP credentials from your mail host and payment/API
  credentials from each provider in their respective settings after configuring
  the data key. Keep provider credentials separate from both local secrets.
- Docker Compose passes `CRON_TOKEN` to the app and its cron service. Configure
  `APP_DATA_KEY` separately in protected host settings. Do not add a second
  scheduled call. For deployment via CI, provision runtime secrets on the
  target host, outside the image and build logs.

## Docker environment variables

The complete reference is `docker/env.example`.

### Application and image

| Variable | Purpose |
| --- | --- |
| `APP_ENV`, `APP_DEBUG` | Environment and diagnostic output; use `production` and `0` in production. |
| `APP_IMAGE` | Local image name, Docker Hub repository, or GHCR package. |
| `APP_IMAGE_TAG` | Exact release tag, for example `1.0.11`. |
| `APP_IMAGE_REF` | Optional `repository@sha256:...`; overrides the image/tag pair. Staging always sets it. |
| `APP_PULL_POLICY` | `build` for source builds or `always` for registry images. |
| `APP_DOMAIN` | Public hostname without scheme, path or port. Required for confirmation links. |
| `APP_SYS_ID` | Stable system secret/identifier; keep it stable after installation. |
| `APP_SYS_MAIL` | Default installation email; used for the main administrator, sender and system-notification fallbacks unless their dedicated overrides are set. |
| `APP_CFG_LINK` | Configurator path; defaults to `_cfg`. |
| `APP_DEMO_MODE` | Enables demo restrictions without rewriting existing users. |
| `APP_BIND_IP` | Host IP used for the published application port; defaults to `127.0.0.1`. Use the server's Tailscale IPv4 for private remote access. |
| `APP_PORT` | Host port mapped to container port 80. |
| `APP_EXTERNAL_NETWORK` | Existing external reverse-proxy network. |
| `APP_NETWORK_ALIAS` | Application alias on the external proxy network. |
| `TRUSTED_PROXY_CIDRS` | Exact reverse-proxy CIDRs allowed to supply forwarded headers. Defaults to loopback only. Strip untrusted incoming headers at the edge. |
| `CLOUDFLARE_PROXY_CIDRS` | Leave empty unless Cloudflare connects directly. Only addresses in both proxy lists can supply `CF-Connecting-IP`. Keep the edge ranges current. For an intermediate proxy, strip this header and use a sanitized `X-Forwarded-For` chain. |
| `OBSERVABILITY_LOG_PATH`, `OBSERVABILITY_METRICS_PATH` | Absolute operator-only NDJSON paths consumed by the external logs/metrics collector. |
| `NDJSON_ROTATED_FILES`, `NDJSON_RETENTION_DAYS`, `CSP_LOG_MAX_BYTES` | Rotation count (1–100, default 7), required observation days (1–90, default 7), and CSP per-file byte bound (default 20 MiB). |
| `OBSERVABILITY_LOG_MAX_BYTES`, `OBSERVABILITY_METRICS_MAX_BYTES` | Per-file bounds; active file plus `NDJSON_ROTATED_FILES` private generations (default 7). |
| `OBSERVABILITY_CRON_MAX_AGE_SECONDS` | Maximum age of the last application cron heartbeat. |
| `OBSERVABILITY_QUEUE_MAX_DEPTH`, `OBSERVABILITY_QUEUE_MAX_AGE_SECONDS`, `OBSERVABILITY_QUEUE_MAX_FAILED` | Queue readiness and alert thresholds. |
| `OBSERVABILITY_DNS_BACKLOG_MAX` | Maximum collector DNS verification backlog. |
| `OBSERVABILITY_DB_SLOW_MS` | Slow-query event threshold; query text and parameters are never logged. |
| `OBSERVABILITY_ALERT_WINDOW_SECONDS`, `OBSERVABILITY_HTTP_ERROR_THRESHOLD`, `OBSERVABILITY_SESSION_FAILURE_THRESHOLD` | External-collector evaluation window and request/session thresholds. |
| `OBSERVABILITY_TELEMETRY_FAILURE_THRESHOLD`, `OBSERVABILITY_GATEWAY_FAILURE_THRESHOLD` | External-collector failure thresholds for telemetry and gateway attempts. |
| `OBSERVABILITY_ALERT_COMMAND` | Optional absolute fail-open notifier executable receiving a restricted alert JSON path. |
| `TELEMETRY_ENDPOINT` | Installation collector; defaults to `https://h-script.com/api/v1/installations`. |
| `INSTALL_TELEMETRY_STATS` | `1` sends public aggregates; `0` sends mandatory installation data only. |
| `TELEMETRY_COLLECTOR_ENABLED` | Enables incoming collector APIs on the central instance only. |
| `TELEMETRY_INGESTION_ENABLED` | Independently enables authenticated registration/report ingestion on the central collector only. |
| `TELEMETRY_COLLECTOR_DOMAIN` | Domain allowed to host collector APIs and administration. |
| `TELEMETRY_RATE_LIMIT` | Collector requests per IP per minute; defaults to `30`. |

`APP_SYS_ID` must remain stable because it identifies the installation.
Docker database credentials are read directly from environment variables or
mounted secret files and are not persisted in `_config.php`.

For staging, set the host environment variable `APP_BIND_IP`
with the server's Tailscale IPv4 (normally in `100.64.0.0/10`). Compose then
publishes `${APP_PORT}` only on that address. Keep the `127.0.0.1` default when
the port should be reachable only from the host; the external proxy network can
still reach the `app` service directly on container port 80.

When a separate Nginx/Authelia gateway reaches H-Script over Tailscale, also
set the host environment variable `TRUSTED_PROXY_CIDRS` with the
gateway's exact Tailscale address and `/32` suffix. It is not a secret and does
not need masking, but it should be protected with the deployment environment.
Do not use the whole Tailscale or private-network range.

Verify the source IP actually seen by the application. Tailscale forwarding SNAT
can replace the gateway address with a Docker bridge address; with HTTPS enforced,
this causes repeated redirects to the same HTTPS URL because forwarded headers
are correctly rejected. Preserve the gateway source address in the network path
instead of trusting an entire Docker subnet. On a dedicated application host,
`tailscale set --snat-subnet-routes=false` can preserve it, but review advertised
subnet/exit routes and return routing before changing this host-wide setting.

An optional gateway VPS can run both public Nginx and Authelia, require 1FA or
2FA only for chosen routes, and proxy H-Script to its second VPS over a private
Tailscale connection. H-Script does not embed or run Authelia, and its built-in
authorization remains active. The two-server setup, proxy-bypass controls and
machine-route exclusions have complete copy-ready examples in
[`docker/authelia/`](docker/authelia/README.md).

### Database, Redis, and scheduler

| Variable | Purpose |
| --- | --- |
| `DB_NAME`, `DB_USER`, `DB_PASSWORD` | Application MySQL connection. |
| `MYSQL_ROOT_PASSWORD` | MySQL container root password. |
| `DB_TYPE` | H-Script SQL driver type; the supplied MySQL/PDO setup uses `1`. |
| `REDIS_ENABLED` | `1` enables caching; `0` selects fail-open no-cache operation. |
| `REDIS_HOST`, `REDIS_PORT`, `REDIS_DB` | Redis connection. |
| `REDIS_PASSWORD`, `REDIS_PREFIX` | Redis password and key prefix. |
| `CRON_ENABLED` | Enables the separate Compose `cron` service. |
| `CRON_TOKEN` | Required random secret (at least 32 characters) shared by the application and scheduler; set it as a protected host secret for staging deployment. |
| `CRON_INTERVAL_SECONDS` | Scheduler interval; defaults to 60 seconds. |
| `CRON_URL`, `CRON_HOST_HEADER` | Internal scheduler URL and optional Host header. |
| `CRON_TIMEOUT_SECONDS`, `CRON_START_DELAY_SECONDS` | Per-call timeout and initial delay. |

### Backup and update

| Variable | Purpose |
| --- | --- |
| `BACKUP_STORAGE_PATH` | Absolute backup directory outside the document root when possible; an in-root directory must have effective web access denial. |
| `BACKUP_MAX_BYTES`, `BACKUP_MIN_FREE_BYTES` | Hard archive-size and remaining-free-space limits checked before publication. |
| `BACKUP_RETENTION_COUNT`, `BACKUP_RETENTION_DAYS` | Local retention limits; an unfinished update protects its attached backup. |
| `BACKUP_MYSQLDUMP_PATH`, `BACKUP_MYSQL_PATH` | Optional absolute paths to dump and restore clients. |
| `RESTORE_MAX_STATEMENT_BYTES` | Maximum statement size for the bounded PDO streaming fallback when the system MySQL client cannot authenticate to MySQL 8.4. |
| `RECOVERY_ENABLED`, `RECOVERY_BACKUP_INTERVAL_SECONDS` | Enables the recovery scheduler and sets its interval; keep it within the strictest configured RPO. |
| `RECOVERY_RUNTIME_ROOT`, `RECOVERY_RUNTIME_PATHS` | Runtime source and exact supported allowlist (`upload` plus custom themes by default). |
| `RECOVERY_INCLUDE_PROTECTED_CONFIG` | Explicit opt-in for exact configuration/hash paths; `.env` remains forbidden. |
| `RECOVERY_*_RPO_SECONDS`, `RECOVERY_*_RTO_SECONDS`, `RECOVERY_DRILL_MAX_AGE_SECONDS` | Environment-owned objectives for CMS, collector and service-token registry plus maximum drill age. |
| `RECOVERY_ROW_BOUNDS_FILE`, `RECOVERY_DRILL_DB_*` | Environment row-count policy and credentials for randomly named disposable drill databases. |
| `RECOVERY_ALERT_COMMAND` | Optional absolute fail-open notifier executable receiving only the restricted alert-file path. |
| `UPDATE_WORK_PATH` | Protected work directory for packages, journals, baselines, and resumable run state. |
| `UPDATE_MAX_PACKAGE_BYTES`, `UPDATE_MAX_UNPACKED_BYTES`, `UPDATE_MAX_FILES` | Package and extraction limits. |
| `UPDATE_MIN_FREE_BYTES`, `UPDATE_RETENTION_COUNT` | Update free-space and prepared-package retention limits. |

Backup manifests contain the SHA-256 checksum, exact schema/application
versions, table inventory, adapter, and verification status. Partial archives
are never published. `RESTORE_DB_PASSWORD` and `RESTORE_DB_PASSWORD_FILE` apply
only to the explicitly named restore target and are not application settings.

Backup storage contains sensitive SQL and may contain protected configuration.
Since `1.0.7`, the runtime uses owner-only directories (`0700`) and files (`0600`);
Docker startup tightens existing files in `/var/www/shared/backup`. Run manual
backup/recovery commands as the application user (`--user www-data` in Docker),
not root, so the web updater can read its private archives. Apache denies both
`/backup/` and the resolved volume. An external nginx serving these files itself
must also deny that location; `.htaccess` alone does not protect nginx.
Never mount backup storage into a public file server. Configurator downloads
require its separate authenticated session and a valid CSRF token.

These restrictions do not protect against a compromised root/application account
or loss of the host. Keep independent copies with the external backup tools you
operate; H-Script does not copy backups to another server or encrypt archives.

### Adding browser actions

Record the method, access level, ownership, demo policy and expected response
in `ci/security/route-matrix.json`. For cookie-based writes, check the POST
method and the appropriate form or session token in the controller. Recheck
ownership when writing the record. A missing Origin header still requires a
token. List any alternate authentication and replay controls in the matrix.

Add a refusal case and verify unchanged data with the isolated HTTP fixtures.
Check both HTML and HTMX redirects. Run the component, database and browser
jobs before release. Document any new template exception in the browser
inventory with its justification and a regression test.

### Security and initial installation

| Variable | Purpose |
| --- | --- |
| `CONFIGURATOR_PASSWORD` | Independent configurator password; mandatory in production. |
| `CONFIGURATOR_ALLOWED_CIDRS` | Optional comma-separated IPv4/IPv6 CIDR allowlist for the Configurator. |
| `APP_DATA_KEY` | Long random key for authenticated encryption of persisted integration secrets; mandatory in production. |
| `ALLOW_EMPTY_CONFIGURATOR_PASSWORD` | Local-only exception. With a missing or empty password file the configurator stays disabled and the health check uses the home page. Keep `0` in production. |
| `REQUIRE_TURNSTILE` | Requires configured Turnstile keys at startup. |
| `TURNSTILE_SITE_KEY`, `TURNSTILE_SECRET_KEY` | Public and secret Turnstile keys. |
| `SESSION_COOKIE_SECURE`, `SESSION_COOKIE_SAMESITE`, `SESSION_GC_MAXLIFETIME` | Session cookie policy and server-side lifetime in seconds; the default lifetime is 30 days while application idle limits remain authoritative. |
| `APP_AUTO_INSTALL` | One-time schema bootstrap on an empty database; return to `0`. |
| `INSTALL_ADMIN_*` | First main administrator credentials, PIN, and secret answer. |
| `INSTALL_DEMO_ADMIN_*` | Separate demo administrator when demo mode is enabled. |
| `INSTALL_MAIL_HOST`, `INSTALL_MAIL_PORT` | Initial SMTP endpoint. |
| `INSTALL_MAIL_SECURE` | `1` enables STARTTLS, or SMTPS when port 465 is selected. |
| `INSTALL_MAIL_USERNAME`, `INSTALL_MAIL_PASSWORD` | Initial SMTP credentials; both may be empty only for a trusted unauthenticated relay. |
| `INSTALL_MAIL_FROM_ADDRESS` | Optional initial `Sys.NotifyMail` sender override; defaults to `APP_SYS_MAIL`. |
| `INSTALL_MAIL_ADMIN_ADDRESS` | Optional initial `Sys.AdminMail` notification destination override; defaults to `INSTALL_ADMIN_MAIL`, then `APP_SYS_MAIL`. |
| `INSTALL_MAIL_ADMIN_LANG` | Initial administrator email language, such as `en` or `ru`. |
| `INSTALL_NO_LOGINS`, `INSTALL_INT_CURR`, `INSTALL_INT_CURR_ID` | Initial login policy and internal currency. |
| `INTEGRITY_SCAN_BATCH_FILES`, `INTEGRITY_SCAN_MAX_SECONDS` | Bound one local file-integrity pass; an interrupted scan resumes from its saved cursor. |
| `INTEGRITY_SCAN_MAX_FILES`, `INTEGRITY_SCAN_MAX_FINDINGS` | Hard limits for scanned files and persisted findings. |
| `INTEGRITY_NOTIFY` | `1` sends one generic administrator notification for each new critical change set. |

After the first successful installation, the following bootstrap variables are no
longer needed: `APP_INSTALL_FORCE` (removed completely), `APP_AUTO_INSTALL`, and
all `INSTALL_*` bootstrap variables. `APP_AUTO_INSTALL` may instead remain
explicitly set to `0`. Variables whose names start with `UPDATE_` are current
only when they also appear in `docker/env.example`; old feed, channel,
public-key, or signature variables are not read by the updater.

The authenticated Configurator **Security** page shows production preflight,
official-release file integrity and a redacted action audit. All Twig templates
are customizable and do not trigger a critical alert by themselves. Unexpected
executable files in writable or template directories remain critical. An
operator can start a scan there; the open page continues bounded, CSRF-protected
batches automatically without repeated Resume clicks. Closing the page leaves
the saved cursor for cron, which checks daily and resumes unfinished work after
five minutes. A changed verified release baseline starts a fresh scan rather
than reusing the old cursor. Cron is unavailable while a required schema update
blocks public traffic, but the authenticated Security page can still scan files.
Network/authentication errors stop automatic requests and leave a manual retry.
Every finding
includes the relative file path, modification time and check time. Critical
changes remain visible in both the Configurator and the main administration
header until the files are restored, even after acknowledgement. The installed
integrity baseline changes only after a verified official update is activated
successfully.

Sensitive values support Docker-style `*_FILE` variants, including
`APP_DATA_KEY_FILE`, `DB_PASSWORD_FILE`, `MYSQL_ROOT_PASSWORD_FILE`,
`CONFIGURATOR_PASSWORD_FILE`, `TURNSTILE_SECRET_KEY_FILE`, and
`INSTALL_MAIL_PASSWORD_FILE`. Do not set a plain value and its `_FILE` variant
at the same time.

#### Session settings on the host

Keep `APP_DATA_KEY` stable in protected host storage. Use at least 32 random
bytes. Changing it requires re-encrypting stored payment and wallet parameters.
Set `SESSION_GC_MAXLIFETIME=2592000` for an explicit 30-day session lifetime.
Configure ePochta through **Admin > Settings > SMS**.

#### Initial mail settings

Mail variables seed `Cfg` only during the first empty-database bootstrap with
`APP_AUTO_INSTALL=1`. With `APP_AUTO_INSTALL=0`, redeployment does not overwrite
mail settings changed in administration. Existing installations should either
keep using **Admin > Settings > Mail** or intentionally recreate an empty
database; auto-install must not be enabled as an update mechanism.

Set `INSTALL_MAIL_HOST`, `INSTALL_MAIL_PORT`, `INSTALL_MAIL_SECURE` and
`INSTALL_MAIL_USERNAME` on the host. Keep `INSTALL_MAIL_PASSWORD` private.
Prefer a mounted `INSTALL_MAIL_PASSWORD_FILE`. The alternative
`INSTALL_MAIL_PASSWORD_B64` transport handles literal dollar signs but provides
no encryption. Select one password source. Use `INSTALL_MAIL_FROM_ADDRESS`,
`INSTALL_MAIL_ADMIN_ADDRESS` and `INSTALL_MAIL_ADMIN_LANG` for overrides.
The default address comes from `APP_SYS_MAIL`.

## Optional H-Script ID client

On an independent HTTPS site, a level 99 administrator can start pairing in
`/admin/account/setup` under H-Script ID. Check the exact site domain before
confirming in ID. Hub verifies the domain and the site stores its own credentials
outside the public directory. Keep your local administrator login available.
A user with an existing account should sign in locally and link it from the
security settings. Matching email addresses do not link accounts.

Docker uses `/var/www/shared/config/hsid` on the persistent configuration volume.
On shared hosting the default private directory is a sibling of the document
root named `.hsid-<document-root-name>`. If PHP cannot create it, set
`HSID_PRIVATE_DIR` to a dedicated absolute path outside the site (environment
or PHP constant). The directory must belong to the PHP user with mode 0700.
Keep its files private (0600), include them in protected backups, and never
copy credentials to a second installation. The ID service, Hub server and
their private configuration are separate from this client.

## Installation registry and telemetry

Telemetry has two layers:

1. Mandatory system registration sends the domain, H-Script version,
   installation date, and a random installation ID. A daily authenticated
   heartbeat repeats the installation identity, current version and report
   sequence. This layer cannot be disabled in the installer or administration
   interface.
2. Public statistics are enabled by default and send numeric aggregates such as
   user counts, online users, incoming funds, payouts, and other totals grouped
   by currency. They can be disabled independently in
   the **H-Script Hub** section of the installation configurator (default `/_cfg?hub`).
   Use your configured path and configurator password. Existing preferences
   and the installation ID carry over. Opening this section does not send a
   report or connect H-Script ID. A site administrator session alone does
   not grant configurator access. The old `/admin/setup/telemetry` route is
   retired. Demo installations cannot share public statistics.

Logins, email addresses, user IPs, individual operations, payout destinations,
passwords and gateway keys are excluded from reports. The collector receives
the sharing preference and derives the source server IP from the request. Clients cannot
submit an `ip` field. It retains at most 20 unique addresses per installation
and removes observations older than 90 days. Passive DNS follows bounded
A/AAAA/CNAME lookups and records `matched`, `mismatch`, `unresolved`, or
`invalid` with a cached snapshot. A DNS match controls aggregate eligibility;
it is not proof of domain ownership. Installation owners should disclose
mandatory registration in their own documentation and privacy policy.

Docker installation defaults:

```env
INSTALL_TELEMETRY_STATS=1
TELEMETRY_ENDPOINT=https://h-script.com/api/v1/installations
```

Set `INSTALL_TELEMETRY_STATS=0` to transmit mandatory installation information
without public aggregates. Collector downtime does not block login, financial
operations, or scheduler execution; reporting is fail-open and records the last
status and next attempt for diagnostics. Manual requests are limited to one
every five minutes. Retries use the same persisted report and sequence for a
given UTC day. If the sharing preference has changed, the sender updates
registration and defers the next report until the next UTC day. It never
resends cached totals after sharing has been disabled.

### Central collector on h-script.com

Only the central instance should enable collector mode:

```env
TELEMETRY_COLLECTOR_ENABLED=1
TELEMETRY_INGESTION_ENABLED=1
TELEMETRY_COLLECTOR_DOMAIN=h-script.com
TELEMETRY_RATE_LIMIT=30
```

These values are ordinary visible CI/CD variables. They are configuration, not
secrets, so they do not need masking. Do not restore the removed shared
`TELEMETRY_READ_TOKEN` design.

Collector mode additionally requires the request host to match
`TELEMETRY_COLLECTOR_DOMAIN`, the explicit ingestion flag, and schema `1.0.1`.
This prevents a normal installed copy from exposing the central registry merely
because a local administrator has `uLevel=99`. Registration and daily reports
accept only exact JSON fields and types, enforce bounded values, require the
installation Bearer token, reject replay/conflicting sequences, and record the
server-observed source IP. Demo users never authorize these endpoints; demo mode
only forces optional business aggregates off for the installation-side sender.

Roles are intentionally separate:

- `uLevel=99`: main collector administrator; manages installations, collector
  accounts, and token ownership.
- `uLevel=10`: external collector consumer; can issue, reissue, pause, and revoke
  only its own `hst_` service tokens.
- `uLevel=90` and ordinary administrators: no collector token authority.
- Demo administrators never see collector or telemetry management data.

Service tokens use this format:

```text
hst_<64 lowercase hexadecimal characters>
```

Only the SHA-256 hash is stored. The plaintext secret is shown once. The main
administrator may issue a token only for an active `uLevel=10` account and sees
a collector-account summary. Each consumer should receive its own expiring
token so it can be revoked and audited independently.

Public aggregate endpoint:

```text
GET /api/v1/installations/public-stats
```

Protected service endpoint:

```text
GET /api/v1/installations/stats?page=1&per_page=25
Authorization: Bearer hst_<secret>
```

The protected list accepts `per_page=25|50|100` and filters `q`, `version`,
`connection`, `sharing`, `dns_status`, and exact normalized `ip`. The web
collector uses an independent `token_page`/`token_per_page` namespace for the
service-token list. Pages are stably ordered and capped at 100 rows; overall
summaries are separate aggregate queries. Token hashes and raw report bodies
are never selected. Full source IP, bounded IP history, and DNS snapshots are
shown only to a collector administrator with `telemetry_sensitive`; the service
API omits them.

Installation-side `hsi_` tokens authenticate only registration and heartbeat;
they cannot read collector data. Service `hst_` tokens cannot submit installation
reports.

The landing-page counters use collector `processed` and `platforms` values.
Public financial totals are self-reported and therefore are not independently
verified. The collector canonicalizes domains and counts only one active
installation with `dns_status=matched` per canonical domain to limit simple
duplication, but this passive DNS observation does not prevent an owner from
reporting false values. Future verified metrics require a separate ownership
challenge and an anti-fraud policy. Until that exists, label public totals as
reported aggregates rather than audited data.

After deploying collector tables for the first time, back up the database and
run the explicit configurator schema update once. Do not use auto-install or
forced installation as an update mechanism.

## Cryptocurrency rates

The balance scheduler loads keyless cryptocurrency exchange rates from the
Coinbase Data API over verified HTTPS. Enable individual currency updates in
**Admin > Balance > Settings**. A failed response does not overwrite the last
valid stored rate.

## REST API v1

Base path:

```text
/api/v1
```

Main resources:

| Method | Endpoint | Scope |
| --- | --- | --- |
| `GET` | `/api/v1/user` | `user:read` |
| `GET` | `/api/v1/balance` | `balance:read` |
| `GET` | `/api/v1/operations` | `operations:read` |
| `POST` | `/api/v1/deposit` | `deposit:write` |
| `POST` | `/api/v1/withdraw` | `withdraw:write` |

Use a per-user bearer token created in **Account > API access** or by an
administrator in **Settings > API**:

```http
Authorization: Bearer hs_<secret>
Accept: application/json
Content-Type: application/json
```

Token plaintext is shown once; only a hash is stored. Tokens support scopes,
expiration, suspension, reactivation, and permanent revocation.

Financial POST requests require `Idempotency-Key` (1–128 ASCII letters/digits
and `:._-`). Use a new key for each intended operation and the same key/body for
retries. Exact successful retries return the original status/data; changed
normalized input returns 409, and a missing/invalid key returns 400. Deposit
creation returns an authenticated cabinet `payment.checkout_url`; withdrawals
reserve funds and queue provider delivery (202/processing). Read operations for
current state.

New monetary API projections and financial POST snapshots use decimal strings:
wallet buckets/totals, operation amount/fee/net and currency limits retain all
six stored places (for example `"0.000001"`), independently of currency display
scale. Fee percentages retain their stored precision. Totals and net amounts
are calculated exactly and never serialized in scientific notation. Previously
completed idempotency receipts keep their original JSON values and types,
including numeric amounts; retries do not rewrite or reformat those snapshots.

Response envelope:

```json
{
  "success": true,
  "data": {},
  "error": null,
  "meta": {
    "timestamp": 1786380000,
    "version": "1.0"
  }
}
```

Rate limiting is applied independently by client IP and token. Responses include
`X-RateLimit-Limit`, `X-RateLimit-Remaining`, and `X-RateLimit-Reset`. The API is
stateless and does not create a browser session cookie.

## Development

Install dependencies and build CSS:

```bash
composer install
npm ci
npm run css:build
```

Watch Tailwind during UI work:

```bash
npm run css:watch
```

Application classes live in `src/` and use the `HScript\` namespace. Add a new
payment integration by implementing `PaymentGatewayInterface`, placing the class
in `src/Payment/Gateways/`, registering active IDs in `PaymentManager`, and adding
callback, deposit, withdrawal, and signature-validation tests.

### Financial test stand and phase 1 checks

The faker is `tests/fixtures/financial_stand.php`. Run it only on the local
`hs.local` copy, after creating and verifying a database backup. Run the following
commands from the local Compose directory that defines the `webserver` service.

```sh
docker compose exec -T -e APP_DOMAIN=hs.local webserver php /var/www/html/bin/backup.php create
# Verify the returned backup ID before seeding:
docker compose exec -T -e APP_DOMAIN=hs.local webserver php /var/www/html/bin/backup.php verify <backup-id>
docker compose exec -T -e APP_ENV=local -e APP_DOMAIN=hs.local -e H_SCRIPT_FINANCIAL_FIXTURE=1 webserver \
  php /var/www/html/tests/fixtures/financial_stand.php --users=256 --rounds=12
docker compose exec -T -e APP_ENV=local -e APP_DOMAIN=hs.local -e H_SCRIPT_FINANCIAL_FIXTURE=1 webserver \
  php /var/www/html/tests/fixtures/financial_stand.php --status
```

The default profile creates 256 basic accounts, USD/EUR/BTC operations, four
plans, deposits, referrals, cancellations and extensive fake content. Accounts
are marked `zz-fixture7-*`; content is marked `[FAKE-A7]`. A completed rerun is
idempotent. For marker-only cleanup use the same command with `--clear`; it
refuses cross-links to original records. Notifications and external payouts are
stubbed. Never run this against production or staging, and never use the
installer to reset an existing database.

Run the full phase 1 suite in disposable databases, without changing hs.local:

```sh
sh www/h-script-3/tests/financial_isolated.sh <application-image> mysql:8.4
sh www/h-script-3/tests/financial_isolated.sh <application-image> mariadb:10.11
sh www/h-script-3/tests/financial_isolated.sh <application-image> mariadb:11.4
```

This includes financial characterizations, phase-2 concurrency/failure tests,
snapshot fidelity/replay and faker lifecycle/cleanup checks. Known financial
defects remain explicit findings.

For registry crash/retry checks run `tests/idempotency_isolated.sh` with the
same application/database image arguments. For actual REST/callback/cabinet/admin
retries and application restart, use a cached Playwright image:

```sh
H_SCRIPT_FINANCIAL_BROWSER_IMAGE=<playwright-image> \
  sh www/h-script-3/tests/financial_http_isolated.sh <application-image> mysql:8.4
```

All runners create isolated databases/internal networks and clean up their own
resources. The HTTP fixture seeds only its fresh database and does not seed on
restart.

The financial matrix also runs `tests/financial_state_recovery.php`. Real SQL
triggers model a rejected update, a write that changes no row, and a write that
leaves the previous operation state. Confirmation, completion and cancellation
must roll back their financial effects when any intended field is not saved.
Receipt fields are verified under both changed-row and matched-row PDO semantics;
an identical CASHIN confirmation remains a valid no-op. The tests check deposit
top-up/withdrawal/close rollback and failures before transaction start, before
commit and after a successful commit whose response was lost. Only committed
results replay through a fresh connection; uncommitted work can retry. Every scenario checks all fixture
tables and reconciles the exact expected findings, including the separately
classified legacy BAL audit limitation. These faults exist only in guarded tests
on disposable databases; production code has no fault switch.

`tests/financial_concurrency.php` uses separate PHP workers and real SQL locks
to exercise distinct withdrawals/transfers, opposite transfers with a database
deadlock, competing deposit top-ups/withdrawals, duplicate accrual boundaries,
and callback/completion versus cancellation. A controlled overlapping session
commits a top-up or withdrawal after the accrual's initial owner lookup; the
accrual must use the current locked principal and state. Both terminal and
nonterminal periods, failed requests and fresh-process retries are reconciled
with exact expected balances and audit IDs. Barriers exist only in this guarded
fixture test. No production timing switch or schema migration is required.

`tests/financial_deposit_current.php` additionally checks opening limits and
group prerequisites after another SQL session commits, including hidden group
members and changed Plan policy. Nested callers use current deposit rows while
retaining transaction ownership; caller rollback preserves the other session's
committed changes. Ordinary UI reads retain their snapshot. These checks refresh
SQL deposit/Plan rows, without changing request configuration or exchange rates.

`tests/financial_manual_batch.php` runs distinct manual incoming/outgoing
settlements against the same currency and batch. SQL batch equality, including
case and the database collation, is preserved. Concurrent requests can complete
one source only; rejected requests retain their pending reservation. Both
REPEATABLE READ and READ COMMITTED, existing caller snapshots, genuine late SQL
failures and fresh-process success/refusal retries are checked on fixture data.
No provider request or queue worker runs in this suite.

`tests/financial_registration_once.php` checks one automatic bonus per account,
including aliases of the numeric user ID, changed bonus/rate/currency settings,
parallel activation calls, caller rollback and a late SQL failure after an earlier
currency and queued notification. Valid supported currencies keep their existing
rounding rules; invalid or unsupported amounts are skipped. All bonus currencies
and their durable receipt commit together. Registration activation, PIN, history
and queued notifications share the originating transaction. The confirmation
code is consumed only with that commit; a failed registration can retry its
unused code. Parallel activation keeps the original PIN and one registration
history. Session cookies and redirects follow the owner commit.
Completed legacy BONUS rows with memo `Bonus` have no registration event binding:
a current read preserves them and records `legacy_bonus_unbound` instead of
issuing more money or inventing historical provenance. Review ambiguous legacy
awards before making any additional manual payment. No historical row is repaired.
To test the actual previous-handler cutover, set
`H_SCRIPT_FINANCIAL_REGISTRATION_LEGACY_IMAGE` to an immutable application image
from before this guard when running the isolated matrix; both producer and
candidate use the same fresh fixture database, never the live installation.

`tests/financial_registration_recovery.php` checks genuine late SQL failures
at bonus insertion and final confirmation consumption, current used/expiry/IP
and blocked-account guards, nested caller rollback and normal source retries.
Previously consumed legacy confirmation codes and missing old awards are not
repaired automatically; investigate them through the read-only escalation process.

The matrix also runs generated sequential properties and a least-privilege
reconciliation CLI suite. Frozen seeds exercise currency scales 0/2/3/4/6/8,
fees, rates, operation sequences, deposit plans and valid acyclic referral trees.
A separate Python stdlib Decimal model predicts each balance and declared
source/sink (external settlement, commission, exchange, earnings or principal
return). Every successful/rejected/replayed step checks all fixture tables and
the exact known BAL audit counts and IDs. A failure prints its seed and operation
prefix for reproduction. This suite does not replace the parallel SQL tests.
To generate additional seeds, run from the local Compose root:

```sh
python3 www/h-script-3/tests/generators/financial_properties.py --seed 123 --seed 456 \
  > /tmp/financial-property-cases.json
H_SCRIPT_FINANCIAL_CANDIDATE=1 \
H_SCRIPT_FINANCIAL_PROPERTY_FILE=/tmp/financial-property-cases.json \
  sh www/h-script-3/tests/financial_isolated.sh <application-image> mysql:8.4
```

The supplied cases are mounted read-only into the disposable database runner.
The generator has no database access. Test entry points require CLI and the
fixture environment, and remain excluded from production distributions.

The HTTP suite also checks current YooMoney HMAC-SHA256 and CoinPayments signed
raw-body callbacks, tampering, original amounts, time, pending notifications
and concurrent settlement. The isolated financial runner includes
`tests/financial_webhook_contract.php` for amount/receiver/precision races,
immutable payout reservation and late authenticated replay checks.
Run `php tests/gateway_webhooks.php` for the offline verification contracts,
including registered gateways' configuration guards and the public YooMoney example.
The callback inventory is `tests/fixtures/gateway_contract_profiles.json` for
all 30 registered IDs. Automatic callbacks must pass an accepted incoming
profile; other profiles and all outgoing callbacks return unsupported.
EA/EAT/EAT1/BSC/BSCT/XRPA/TRA/TRAT, ACR and PKAU/PKAR also refuse automated
invoice, payout and balance transport, including stale saved automation flags.
Their configuration and history remain available. SB/BW retain manual review.

CoinPayments accepts IPN version 1.0 and its required identifier, raw-body
HMAC-SHA512, original merchant/key binding and exact decimal amounts. Automatic
receipt IDs are limited to 39 ASCII letters, digits or hyphens; longer provider
IDs require reconciliation before any callback claim. The checkout uses the
legacy CoinPayments payment-button endpoint. YooMoney uses HMAC-SHA256 and a
39-byte receipt-ID limit. Its original encrypted checkout freezes the receiving
wallet and notification-key hash before provider I/O, since notifications have
no signed receiver field. Missing original profiles or changed keys/receivers
require reconciliation; they are never rebuilt from current settings.

WebMoney requires SHA256 `LMI_HASH2` and an explicitly configured IANA timezone
in the ordinary SCI settings. Confirm the notification timezone for the merchant
before configuring it; the application supplies no default. The original
checkout freezes that timezone, key hash, receiving purse and UTF-8 BASE64
description. Invalid dates, daylight-saving gaps/ambiguous times and timestamps
before order creation minus 300 seconds or beyond current time plus 300 seconds
are rejected at first acceptance. Exact accepted retries retain their original
time proof. HASH-only, SIGN and positive-HOLD notifications are unsupported.
Unsigned prerequest validates an existing protected order before replying YES;
it never credits funds. Missing original proof requires reconciliation.

Paykassa crypto deposits (PKB/PKE/PKL) confirm the exact notification token
through SCI 0.4 and bind merchant, amount, asset, receiver and invoice to the
saved encrypted checkout. Original invoice, key and receiver checks run before
any verification request. A durable merchant/key budget defaults to 10 requests
per minute, with a 30-second per-order cooldown. To change the bounded limit,
set `PAYKASSA_VERIFICATION_BUDGET_PER_MINUTE` to an integer from 1 through 1000;
invalid values fail closed. Failed or uncertain requests consume the budget.
A verified token digest is cached for seven days; exact retries avoid provider
I/O and still recheck original intent/configuration. Different tokens cannot
reuse that verification. Partial payments, old URL-only checkouts and missing
original profiles require reconciliation. Payout modernization remains separate.
Run `php tests/paykassa_callbacks.php` for socket-free transport checks; the
financial matrix includes original-invoice and quota/cache concurrency tests.

For the actual Paykassa deposit form, callbacks, concurrent settlement and
restart replay, run from the Compose root:

```sh
H_SCRIPT_FINANCIAL_BROWSER_IMAGE=<cached-playwright-image> \
  sh www/h-script-3/tests/paykassa_http_isolated.sh <application-image> mysql:8.4
```

This creates a disposable database and internal network. Its provider double
is mounted read-only outside the document root and enabled only by the test
runner; it never connects to Paykassa. No fixture hook is installed in the
production application. Release CI runs this suite against the candidate.

Volet automatic incoming settlement currently supports AC/USD, full same-asset
SCI payments with zero provider and H-Script commissions. Configure both SCI
and API credentials, including the receiving wallet. The encrypted checkout
freezes credentials, amount, precision and local commission policy; changes
require reconciliation. A signed notification is confirmed through authenticated
order and transaction lookups. Nonzero fees, conversion, partial payments, ACR
and older checkouts without this proof are unsupported for automatic settlement.
Run `php tests/volet_callbacks.php` for offline checks; the financial matrix
includes SQL tests. The isolated HTTP runner is `tests/volet_http_isolated.sh`,
using the same image arguments and browser environment as the Paykassa runner.

Automatic fixed-amount inbound settlement preserves the operation's agreed gross amount and
local commission. Checkout commits that intent before contacting a provider;
later percentage, minimum, maximum or amount-range policy edits apply to new
orders, while an existing invoice retains its original fee. Changes to its
operation amount, commission, currency or precision require reconciliation.
The bounded CoinPayments profile without a checkout freezes the locked
operation, merchant and key at its first authenticated acceptance; providers
that require an original invoice cannot use this path. Older invoices and callback identities without
this immutable proof require reconciliation, including completed retries;
the proof is never reconstructed from an editable receipt or current policy.
Volet's stricter zero-fee profile still applies. The financial matrix includes
`tests/financial_inbound_intent.php` with fee-policy and concurrent replay checks.
For the actual deposit/pay form, post-invoice fee edits and callback/restart
checks, run `tests/inbound_http_isolated.sh` with the same Compose-root image
arguments and browser environment as the Paykassa runner.

Run `php tests/gateway_callback_policy.php` for registry policy and frozen
sanitized wire cases. For unsupported callbacks, transaction-ID bounds and
unconfigured WebMoney timezone, run `tests/gateway_policy_http_isolated.sh`
with the same image arguments and browser environment. Each isolated HTTP
runner saves private captures under `dist/financial/<unique-run-name>`:
synthetic request/response bytes, body hashes matched to server audit outcomes,
image identity, provider-double metadata and financial SQL projections.
The fixtures identify published examples and synthetic data explicitly;
these captures establish local behavior, while real merchant compatibility
remains a separate operational check. Tests and fixture files are excluded
from release artifacts and reject HTTP execution even if mounted locally.

New PAW VARY invoices retain the requested fiat amount, deposit limits and
commission rules at issue time. H-Script checks the actual payment against
those limits and calculates the fee on the amount received. It credits the
difference once. Payments outside the limits or at or below the fee require
manual reconciliation. If a rate change prevents issuing an invoice for a
pending operation, start a new operation.

For outstanding invoices issued before this change, automatic settlement
requires the exact requested amount. Reconcile partial and excess payments
manually. Previously settled payments keep their recorded amount and fee.

Sandbox invoices are simulated and have no hosted checkout. Webhook delivery
requires public HTTPS.
Automated PAW payouts remain disabled.

Partner registration for PAW Payments is informational and does not require
an attribution API. H-Script cashback is
paid manually after reconciling transactions in PAW; automatic cashback is
outside the integration. Connect PAW through the ordinary payment-system form at
`/admin/curr?add`, enter the shared key once and select the accounting currencies.
Apply the backup-protected schema `1.0.12` update before enabling top-ups in each
currency. New connections are disabled by default; automatic PAW payouts remain
unavailable.

To replay the populated local stand itself, capture a private read-only
projection and supply its container path to each matrix command:

```sh
umask 077
mkdir -p www/h-script-3/dist/financial
chmod 700 www/h-script-3/dist/financial
docker compose exec -T -e APP_DOMAIN=hs.local webserver \
  php /var/www/html/bin/financial-reconcile.php --snapshot > www/h-script-3/dist/financial/populated.json
chmod 600 www/h-script-3/dist/financial/populated.json
H_SCRIPT_FINANCIAL_SNAPSHOT_FILE=/var/www/html/dist/financial/populated.json \
  sh www/h-script-3/tests/financial_isolated.sh <application-image> mysql:8.4
```

Repeat the last command with `mariadb:10.11` and `mariadb:11.4`. The projection
retains internal numeric IDs for investigation; keep it private. It is not a
restorable application backup. `bin/financial-reconcile.php` only reads data;
`--queries` prints its SQL, `--json` prints the classified-check report, and
`--text` prints the same counts and bounded record IDs for an operator.
The check uses one repeatable read-only snapshot, including transactional `Cfg`
for inherited currency precision. Scales through 8 are valid; individual writes
still refuse values that cannot be represented exactly in SQL's 6 places.
Snapshot format `hscript-financial-audit-v2` includes only sanitized inherited
precision in addition to its seven financial projections. Recapture old v1
projections before replaying them; their missing configuration context cannot
certify the current report. No database migration is required.

The eight-table snapshot does not include `IdempotencyKeys`; its
`referral_receipts_not_in_audit_snapshot` limitation means the report does not
verify the newer source-to-REF receipt bindings. Use the original receipt and
operation IDs during investigation. It cannot reconstruct an old unbound
referral event or a complete historical ledger.

New BAL history entries store the currency, signed change in total balance
and source operation ID when supplied. Earlier entries affected by F01 remain
unchanged. The read-only check `balance_history_incomplete` still reports zero
fields. A transfer between buckets can have a zero net change, and a direct
adjustment can lack an operation ID. Check each finding against its source
before drawing conclusions.

The invariant suite retains two explicit characterizations. Legacy `BUY2` has
no supported confirmation/completion implementation (F10), and trusted direct
core CASHIN calls can adjust an amount (F11). `BUY2` settlement is unavailable;
existing records require operator review. F11 does not describe an authenticated
gateway callback: supported automated settlement checks the original signed
intent, currency and amount before changing funds. Investigate any unexplained
record using the escalation process below. No historical balance or award is
repaired automatically.

Use a dedicated account with SELECT on `Users`, `Wallets`, `Opers`, `Deps`,
`Currs`, `Plans`, `Hist` and `Cfg`. The CLI loads no application bootstrap and
does not execute auth, workers, telemetry, provider calls, migrations or repairs.
JSON/text modes exit 0 for clear, 2 for findings, 1 for diagnostic failure and
64 for invalid arguments. Snapshot exit 0 means successful export, including
exports containing findings; use JSON/text to assess the reconciliation result.

Before merging financial changes, require installed component checks, the full
financial and idempotency matrices on all three supported databases, and actual
financial HTTP tests including application restart. Before staging promotion or
release, retain that evidence for the exact candidate image and run the monetary
CLI against the deployment using its read-only account. The existing staging
`bin/update.php reconcile` job checks update/schema state and is a separate gate.
Keep the monetary report private with mode 0600. On exit 2, stop promotion and
give the responsible operator the check names and record IDs; investigate the
original source operations, reservations, receipts and a verified backup before
deciding any correction. Known historical findings require explicit record-level
classification; a blanket F01 exemption is insufficient. Any new or unexplained
finding blocks promotion. On exit 1, resolve availability, permissions or table
engine problems and rerun the read-only check. The CLI never fixes data.

`tests/`, `ci/` and `dist/` are excluded from both Docker releases and shared
hosting archives. Apache denies their URLs (including static fixture files);
PHP test entry points also reject web SAPIs before loading application code.
The special FPM regression runs only in its private test pool with an explicit
pool environment flag. Faker CLI additionally requires the enable flag,
local/development/test `APP_ENV`, exact `hs.local` domain and a local database
host. Keep test scripts out of the production document root; on other web
servers apply equivalent directory-denial rules. `php tests/test_access.php`
checks every PHP test with GET/POST even without Apache rules.

### Currency selection and archive

On a gateway connection page, selecting a currency enables that currency while
leaving its payment and payout modes separately configurable. Restoring an
archived currency retains its original ID, balances and history, and leaves all
financial modes off. Existing modes must satisfy the same capability checks as
an individual currency save. The global gateway must also be enabled.

A network page activates only its visible selected assets; retained selections
from other networks are preserved without activation. PayKassa places token links
inside the corresponding coin cards and keeps its original SCI system IDs and
shared Ethereum/TRON USDT ledger, shown on both network pages. Selected currencies
appear first within each group. Historical duplicate manual accounts require
choosing the original account in its own settings. CoinPayments NEW remains
configuration-only pending verified settlement support.

### Custom template modes

`Users.uMode` selects a per-user Twig override directory:

```text
tpl/themes/<mode>/
```

`partner` in `tpl/themes/partner/` is the custom mode name itself, not a required
intermediate folder. Choose a unique name that differs from default directories
and contains only safe lowercase letters, digits, hyphens, or underscores. Keep
it within the application length limit.

Only overridden templates belong in the custom directory. Twig falls back to the
normal `tpl/` tree for every missing file. Example:

```text
tpl/themes/partner/account/index.twig
tpl/themes/partner/index/index.twig
```

Set `Users.uMode` to `partner` for the selected account. Do not copy the complete
default template tree unless every file intentionally diverges.

### Light and dark themes

`Users.uTheme` stores the persistent `light` or `dark` preference. Theme changes
flow through the `system` module, update the cookie for immediate rendering, and
write the normalized value to the database for authenticated users. Future
developers should preserve this path instead of writing the field directly from
templates.

When Tailwind classes or theme tokens change, rebuild CSS and bump the asset
version used by layouts so browsers do not retain stale styles.

### Messages, support, and static pages

The user cabinet exposes one `/messages` journal. Incoming and sent messages are
grouped by a stable conversation identifier, shown as one chat, and marked read
as a complete thread when opened. A reply remains in the current conversation;
separate inbox and outbox pages are intentionally not registered. Direct
messages have no workflow status, while tickets are the support workflow with
new, in-progress, replied, and closed states.

The retired guest `/support` route and its implementation were removed. User
support requests belong in `/tickets`; direct messages remain status-free
conversations.

Database-backed custom pages and their `Pages` table were removed. Add a new
static page as an explicit `module/udp/<name>.php` controller and
`tpl/udp/<name>.twig` template, then register its route in `module/_config.php`.
Apply `migrations/20260811_remove_custom_pages.sql` once to existing databases
after taking a backup.

### Content blocks and administration

The news and review modules have two independent limits: **items per page** for
their catalogue route and **items in block** for the home page. The home-page
grid renders exactly the configured block count, including a single item.
Review pagination uses the shared symmetric vertical spacing.

FAQ category names are rendered as section headings above their question cards.
Administrator ticket details use the same chat structure as the user view;
new tickets are green, closed tickets are red, and support-level operators are
distinguished from the main administrator.

Deposit statistics accept `YYYY-MM-DD` through native date inputs, include the
selected end date, and retain historical rows for disabled currencies. Summary
cards distinguish registered users, deposit records, deposit volume, payouts,
and net cash flow.

## Public locale URLs and indexing migration

Indexable public routes use installed, enabled CMS languages in `UI__Langs`.
The first valid entry is the primary locale; cookie, session, IP and browser
language do not change a legacy redirect target. Keep that ordering stable
throughout the indexing migration. Locale URLs override visitor preferences.

| Existing public address | Permanent target (`<primary>` is the configured locale) |
| --- | --- |
| `/`, `/home`, `/home/` | `/<primary>/` |
| `/contacts`, `/contacts/` | `/<primary>/contacts/` |
| `/news`, `/news/` | `/<primary>/news/` |
| `/show/<id>/<slug>` | `/<primary>/show/<id>/<slug>/` |
| `/show?id=<id>` | `/<primary>/show/?id=<id>` |
| `/faq`, `/reviews`, `/rules` (with or without trailing slash) | `/<primary>/<same-alias>/` |
| `/intro`, `/intro/` | `/<primary>/intro/` (only indexable while intro is enabled) |

GET/HEAD use 301; other methods use 308 to preserve form bodies. Safe functional
parameters (`page`, item `id`, supported review `sort`) and allowed attribution
parameters survive the redirect. Canonical removes attribution parameters.
An installation subdirectory precedes every path in this table. Disabled intro
retains its existing redirect to home after locale normalization; it is omitted
from sitemap. Missing/unpublished news ultimately returns 404.

Login, registration, cabinet, administration, Configurator, API, callbacks,
cron, static assets, `/robots.txt` and `/sitemap.xml` keep their existing URLs.
The last two endpoints are stateless and independent of language cookies.
`robots.txt` advertises exactly one HTTPS sitemap at the installation root.

Sitemap includes separate HTTPS URLs and reciprocal `xhtml:link` alternates for
translated public landing pages and published news, matching HTML metadata.
Each article URL uses the title translated into that URL's locale. Canonical,
hreflang, sitemap and language links agree on these locale-specific slugs. The
article ID remains stable; old, foreign-language or outdated slugs redirect once
to the current localized title, preserving allowed attribution parameters.
Its scope remains the existing registered landing pages and news items; it does
not enumerate pagination or create separate FAQ/review item URLs. Listing
availability uses the same first-page data as HTML. Disabled intro, closed-site
content, private/technical routes and noindex variants are excluded.

Every required content field must have a nonempty translation. Unmarked legacy
editorial text belongs to the configured primary locale; add language markers
such as `{!ru!}Текст{!en!}Text{!!}` to declare translations. Catalog fallback is
not proof of translation. Untranslated variants remain readable with noindex
and are not advertised as alternates. `x-default` is included only when the
primary translation exists. Sitemap and HTML share `PublicSeo`; do not maintain
an independent language list in either output.

Before rollout, verify the enabled languages, primary ordering, translated
content, HTTPS domain and publication settings. Save the old URL inventory
and a verified backup. Deploy routing, HTML metadata and sitemap together in
one tested release; no schema migration is needed, and `APP_AUTO_INSTALL=0`
remains required after initial bootstrap. Clear any old proxy/CDN sitemap and
redirect cache. Run the HTTP checks against staging before production:

```sh
php tests/locale_routing.php
php tests/public_seo.php
php tests/localized_sitemap.php
php tests/seo_portability.php
php tests/seo_acceptance_http.php https://your-domain.example
```

`seo_acceptance_http.php` discovers the primary locale from the root redirect,
enabled languages from the private switcher, and article URLs from sitemap.
It checks every sitemap entry and the URL/cookie/Accept-Language matrix for
public routes, pagination and one discovered article. It makes no fixture writes
and assumes a stable, unlocked site during the run. Set `SEO_HTTP_CONCURRENCY=1`
to check a live installation sequentially; the default is 8 concurrent requests
(the supported range is 1–8). This limits concurrency without skipping checks.
For a custom private header, pass an explicit comma-separated enabled language
list as the third argument:

```sh
php tests/seo_acceptance_http.php https://tenant.example/cms tenant.example fr,de,en
```

The base URL may contain an installation subdirectory. The optional second
argument overrides the HTTP Host for local transport. The local LAMP equivalent,
from the Compose root, is
`docker compose exec -T webserver php tests/seo_acceptance_http.php http://127.0.0.1 hs.local`.
The older `localized_sitemap_http.php` suite remains a shipped RU/EN baseline.
Local HTTP checks validate HTTPS metadata but do not verify deployed TLS.

No installation domain, article ID or sitemap entry count is fixed in the runtime.
The component portability suite covers different primary locales, language lists,
domains, subdirectories and publication counts. Standard routes work after an
atomic update. Custom routes need explicit `indexable`/`sitemap` registration,
translation requirements in `PublicSeo` and integration with the shared public
header. A custom theme or missing translations cannot be made SEO-ready merely
by installing the routing code. The current sitemap is a single document; sites
approaching sitemap protocol size/URL limits need sitemap splitting before rollout.

Public page language is determined by the full locale path and does not require
`Vary: Cookie`. Full HTML still contains session/user interface elements and sends
`Cache-Control: no-store`. Reverse proxies/CDNs must honor it and `Set-Cookie`;
do not force-cache these responses. If public HTML caching is introduced later,
separate personalized fragments first and include scheme, host, full locale path
and functional query parameters in its cache key. Do not strip the locale prefix.
Robots and sitemap remain stateless. Verify actual edge settings on staging;
a local proxy probe does not certify the external CDN.

Browser acceptance uses `tests/browser/seo.config.cjs` with the existing pinned
Playwright dependency and its Chromium/Firefox/WebKit runtimes:

```sh
cd tests/browser
npm ci --ignore-scripts --no-audit --no-fund
SEO_BASE_URL=https://tenant.example/cms npx --no-install playwright test --config=seo.config.cjs
```

A separate disposable integration suite checks Apache `.htaccess` routing with
an empty database, 17 translated articles, a changed primary language, a real
`/nested/cms/` installation and an Nginx HTTPS proxy. It verifies the fixture
certificate and hostname using `SEO_TEST_CA_FILE`; TLS verification stays enabled.
It requires a Debian PHP/Apache image with the application's PHP extensions,
MySQL, the local Nginx image and OpenSSL. Run from the local LAMP Compose root:

```sh
sh www/h-script-3/tests/seo_isolated.sh lamp-webserver:latest mysql:8.4
```

The suite copies an explicit source allowlist, excludes live configuration and
user data, creates its own internal network/database, and removes its containers
on exit. It does not use the working site's database. This tests shared-hosting
rewrite behavior in a container; the actual hosting provider and public edge
still need deployment acceptance.

The six cases exercise ordinary language links with JavaScript enabled/disabled.
For HTML5 validation, set `SEO_HTML_DIR` to a private temporary directory during
the acceptance run, then run [Nu HTML Checker](https://validator.github.io/validator/docs/vnu.1.html)
against the saved documents (`vnu --errors-only --skip-non-html DIRECTORY`).
The exported documents cover all tested locale pages and sitemap targets; no
public HTML is uploaded to a third-party validation service.

After production rollout, submit the stable sitemap URL in Search Console.
Use URL Inspection for old/new homepage, a static page, a news item and a
paginated listing in each language; check redirects, crawl access, rendered
canonical and Google's selected canonical. Monitor indexing reports and server
404/redirect logs. A same-domain path change does not need Change of Address.
Retain legacy redirects for at least one year and until the index and inbound
links have moved; keeping them indefinitely is preferable. Submission or a
successful live test is not evidence that Google has indexed the new URLs.
See [Google's migration guidance](https://developers.google.com/search/docs/crawling-indexing/site-move-with-url-changes)
and [localized sitemap rules](https://developers.google.com/search/docs/specialty/international/localized-versions#sitemap).

## Image publication

GitHub Actions builds and publishes public releases. Send changes to
`stage` for integration and promote the reviewed revision to `main` via a PR.
A merge alone does not publish a release.

When changing `VERSION`, add `.github/releases/<version>.md`. Write a summary,
upgrade guidance and user-visible changes under `## English` and `## Русский`
in that order. Include `H-Script <version>` in both sections. Review the text
for accuracy and private information. Run `python3 -B .github/ci/notes.py`
to preview the release page with schema version and download links. The
validation job checks the file and publication rebuilds it before any upload.

Create the lightweight tag `v<version>` on the reviewed main commit and run
the release workflow from main with that tag. It reruns checks and verifies
the tag and commit. Configure the `release` environment with the variable
`DOCKERHUB_USERNAME` and the secret `DOCKERHUB_TOKEN`. The workflow uses
the GitHub token for GHCR and GitHub Releases.

The release workflow publishes these image references.

```text
docker.io/0x241/h-script:1.0.11
docker.io/0x241/h-script:1.0
docker.io/0x241/h-script:1
ghcr.io/0x241/h-script:1.0.11
ghcr.io/0x241/h-script:1.0
ghcr.io/0x241/h-script:1
```

Images support `linux/amd64` and `linux/arm64`. The workflow checks Cosign
signatures for both registries and verifies the shared-hosting archive and
release evidence before promoting tags. Download the archive, checksums,
evidence and signature bundles from the same GitHub release.

## Staging from GitHub Actions

Merge the reviewed PR into protected `stage` after H-Script acceptance.
Dispatch `checks.yml` on that branch once. Wait for H-Script acceptance.
Copy the numeric run ID from the end of the checks URL
(`/actions/runs/RUN_ID`). The display number after `#` is a separate value.
Use a trusted checkout on the operator machine. The checks workflow never
receives host access, database passwords or recovery keys.

The push to protected `stage` also starts `stage-gate.yml`. Before deployment,
verify that the checks and the gate refer to the same current commit. Once
the checks pass, the designated reviewer approves the `stage` environment
in **Review deployments** on the gate run. A new commit requires fresh
checks and approval. The command below only verifies and fetches the
artifact from the checks run. It cannot approve or deploy it.

```sh
python3 -B .github/ci/stage.py RUN_ID ./app.tar
```

This requires Python 3.10+ and authenticated GitHub CLI. The command checks
the current stage commit, workflow, required jobs and artifact checksum.
The tested amd64 artifact expires after one day. If it has expired, repeat
checks on the current tip. Do not use a PR build for deployment.

On the staging host, verify a recent backup and retain the previous image
and Compose configuration. Recheck the branch tip before switching. Load the
verified archive and compare the image revision label with the printed SHA.
Pin the local image ID via `APP_IMAGE_REF` and set `APP_PULL_POLICY=never`.
Keep the existing Compose project, host-only configuration, volumes, network
and recovery mount. Update app, cron and recovery without rebuilding or
recreating database and Redis. Verify health and image IDs, then run
`php bin/update.php reconcile` in the app. Stop promotion on a mismatch.
For a compatible schema, restore the saved image and configuration on failure.
Handle any required schema update separately before promotion to main.

## Operations and diagnostics

### Recurrent gateway 504 and private-route 500

Capture evidence during the failure, before rebooting. On the Nginx gateway,
inspect the error log for the failing request and note its timestamp and upstream:

```sh
sudo tail -n 100 /var/log/nginx/error.log
sudo journalctl -u nginx -u tailscaled --since '20 minutes ago' --no-pager
```

`while connecting to upstream` points to the backend listener, network path or
connection backlog. `while reading response header from upstream` means the
connection was established but a response header did not arrive in time. The
shipped gateway template uses a 5-second connect timeout and a 60-second read
timeout; check the deployed values before drawing conclusions from timing alone.
For a private-route 500 with `auth request unexpected status`, inspect Authelia
and its upstream as well: the authorization subrequest is separate from H-Script.
See the [Nginx proxy timeouts](https://nginx.org/en/docs/http/ngx_http_proxy_module.html#proxy_connect_timeout)
and [auth_request status handling](https://nginx.org/en/docs/http/ngx_http_auth_request_module.html).

On the application server, run these from the **deployed Compose directory**
with the same project name and environment used by deployment:

```sh
date -Is
uptime
free -h
df -h
df -i
docker compose ps
docker stats --no-stream
docker compose logs --since 20m --tail 200 app database redis
sudo journalctl -k --since '20 minutes ago' --no-pager | grep -Ei 'oom|out of memory|killed process'
docker compose exec -T app curl -sS --connect-timeout 3 --max-time 15 -o /dev/null -w 'HTTP=%{http_code} connect=%{time_connect} start=%{time_starttransfer} total=%{time_total}\n' -H 'Host: YOUR_PUBLIC_HOST' http://127.0.0.1/en/
```

Replace `YOUR_PUBLIC_HOST` and `/en/` with the actual domain and enabled locale.
Compare that internal request with a request from the gateway to the configured
Tailscale backend IP/port using the same Host header. A fast container-local
response but a failed gateway-to-backend connection points to the inter-server
path or exposed listener. If the internal PHP request also stalls, compare a
known static asset and inspect PHP-FPM workers, database locks/connections and
outbound calls. Check FPM logs for `pm.max_children` exhaustion; use an operator-only
[FPM slow log](https://www.php.net/manual/en/install.fpm.configuration.php) to
identify blocked scripts before changing worker limits or timeouts. A host reboot
clears transient state but does not establish which component failed.

### Sessions and administrator impersonation

PHP session storage uses `SESSION_GC_MAXLIFETIME` (30 days by default) so the
runtime does not discard an otherwise active session after PHP's usual short
default. The application's configured user idle limits and the separate
15-minute administration idle timeout remain authoritative and may expire a
session earlier.

The scoped authentication cookie can restore an ordinary session if only the
`PHPSESSID` cookie is lost. Non-remembered logins remain nonpersistent, recovery
tokens are random, and remember-me cookies are distinguished from ordinary
session recovery. Administrator impersonation stores a separately authorized
return context and displays a return-to-administrator action.

### SMS delivery

The ePochta integration targets the AtomPark/ePochta SMS API v3 over HTTPS. Set
the public and private API keys under **Admin > Settings > SMS**; legacy account
login/password fields are no longer used. Existing installations must apply
`migrations/20260811_remove_gravatar_and_legacy_epochta.sql`; it disables the
provider when API v3 keys are absent so an obsolete configuration cannot send.

SMS submission and delivery polling normalize provider errors into job failure
details. Configure the provider in administration rather than CI/CD because the
keys live in `Cfg` and are preserved across container deployments.

### Email delivery

Docker images do not include a local mail transfer agent. Configure an external
SMTP provider in **Admin > Settings > Mail** before testing account or system
messages:

- set the SMTP host and port;
- enable encryption for STARTTLS (normally port 587) or SMTPS (port 465);
- provide both the SMTP username and password, or leave both empty only for an
  explicitly trusted unauthenticated relay.

Leaving the host empty selects PHP's native `mail()` transport and is intended
only for shared hosting where the provider has configured it. Saving the form
with an empty password keeps the previously stored SMTP password.

`Sys.AdminMail` is the independent destination for system notifications. It is
not synchronized with `Users.uMail` of the `uLevel=99` account: changing the
notification mailbox must not silently change the administrator's account or
login address. `Sys.NotifyMail` is the sender shown in the `From` header.

Email subjects and bodies use the same JSON translation catalog as the web
interface. User notifications follow `Users.uLang`; administrator notifications
follow `Sys.AdminLang`, with English and Russian fallback when the requested
language has no email keys. Select the administrator notification language under
**Admin > Settings > Main** and edit content under **Admin > Settings >
Translations > Emails**. Overrides are stored in the `Cfg` table, so they
survive container and image replacement. The rendered H-Script email can be
checked without sending anything under **Admin > Settings > Mail > Email
preview**.

The Configurator also uses `lang/en.json` and `lang/ru.json`: its keys start
with `configurator.` (for example `cfg_t('configurator.login.sign_in')`). Add
matching keys to another language catalog to translate its interface. The
language selector lists installed catalogs; missing keys fall back to English.
It works before database setup and respects shared translation overrides once
configuration is loaded. Do not add inline Russian/English pairs to PHP.

Email is queued in the `Jobs` table and delivered by the scheduler. For Docker,
keep both `CRON_ENABLED=1` and the database setting **Scheduler > Enabled** on.
Transport failures are written to the `app` container log and to `Jobs.jError`.
Inspect both the application and scheduler containers when delivery stalls:

```bash
docker compose logs --tail=200 app cron
```

Useful Docker checks:

```bash
docker compose ps
docker compose logs --tail=200 app cron database redis
docker compose exec app php -v
docker compose exec app php -m
docker compose exec app composer validate --no-check-publish
```

Application logs are in `logs/`. Queue health is visible in the scheduler and
the `Jobs` table. Redis failures are fail-open and logged once per request.

After the first bootstrap, keep `APP_AUTO_INSTALL=0`. Apply future schema changes
only with the Configurator update flow or another explicit migration step after
a verified backup. The application has no destructive force-reinstall flag.

### Stale `mysql.sock` in the local macOS LAMP environment

The local bind-mounted MySQL data directory can retain `mysql.sock` and
`mysql.sock.lock` after an unclean stop. MySQL 8.4 may then restart before
`mysqld` starts with an error similar to:

```text
chown: changing ownership of '/var/lib/mysql/mysql.sock': No such file or directory
```

Stop the local stack, confirm no MySQL container is using the directory, and move
only the stale socket entries out of the bind-mounted data directory. Do not
delete database files. Then start the database and inspect its logs. This issue
belongs to the local macOS bind mount; production Compose uses a named volume and
is not affected by that local socket artifact.

## License and change history

See `CHANGELOG.md` for release history. Confirm the repository license and all
third-party gateway SDK licenses before distributing a production release.
