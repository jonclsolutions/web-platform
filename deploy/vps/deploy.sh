#!/usr/bin/env bash
# =============================================================================
# @file deploy.sh
# @path deploy/vps/deploy.sh  (on the server: /srv/app/deploy.sh)
# @project JS web-platform
# @author JS
# @created 2026
# @description Releases, rollbacks and backups of one installation on its VPS (Docker stack of
#   deploy/compose.prod.yaml in /srv/app). Run as the user `deploy`:
#     release <tag>        deploy a release: check .env, pull the images, back up, stop the API,
#                          migrate + seed, start, smoke test; on a failure back to the previous
#                          release (and its database) automatically
#     rollback [--with-db] back to the previous successful release (--with-db also restores the
#                          database backup taken before the current release; required across a
#                          one-way migration - ONE_WAY_MIGRATIONS)
#     backup [label]       database dump + storage/app archive into backups/, retention, copy to
#                          the backup server (BACKUP_REMOTE)
#     restore-db <backup>  restore the database from a backup folder (asks for confirmation), then
#                          the migrations of the running release
#     import <folder>      move an existing site in: db.sql[.gz] (+ storage.tar.gz of storage/app)
#                          from the former hosting, then migrate + seed (asks for confirmation)
#     create-sysadmin      first system administrator of a new installation (interactive)
#     install-cron         nightly backup at 02:40 and the host status every 10 minutes
#                          (crontab of the user deploy); also run by every release
#     host-status          write the state of the host (backups, containers, system updates)
#                          to status/host.json - read by Core → Stav systému (cron, 10 min)
#     report-to [--replace] connect this installation to JS Servery of the central installation:
#                          reads the three STATUS_REPORT_* lines on stdin, restarts the API
#                          (a few seconds unavailable), sends the first report; another server
#                          already connected is replaced only after a question (or --replace)
#     check                check /srv/app/.env and the scheduled jobs / host status
#     status               running release, containers, releases, backups, host status,
#                          connection to JS Servery, disk
#     ci                   entry of GitHub Actions: the forced command of the deploy key
#                          (authorized_keys: command="/srv/app/deploy.sh ci") - allows only
#                          `release <tag>`, `rollback`, `status`; the registry token comes on stdin
# @usage ssh klient-vps '/srv/app/deploy.sh status'      (guide: docs/deploy/deploy_workflow.md)
# @note A release ships its own compose.yaml and deploy.sh inside the API image (/opt/deploy) -
#   this script installs them, so the server always runs the files of the deployed release.
# @note Downtime of a release: the API stops for the migrations (typically 20-60 s; the proxy keeps
#   serving the pages, API calls answer 502). Nothing writes into the database meanwhile, so a
#   failed release can restore the backup taken right before it without losing data.
# @note The host status (status/host.json, world-readable, no secret - numbers, states and the
#   names of the services only) is mounted read-only into the API containers (compose.yaml) - the
#   containers never see the host otherwise (no Docker socket, no SSH). Written as the user deploy,
#   no root: the firewall and fail2ban stay with ./dev.sh verify.
# @security Never prints a secret: the database passwords stay inside the db container (MYSQL_PWD
#   from its environment), the registry token is read from stdin into a temporary Docker config
#   that is deleted on exit. Backups are mode 600 in a 700 folder (they hold personal data -
#   retention BACKUP_KEEP_DAYS, GDPR).
# @return 0 = done, 1 = failed (the message says what and what was rolled back).
# =============================================================================
set -Eeuo pipefail
umask 027

APP_DIR="${APP_DIR:-/srv/app}"
ENV_FILE="$APP_DIR/.env"
COMPOSE_FILE="$APP_DIR/compose.yaml"
BACKUP_DIR="$APP_DIR/backups"
LOG_DIR="$APP_DIR/logs"
RELEASES_LOG="$APP_DIR/releases.log"
INCOMING="$APP_DIR/.incoming"
LOCK_FILE="$APP_DIR/.deploy.lock"
CRON_MARK="# web-platform-backup"
CRON_HOST_MARK="# web-platform-host-status"
STATUS_DIR="$APP_DIR/status"
HOST_STATUS_FILE="$STATUS_DIR/host.json"
TAG_PATTERN='^v[0-9A-Za-z][0-9A-Za-z._-]{0,62}$'

step() { printf '\n\e[34m==> %s\e[0m\n' "$*"; }
info() { printf '    - %s\n' "$*"; }
warn() { printf '\e[33m    ! %s\e[0m\n' "$*" >&2; }
die()  { printf '\e[31mERROR: %s\e[0m\n' "$*" >&2; exit 1; }
trap 'die "unexpected failure at line $LINENO: $BASH_COMMAND"' ERR

# -----------------------------------------------------------------------------
# @description docker compose of this installation (project directory /srv/app, its .env). The
# container `realtime` (instant updates, backlog B-02) runs only while REALTIME_ENABLED is on -
# compose.yaml scales it by REALTIME_SCALE (1 / 0); a compose.yaml without the service ignores it.
# -----------------------------------------------------------------------------
dc() { REALTIME_SCALE="$(realtime_scale)" docker compose --project-directory "$APP_DIR" -f "$COMPOSE_FILE" "$@"; }

# -----------------------------------------------------------------------------
# @description Whether the instant updates are on (REALTIME_ENABLED of .env; empty = on, the
# default of api/config/realtime.php).
# -----------------------------------------------------------------------------
realtime_enabled() { [[ ! "$(env_get REALTIME_ENABLED)" =~ ^(false|0|off|no)$ ]]; }

# -----------------------------------------------------------------------------
# @description Number of `realtime` containers (1 on, 0 off).
# -----------------------------------------------------------------------------
realtime_scale() { if realtime_enabled; then echo 1; else echo 0; fi; }

# -----------------------------------------------------------------------------
# @description Value of KEY in /srv/app/.env (last occurrence, without quotes / \r).
# @param $1 Variable name.
# -----------------------------------------------------------------------------
env_get() {
    [[ -f "$ENV_FILE" ]] || return 0
    sed -n "s/^[[:space:]]*$1[[:space:]]*=[[:space:]]*//p" "$ENV_FILE" | tail -n1 \
        | sed -e 's/\r$//' -e 's/[[:space:]]*$//' -e 's/^"\(.*\)"$/\1/' -e "s/^'\(.*\)'$/\1/"
}

# -----------------------------------------------------------------------------
# @description Sets KEY=VALUE in /srv/app/.env in place (the file keeps its owner and mode 600).
# @param $1 Variable name. @param $2 Value (no quoting needed - a release tag, a key of hex
#   characters); never passed as an argument of another program.
# -----------------------------------------------------------------------------
env_set() {
    local tmp
    tmp="$(mktemp "$APP_DIR/.env.XXXXXX")"
    if grep -q "^[[:space:]]*$1[[:space:]]*=" "$ENV_FILE"; then
        # the value through the environment, never as an argument (a key would show in the process list)
        ENV_SET_VALUE="$2" awk -v k="$1" 'BEGIN { v = ENVIRON["ENV_SET_VALUE"]; re = "^[[:space:]]*" k "[[:space:]]*=" } $0 ~ re { print k "=" v; next } { print }' "$ENV_FILE" > "$tmp"
    else
        cat "$ENV_FILE" > "$tmp"
        printf '%s=%s\n' "$1" "$2" >> "$tmp"
    fi
    cat "$tmp" > "$ENV_FILE"
    rm -f "$tmp"
}

# -----------------------------------------------------------------------------
# @description Only one release / rollback / backup at a time.
# @param $1 "wait" (a release waits for a running backup) or "skip" (a backup skips while a
#   release runs).
# -----------------------------------------------------------------------------
take_lock() {
    exec 9>"$LOCK_FILE"
    if [[ "$1" == "skip" ]]; then
        flock -n 9 || { info "another deployment step is running - skipped"; exit 0; }
    else
        flock -w 900 9 || die "another deployment step is still running (lock $LOCK_FILE)"
    fi
}

# -----------------------------------------------------------------------------
# @description Writes the output of this run also into logs/<name>.log.
# @param $1 Log name.
# -----------------------------------------------------------------------------
log_to() {
    mkdir -p "$LOG_DIR"
    exec > >(tee -a "$LOG_DIR/$1.log") 2>&1
    printf '\n===== %s %s =====\n' "$(date -Iseconds)" "$*"
}

validate_tag() {
    [[ "$1" =~ $TAG_PATTERN ]] || die "release tag '$1' is not valid (expected e.g. v2026.11.1)"
}

# -----------------------------------------------------------------------------
# @description Checks /srv/app/.env. ERROR = would break production or open a hole (stops),
# WARNING = questionable (continues). Lists everything at once.
# -----------------------------------------------------------------------------
check_env() {
    step "Checking $ENV_FILE"
    [[ -f "$ENV_FILE" ]] || die "$ENV_FILE is missing - docs/deploy/setup_hosting.md, step 10"
    [[ -f "$COMPOSE_FILE" ]] || die "$COMPOSE_FILE is missing - docs/deploy/setup_hosting.md, step 10"
    local -a errors=() warnings=()
    local v

    [[ "$(stat -c %a "$ENV_FILE")" == "600" ]] || errors+=(".env must be readable by its owner only: chmod 600 $ENV_FILE")

    # --- stack ---
    v="$(env_get IMAGE_PREFIX)"
    [[ "$v" =~ ^ghcr\.io/[a-z0-9._-]+/[a-z0-9._/-]+$ ]] || errors+=("IMAGE_PREFIX must be ghcr.io/<organisation>/<repository> in lower case (is '$v')")
    local domain; domain="$(env_get SITE_DOMAIN)"
    [[ "$domain" =~ ^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$ ]] || errors+=("SITE_DOMAIN must be the domain without www in lower case (is '$domain')")
    [[ "$domain" == www.* ]] && errors+=("SITE_DOMAIN must be WITHOUT www (www.<domain> redirects to it)")
    [[ "$(env_get ACME_EMAIL)" == *@*.* ]] || errors+=("ACME_EMAIL is not an e-mail address")
    [[ -n "$(env_get DB_ROOT_PASSWORD)" ]] || errors+=("DB_ROOT_PASSWORD is empty (openssl rand -hex 24)")

    # --- application ---
    [[ "$(env_get APP_ENV)" == "production" ]] || errors+=("APP_ENV must be 'production'")
    [[ "$(env_get APP_DEBUG)" == "false" ]] || errors+=("APP_DEBUG must be 'false' - debug pages show the configuration to anybody")
    [[ "$(env_get APP_KEY)" =~ ^base64:[A-Za-z0-9+/]{43}=$ ]] || errors+=("APP_KEY is missing or not a Laravel key (echo \"base64:\$(openssl rand -base64 32)\") - NEVER change it on a running installation")
    for v in APP_URL FRONTEND_URL; do
        [[ "$(env_get "$v")" == "https://$domain" ]] || errors+=("$v must be https://$domain (is '$(env_get "$v")')")
    done
    v="$(env_get APP_TIMEZONE)"
    if [[ -z "$v" ]]; then
        warnings+=("APP_TIMEZONE is empty - Europe/Prague is used; set the zone of the client (production.docker.env.example)")
    elif [[ ! "$v" =~ ^[A-Za-z]+(/[A-Za-z0-9_+-]+){0,2}$ || ( -d /usr/share/zoneinfo && ! -f "/usr/share/zoneinfo/$v" ) ]]; then
        errors+=("APP_TIMEZONE '$v' is not a time zone (an IANA name such as Europe/Madrid)")
    fi
    [[ "$(env_get SESSION_SECURE_COOKIE)" == "true" ]] || errors+=("SESSION_SECURE_COOKIE must be 'true'")
    [[ "$(env_get LOG_LEVEL)" =~ ^(debug)?$ ]] && warnings+=("LOG_LEVEL is 'debug' or empty - logs grow fast and may contain personal data (use warning)")

    # --- database ---
    for v in DB_DATABASE DB_USERNAME DB_PASSWORD; do
        [[ -n "$(env_get "$v")" ]] || errors+=("$v is empty")
    done
    [[ "$(env_get DB_USERNAME)" == "root" ]] && errors+=("DB_USERNAME must not be 'root' (the db container creates its own user)")

    # --- CORS / proxies ---
    [[ "$(env_get CORS_ALLOWED_ORIGINS)" == *"*"* ]] && errors+=("CORS_ALLOWED_ORIGINS contains '*' - leave it empty (one origin)")
    [[ "$(env_get TRUSTED_PROXIES)" == '*' ]] && warnings+=("TRUSTED_PROXIES is '*' - a client could fake its IP; Caddy needs no trusted proxy")

    # --- mail (2FA codes) ---
    v="$(env_get MAIL_MAILER)"
    [[ -z "$v" || "$v" =~ ^(log|array)$ ]] && errors+=("MAIL_MAILER is '${v:-empty}' - no e-mail would leave the server, nobody could finish the 2FA login")
    [[ "$v" == "smtp" && -z "$(env_get MAIL_HOST)" ]] && errors+=("MAIL_HOST is empty")
    [[ "$v" == "smtp" && -z "$(env_get MAIL_PASSWORD)" ]] && warnings+=("MAIL_PASSWORD is empty")
    [[ "$(env_get MAIL_FROM_ADDRESS)" =~ example\.com$|^$ ]] && warnings+=("MAIL_FROM_ADDRESS is empty or an example address")
    [[ -z "$(env_get MAIL_REPLY_TO_ADDRESS)" ]] && warnings+=("MAIL_REPLY_TO_ADDRESS is empty - answers to e-mails go to noreply@")

    # --- captcha ---
    [[ "$(env_get TURNSTILE_SITE_KEY)" =~ ^0x[A-Za-z0-9_-]{16,}$ ]] || errors+=("TURNSTILE_SITE_KEY is missing or a test key (expected 0x…)")
    [[ "$(env_get TURNSTILE_SECRET_KEY)" =~ ^0x[A-Za-z0-9_-]{16,}$ ]] || errors+=("TURNSTILE_SECRET_KEY is missing or a test key (expected 0x…)")
    # Domains a captcha token may come from (default: the domain of APP_URL) - must include it.
    v="$(env_get TURNSTILE_HOSTNAMES)"
    [[ -n "$v" && ",${v// /}," != *",$domain,"* ]] && warnings+=("TURNSTILE_HOSTNAMES ('$v') does not contain $domain - every form on $domain would be refused as a robot")

    # --- cache: Redis of the stack (compose.yaml sets CACHE_STORE=redis and REDIS_HOST) ---
    v="$(env_get REDIS_PASSWORD)"
    if [[ -z "$v" || "$v" == "null" ]]; then
        warnings+=("REDIS_PASSWORD is empty - Redis runs without a password (internal network only); add one: docs/deploy/deploy_workflow.md, chapter Redis")
    elif [[ ! "$v" =~ ^[A-Za-z0-9]{24,}$ ]]; then
        errors+=("REDIS_PASSWORD must be at least 24 letters / digits (openssl rand -hex 24)")
    fi
    v="$(env_get CACHE_STORE)"
    [[ -n "$v" && "$v" != "redis" ]] && warnings+=("CACHE_STORE=$v in .env is ignored - compose.yaml uses Redis; remove the line")

    # --- instant updates (realtime) ---
    v="$(env_get REALTIME_ENABLED)"
    [[ -z "$v" || "$v" =~ ^(true|false|1|0|on|off|yes|no)$ ]] \
        || errors+=("REALTIME_ENABLED must be true or false (is '$v')")
    realtime_enabled || warnings+=("REALTIME_ENABLED is off - no instant updates, every page uses its polling")

    # --- shop ---
    [[ "$(env_get SHOP_PAYMENT_SIMULATION)" =~ ^(true|1|on|yes)$ ]] && errors+=("SHOP_PAYMENT_SIMULATION is on - anybody could mark orders as paid")

    for v in "${warnings[@]}"; do warn "$v"; done
    if [[ ${#errors[@]} -gt 0 ]]; then
        for v in "${errors[@]}"; do printf '\e[31m    ✗ %s\e[0m\n' "$v" >&2; done
        die "${#errors[@]} error(s) in $ENV_FILE - nothing was changed"
    fi
    info "OK (${#warnings[@]} warning(s))"
}

# -----------------------------------------------------------------------------
# @description Logs in to ghcr.io with the user and token of the workflow read from stdin (two
# lines). The credentials live in a temporary Docker config, deleted when the script exits.
# -----------------------------------------------------------------------------
registry_login_stdin() {
    local user token
    IFS= read -r user || true
    IFS= read -r token || true
    [[ -n "$user" && -n "$token" ]] || die "registry user / token expected on stdin"
    DOCKER_CONFIG="$(mktemp -d)"
    export DOCKER_CONFIG
    trap 'rm -rf "$DOCKER_CONFIG"' EXIT
    printf '%s' "$token" | docker login ghcr.io -u "$user" --password-stdin >/dev/null \
        || die "login to ghcr.io failed"
    info "logged in to ghcr.io (temporary)"
}

# -----------------------------------------------------------------------------
# @description Pulls both images of the release (skipped when they are on the server already).
# @param $1 Release tag.
# -----------------------------------------------------------------------------
pull_images() {
    step "Images $1"
    local prefix image
    prefix="$(env_get IMAGE_PREFIX)"
    for image in "$prefix-api:$1" "$prefix-web:$1"; do
        if docker image inspect "$image" >/dev/null 2>&1 && [[ -z "${DOCKER_CONFIG:-}" ]]; then
            info "$image (on the server)"
        else
            docker pull --quiet "$image" >/dev/null || die "cannot pull $image (does the release exist? is the registry login valid?)"
            info "$image"
        fi
    done
}

# -----------------------------------------------------------------------------
# @description Copies compose.yaml and deploy.sh of the release out of its API image into
# .incoming/ (installed only when the release succeeds).
# @param $1 Release tag.
# -----------------------------------------------------------------------------
extract_bundle() {
    local cid
    rm -rf "$INCOMING"
    mkdir -p "$INCOMING"
    cid="$(docker create "$(env_get IMAGE_PREFIX)-api:$1")"
    docker cp -q "$cid:/opt/deploy/." "$INCOMING/" || { docker rm -f "$cid" >/dev/null; die "the image of $1 has no /opt/deploy bundle"; }
    docker rm -f "$cid" >/dev/null
    [[ -s "$INCOMING/compose.yaml" && -s "$INCOMING/deploy.sh" ]] || die "the bundle of $1 is incomplete"
    info "compose.yaml + deploy.sh of $1 ready"
}

# -----------------------------------------------------------------------------
# @description Backup into backups/<date>-<label>/: db.sql.gz (consistent dump, single
# transaction), storage.tar.gz (storage/app: uploads, translations - no logs, no caches),
# RELEASE, SHA256SUMS. Old backups go after BACKUP_KEEP_DAYS (default 14); a copy goes to
# BACKUP_REMOTE when set. Sets LAST_BACKUP.
# @param $1 Label (nightly, pre-<tag>, manual, pre-restore).
# -----------------------------------------------------------------------------
backup() {
    local label="${1:-manual}" dir release
    release="$(env_get RELEASE)"
    [[ -n "$release" ]] || die "no release is running - nothing to back up"
    step "Backup ($label)"
    install -d -m 700 "$BACKUP_DIR"
    dir="$BACKUP_DIR/$(date +%Y%m%d-%H%M%S)-$label"
    install -d -m 700 "$dir"

    dc up -d --wait db >/dev/null 2>&1 || die "the database container does not start"
    # shellcheck disable=SC2016 # expanded inside the db container
    dc exec -T db sh -c 'MYSQL_PWD="$MARIADB_PASSWORD" exec mariadb-dump -u"$MARIADB_USER" --single-transaction --quick --routines --triggers --default-character-set=utf8mb4 "$MARIADB_DATABASE"' \
        | gzip -6 > "$dir/db.sql.gz"
    dc run --rm --no-deps -T --entrypoint tar app -czf - -C /var/www/html/storage app > "$dir/storage.tar.gz"
    printf '%s\n' "$release" > "$dir/RELEASE"
    (cd "$dir" && sha256sum db.sql.gz storage.tar.gz > SHA256SUMS)
    chmod 600 "$dir"/*
    gzip -t "$dir/db.sql.gz" || die "the database dump is damaged"
    info "$dir ($(du -sh "$dir" | cut -f1))"
    LAST_BACKUP="$dir"

    local keep; keep="$(env_get BACKUP_KEEP_DAYS)"; keep="${keep:-14}"
    [[ "$keep" =~ ^[0-9]+$ ]] || keep=14
    find "$BACKUP_DIR" -mindepth 1 -maxdepth 1 -type d -mtime +"$keep" -exec rm -rf {} +
    info "backups older than $keep days removed"

    local remote key
    remote="$(env_get BACKUP_REMOTE)"
    if [[ -n "$remote" ]]; then
        key="$(env_get BACKUP_SSH_KEY)"; key="${key:-$HOME/.ssh/id_ed25519_backup}"
        if rsync -a -e "ssh -i $key -o BatchMode=yes -o IdentitiesOnly=yes" "$dir" "$remote/"; then
            info "copied to the backup server"
            note_backup_remote ok
        else
            warn "copy to BACKUP_REMOTE failed - the backup stays only on this server"
            note_backup_remote failed
        fi
    else
        warn "BACKUP_REMOTE is not set - the backups stay only on this server"
    fi
}

# -----------------------------------------------------------------------------
# @description Remembers how the last copy to the backup server went (status/backup-remote:
#   "ok|failed <unix time>") for the host status. Best effort - never stops a backup.
# @param $1 ok or failed.
# -----------------------------------------------------------------------------
note_backup_remote() {
    { install -d -m 755 "$STATUS_DIR" && printf '%s %s\n' "$1" "$(date +%s)" > "$STATUS_DIR/backup-remote"; } 2>/dev/null || true
}

# -----------------------------------------------------------------------------
# @description Replaces the database with db.sql.gz of a backup (drop + create + import).
# @param $1 Backup folder.
# -----------------------------------------------------------------------------
restore_db_from() {
    local dir="$1"
    [[ -f "$dir/db.sql.gz" ]] || die "no db.sql.gz in $dir"
    (cd "$dir" && sha256sum -c --quiet --ignore-missing SHA256SUMS) || die "checksum of $dir does not match"
    step "Restoring the database from $dir"
    # shellcheck disable=SC2016 # expanded inside the db container
    gunzip -c "$dir/db.sql.gz" | dc exec -T db sh -c '
        export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"
        mariadb -uroot -e "DROP DATABASE IF EXISTS \`$MARIADB_DATABASE\`; CREATE DATABASE \`$MARIADB_DATABASE\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;" \
        && exec mariadb -uroot "$MARIADB_DATABASE"'
    info "database restored"
}

# -----------------------------------------------------------------------------
# @description Unpacks storage.tar.gz (the folder app/ of a Laravel storage) into the volume
# `storage`: files of the archive replace the same files, other files stay.
# @param $1 Archive.
# -----------------------------------------------------------------------------
restore_storage_from() {
    [[ -f "$1" ]] || die "$1 does not exist"
    tar -tzf "$1" | grep -E '^(\./)?app/' >/dev/null || die "$1 does not contain the folder app/ (tar czf storage.tar.gz -C <storage> app)"
    step "Restoring storage/app from $1"
    dc run --rm --no-deps -T --entrypoint tar app -xzf - -C /var/www/html/storage --no-same-owner < "$1"
    info "storage/app restored"
}

# -----------------------------------------------------------------------------
# @description Smoke test of the whole chain (Caddy → PHP-FPM → Laravel → MariaDB) through the
# internal door of the Caddyfile (http://127.0.0.1:8080 inside the proxy container - works before
# the DNS points here): /api/version answers the release, the page contains the app (the root
# redirects to the language), /robots.txt is answered by Laravel (Sitemap line), /.env is
# 404 and a probe path (/wp-login.php) reaches Laravel - its plain "Not Found." of the probe
# fallback (routes/seo.php, matcher @probe of the Caddyfile: the security monitoring records it).
# Then the public HTTPS address on this server: a missing certificate is only a warning
# (DNS not switched yet - Caddy obtains it as soon as the domain points here).
# @param $1 Expected release tag.
# -----------------------------------------------------------------------------
smoke_test() {
    step "Smoke test"
    local out="" domain
    for _ in $(seq 1 45); do
        out="$(dc exec -T proxy wget -q -O - http://127.0.0.1:8080/api/version 2>&1)" \
            && [[ "$out" == *"\"version\":\"$1\""* ]] && break
        sleep 2
    done
    if [[ "$out" != *"\"version\":\"$1\""* ]]; then
        warn "GET /api/version did not answer $1: ${out:0:200}"
        return 1
    fi
    info "/api/version = $1"
    dc exec -T proxy wget -q -O - http://127.0.0.1:8080/ | grep 'runtime-config.js' >/dev/null \
        || { warn "the home page does not contain the app"; return 1; }
    info "home page OK"
    dc exec -T proxy wget -q -O - http://127.0.0.1:8080/robots.txt | grep 'Sitemap:' >/dev/null \
        || { warn "/robots.txt is not answered by the API (Caddyfile route of / /robots.txt /sitemap.xml)"; return 1; }
    info "robots.txt OK"
    if dc exec -T proxy wget -q --spider http://127.0.0.1:8080/.env >/dev/null 2>&1; then
        warn "/.env is served - it must be 404"
        return 1
    fi
    info "/.env = 404"
    # BusyBox wget prints no body of a 404, so a raw request through BusyBox nc: the probe
    # fallback answers the body "Not Found." - Caddy's own 404 has no body. (The internal door
    # is never recorded as a probe - routes/seo.php.)
    # `sleep` keeps the input of nc open: at its end nc closes its half of the connection, Caddy takes
    # that for a visitor who left and drops the request (499) - release v2026.12.5 failed on it.
    local probe=""
    for _ in 1 2 3; do
        probe="$(dc exec -T proxy sh -c "{ printf 'GET /wp-login.php HTTP/1.0\r\nHost: 127.0.0.1:8080\r\n\r\n'; sleep 4; } | nc -w 10 127.0.0.1 8080" 2>/dev/null || true)"
        [[ "$probe" == "HTTP/1."?" 404"* && "$probe" == *$'\r\n\r\nNot Found.' ]] && break
    done
    if [[ "$probe" != "HTTP/1."?" 404"* || "$probe" != *$'\r\n\r\nNot Found.' ]]; then
        warn "/wp-login.php does not reach the security monitoring (matcher @probe of the Caddyfile): ${probe%%$'\r'*}"
        return 1
    fi
    info "/wp-login.php = 404 of the security monitoring"

    # Instant updates: the server answers inside the network and accepts the API's signature
    # (artisan realtime:check - a refused signature loses every signal without a trace: reverb
    # older than 1.8.1, another APP_KEY); its internal addresses are not served by Caddy (only
    # the WebSocket /realtime/app/* is). A release without the service (a rollback to an older
    # one) is not checked; one without realtime:check only for the answer of the server.
    if realtime_enabled && dc config --services 2>/dev/null | grep -x realtime >/dev/null; then
        local realtime_state
        if dc exec -T app php artisan list --raw 2>/dev/null | grep '^realtime:check' >/dev/null; then
            if ! realtime_state="$(dc exec -T app php artisan realtime:check 2>&1)"; then
                warn "instant updates: ${realtime_state:0:200} (docker compose logs realtime; laravel/reverb 1.8.1 or newer installed?)"
                return 1
            fi
        elif dc exec -T app php -r "exit(@file_get_contents('http://realtime:8080/realtime/up') === false ? 1 : 0);" >/dev/null 2>&1; then
            realtime_state="answers"
        else
            warn "the realtime server does not answer inside the network (docker compose logs realtime; is laravel/reverb installed?)"
            return 1
        fi
        info "realtime server OK (${realtime_state:0:60})"
        if dc exec -T proxy wget -q --spider http://127.0.0.1:8080/realtime/up >/dev/null 2>&1; then
            warn "/realtime/up is served from outside - it must be 404 (Caddyfile @realtimeInternal)"
            return 1
        fi
        info "/realtime/* except the WebSocket = 404"
    elif realtime_enabled; then
        info "release $1 has no realtime server - not checked"
    else
        info "realtime switched off (REALTIME_ENABLED) - not checked"
    fi

    domain="$(env_get SITE_DOMAIN)"
    if curl --silent --fail --max-time 10 --resolve "$domain:443:127.0.0.1" -o /dev/null "https://$domain/api/version"; then
        info "https://$domain answers with a valid certificate"
    else
        warn "https://$domain has no valid certificate yet - does the DNS A record point to this server (docs/deploy/setup_hosting.md, step 12)? Caddy keeps trying: docker compose logs proxy"
    fi
}

# -----------------------------------------------------------------------------
# @description Last successful release in releases.log other than $1 (lines: date tag
# ok|failed|rolledback).
# -----------------------------------------------------------------------------
previous_release() {
    [[ -f "$RELEASES_LOG" ]] || return 0
    # A release rolled back from is never a rollback target again.
    awk -v cur="$1" '{ tag[NR] = $2; st[NR] = $3; last[$2] = $3 }
        END { for (i = 1; i <= NR; i++) if (st[i] == "ok" && tag[i] != cur && last[tag[i]] != "rolledback") r = tag[i]; print r }' "$RELEASES_LOG"
}

record_release() { printf '%s %s %s\n' "$(date -Iseconds)" "$1" "$2" >> "$RELEASES_LOG"; }

# -----------------------------------------------------------------------------
# @description Keeps the images of the last 3 successful releases (fast rollback), removes
# older ones and dangling layers.
# -----------------------------------------------------------------------------
prune_images() {
    local prefix keep tag repo
    prefix="$(env_get IMAGE_PREFIX)"
    keep=" $(awk '$3 == "ok" { print $2 }' "$RELEASES_LOG" | tail -n 3 | tr '\n' ' ') "
    for repo in "$prefix-api" "$prefix-web"; do
        while IFS= read -r tag; do
            [[ -z "$tag" || "$keep" == *" $tag "* ]] && continue
            docker image rm "$repo:$tag" >/dev/null 2>&1 || true
        done < <(docker image ls "$repo" --format '{{.Tag}}' || true)
    done
    docker image prune -f >/dev/null 2>&1 || true
    info "images kept:$keep"
}

# -----------------------------------------------------------------------------
# @description Deploys a release (see the header). A failure after the API was stopped puts
# the previous release - and, once the migrations started, its database - back.
# @param $1 Release tag.
# -----------------------------------------------------------------------------
cmd_release() {
    local tag="${1:-}" prev pre_backup="" migrated=0
    validate_tag "$tag"
    take_lock wait
    log_to deploy "release $tag"
    check_env
    prev="$(env_get RELEASE)"
    [[ "$prev" == "$tag" ]] && info "$tag is running already - deployed again"
    [[ -z "$prev" ]] && info "first release of this installation"

    pull_images "$tag"
    extract_bundle "$tag"

    if [[ -n "$prev" ]]; then
        backup "pre-$tag"
        pre_backup="$LAST_BACKUP"
        step "Stopping the API of $prev"
        dc stop queue scheduler app
    fi

    step "Starting $tag"
    # the host status is mounted into the API - the folder must exist (and be ours) before Docker
    # would make it as root
    ensure_status_dir
    [[ -f "$COMPOSE_FILE" ]] && cp -p "$COMPOSE_FILE" "$APP_DIR/compose.yaml.prev"
    install -m 640 "$INCOMING/compose.yaml" "$COMPOSE_FILE"
    env_set RELEASE "$tag"

    if dc up -d --wait db \
        && { migrated=1; dc run --rm -T app php artisan migrate --force --no-interaction; } \
        && dc run --rm -T app php artisan db:seed --force --no-interaction \
        && dc up -d --wait --wait-timeout 300 --remove-orphans \
        && smoke_test "$tag"; then
        record_release "$tag" ok
        install -m 750 "$INCOMING/deploy.sh" "$APP_DIR/deploy.sh.new" && mv -f "$APP_DIR/deploy.sh.new" "$APP_DIR/deploy.sh"
        rm -rf "$INCOMING"
        prune_images
        # the scheduled jobs of the NEW deploy.sh (backup, host status) - a release sets them up
        "$APP_DIR/deploy.sh" install-cron || warn "the scheduled jobs could not be set - run: $APP_DIR/deploy.sh install-cron"
        step "Release $tag is live (previous: ${prev:-none})"
        return 0
    fi

    record_release "$tag" failed
    if [[ -z "$prev" ]]; then
        die "the first release $tag failed - the stack stays as it is for a diagnosis (docker compose logs). Fix the cause and run the release again."
    fi
    step "Release $tag FAILED - back to $prev"
    dc stop queue scheduler app proxy || true
    [[ $migrated -eq 1 && -n "$pre_backup" ]] && restore_db_from "$pre_backup"
    [[ -f "$APP_DIR/compose.yaml.prev" ]] && cp -p "$APP_DIR/compose.yaml.prev" "$COMPOSE_FILE"
    env_set RELEASE "$prev"
    dc up -d --wait --wait-timeout 300 --remove-orphans || true
    if smoke_test "$prev"; then
        die "release $tag failed; $prev runs again$([[ $migrated -eq 1 ]] && echo " with the database from before the release")"
    fi
    die "release $tag failed AND $prev does not answer - check: docker compose ps; docker compose logs"
}

# -----------------------------------------------------------------------------
# @description Migrations that change the data one way (audit 2026-12-03 U1): a release without
# one of them cannot run on a database it already changed - e.g. 2026_12_04_000000_times_to_utc
# moved every time to UTC, an older release would read them 1-2 hours off and write local times
# among them. A rollback across such a migration needs --with-db.
# -----------------------------------------------------------------------------
ONE_WAY_MIGRATIONS=(2026_12_04_000000_times_to_utc)

# -----------------------------------------------------------------------------
# @description Whether the database ran a migration (table `migrations`). Fail-closed: when the
# database cannot answer (not running, wrong password, no table) the script stops - an unknown
# answer must never let a rollback across a one-way migration through (audit 2026-12-03, 2nd round R2).
# @param $1 Name of the migration (a constant of this script - never input).
# @return 0 ran, 1 did not run; dies when the database cannot be asked.
# -----------------------------------------------------------------------------
db_has_migration() {
    local count
    # shellcheck disable=SC2016 # expanded inside the db container
    if ! count="$(dc exec -T -e MIGRATION="$1" db sh -c '
        export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"
        mariadb -uroot -N -B -e "SELECT COUNT(*) FROM migrations WHERE migration = \"$MIGRATION\"" "$MARIADB_DATABASE"' 2>/dev/null)"; then
        die "cannot check the migrations of the database (is the db container running?) - start it, or roll back with --with-db"
    fi
    count="${count//[[:space:]]/}"
    [[ "$count" =~ ^[0-9]+$ ]] \
        || die "cannot check the migrations of the database (unexpected answer) - roll back with --with-db"
    (( count > 0 ))
}

# -----------------------------------------------------------------------------
# @description Whether the image of a release has a migration of the core.
# @param $1 Release tag. @param $2 Name of the migration.
# -----------------------------------------------------------------------------
release_has_migration() {
    docker run --rm --entrypoint test "$(env_get IMAGE_PREFIX)-api:$1" -f "database/migrations/$2.php" >/dev/null 2>&1
}

# -----------------------------------------------------------------------------
# @description Back to the previous successful release (its images are on the server).
# @param $1 Optional --with-db: also restore the backup taken before the current release -
# required when the current release ran a one-way migration the previous one lacks.
# -----------------------------------------------------------------------------
cmd_rollback() {
    local with_db="${1:-}" cur prev backup_dir=""
    [[ -z "$with_db" || "$with_db" == "--with-db" ]] || die "usage: rollback [--with-db]"
    take_lock wait
    log_to deploy "rollback $with_db"
    cur="$(env_get RELEASE)"
    prev="$(previous_release "$cur")"
    [[ -n "$prev" ]] || die "no previous successful release in $RELEASES_LOG"
    docker image inspect "$(env_get IMAGE_PREFIX)-api:$prev" >/dev/null 2>&1 \
        || die "the images of $prev are no longer on the server - deploy it as a release instead"
    if [[ -z "$with_db" ]]; then
        local migration
        for migration in "${ONE_WAY_MIGRATIONS[@]}"; do
            if db_has_migration "$migration" && ! release_has_migration "$prev" "$migration"; then
                die "the database was changed one way by $migration, which $prev does not know - roll back with --with-db (the backup from before $cur)"
            fi
        done
    fi
    if [[ -n "$with_db" ]]; then
        backup_dir="$(find "$BACKUP_DIR" -mindepth 1 -maxdepth 1 -type d -name "*-pre-$cur" | sort | tail -n1)"
        [[ -n "$backup_dir" ]] || die "no backup pre-$cur found - roll back without --with-db, or restore-db by hand"
    fi
    step "Rollback $cur → $prev"
    ensure_status_dir
    dc stop queue scheduler app
    if [[ -n "$backup_dir" ]]; then
        backup "pre-rollback"
        restore_db_from "$backup_dir"
    fi
    # compose.yaml of the previous release, from its own image.
    extract_bundle "$prev"
    install -m 640 "$INCOMING/compose.yaml" "$COMPOSE_FILE"
    env_set RELEASE "$prev"
    dc up -d --wait --wait-timeout 300 --remove-orphans
    smoke_test "$prev" || die "$prev does not answer after the rollback - check: docker compose logs"
    install -m 750 "$INCOMING/deploy.sh" "$APP_DIR/deploy.sh.new" && mv -f "$APP_DIR/deploy.sh.new" "$APP_DIR/deploy.sh"
    rm -rf "$INCOMING"
    record_release "$cur" rolledback
    record_release "$prev" ok
    step "Rolled back to $prev$([[ -n "$backup_dir" ]] && echo " with the database of $(basename "$backup_dir")")"
}

cmd_backup() {
    take_lock skip
    log_to backup "backup ${1:-manual}"
    backup "${1:-manual}"
}

cmd_restore_db() {
    local dir="${1:-}" answer domain
    [[ -n "$dir" ]] || die "usage: restore-db <backup folder> (ls $BACKUP_DIR)"
    [[ "$dir" == /* ]] || dir="$BACKUP_DIR/$dir"
    [[ -d "$dir" ]] || die "$dir does not exist"
    domain="$(env_get SITE_DOMAIN)"
    printf 'The database of %s will be REPLACED with %s.\nType the domain to confirm: ' "$domain" "$dir"
    IFS= read -r answer
    [[ "$answer" == "$domain" ]] || die "not confirmed - nothing changed"
    take_lock wait
    log_to deploy "restore-db $dir"
    dc stop queue scheduler app
    backup "pre-restore"
    restore_db_from "$dir"
    # an older backup gets the migrations of the running release (e.g. its times to UTC - audit U1)
    step "Bringing the restored data up to $(env_get RELEASE)"
    dc run --rm -T app php artisan migrate --force --no-interaction
    dc up -d --wait --wait-timeout 300
    info "done - the current state before the restore is in $LAST_BACKUP"
}

# -----------------------------------------------------------------------------
# @description Moves the data of an existing installation in (former hosting): the database
# dump replaces the database, storage.tar.gz (optional) is unpacked into storage/app, then the
# migrations and the seed of the running release bring the data up to date.
# @param $1 Folder with db.sql or db.sql.gz and optionally storage.tar.gz.
# -----------------------------------------------------------------------------
cmd_import() {
    local dir="${1:-}" answer domain dump release
    [[ -n "$dir" && -d "$dir" ]] || die "usage: import <folder with db.sql[.gz] and storage.tar.gz>"
    dir="$(cd "$dir" && pwd)"
    release="$(env_get RELEASE)"
    [[ -n "$release" ]] || die "deploy a release first (docs/deploy/deploy_workflow.md) - import goes into a running installation"
    if [[ -f "$dir/db.sql.gz" ]]; then
        dump="$dir/db.sql.gz"
    elif [[ -f "$dir/db.sql" ]]; then
        gzip -c "$dir/db.sql" > "$dir/db.sql.gz"; chmod 600 "$dir/db.sql.gz"; dump="$dir/db.sql.gz"
    else
        die "no db.sql or db.sql.gz in $dir"
    fi
    gzip -t "$dump" || die "$dump is damaged"
    domain="$(env_get SITE_DOMAIN)"
    printf 'The database%s of %s will be REPLACED with the data of %s.\nType the domain to confirm: ' \
        "$([[ -f "$dir/storage.tar.gz" ]] && echo " and storage/app")" "$domain" "$dir"
    IFS= read -r answer
    [[ "$answer" == "$domain" ]] || die "not confirmed - nothing changed"
    take_lock wait
    log_to deploy "import $dir"
    dc stop queue scheduler app
    backup "pre-import"
    (cd "$dir" && sha256sum db.sql.gz > SHA256SUMS)
    restore_db_from "$dir"
    [[ -f "$dir/storage.tar.gz" ]] && restore_storage_from "$dir/storage.tar.gz"
    step "Bringing the data up to $release"
    dc run --rm -T app php artisan migrate --force --no-interaction
    dc run --rm -T app php artisan db:seed --force --no-interaction
    dc up -d --wait --wait-timeout 300
    smoke_test "$release" || die "the installation does not answer after the import - the state before it is in $LAST_BACKUP"
    step "Imported - the state before the import is in $LAST_BACKUP. Delete $dir (personal data)."
}

cmd_create_sysadmin() {
    [[ -t 0 ]] || die "run it in an interactive SSH session: ssh -t <server> /srv/app/deploy.sh create-sysadmin"
    dc run --rm app php artisan security:create-sysadmin --if-none
}

# -----------------------------------------------------------------------------
# @description The scheduled jobs of the user deploy: the nightly backup (02:40) and the host
#   status (every 10 minutes); other lines of the crontab are kept, ours are written again (the
#   paths of this deploy.sh). Writes the host status right away. Run by every release.
# -----------------------------------------------------------------------------
cmd_install_cron() {
    command -v crontab >/dev/null || die "crontab is missing - apt-get install cron (as root)"
    mkdir -p "$LOG_DIR"
    { crontab -l 2>/dev/null | grep -vF -e "$CRON_MARK" -e "$CRON_HOST_MARK" || true
      echo "40 2 * * * $APP_DIR/deploy.sh backup nightly >/dev/null 2>&1 $CRON_MARK"
      echo "*/10 * * * * $APP_DIR/deploy.sh host-status >/dev/null 2>&1 $CRON_HOST_MARK"
    } | crontab -
    info "nightly backup at 02:40 (log: $LOG_DIR/backup.log)"
    info "host status every 10 minutes ($HOST_STATUS_FILE)"
    ensure_status_dir
    write_host_status
}

# -----------------------------------------------------------------------------
# @description The folder of the host status, owned by the user deploy. A folder Docker made as
#   root (a release whose compose.yaml mounts it, started by an older deploy.sh) is given back
#   with the image of the running release (the user deploy may run containers).
# -----------------------------------------------------------------------------
ensure_status_dir() {
    if [[ -d "$STATUS_DIR" && ! -w "$STATUS_DIR" ]]; then
        local image release
        release="$(env_get RELEASE)"
        image="$(env_get IMAGE_PREFIX)-api:$release"
        if [[ -z "$release" ]] || ! docker run --rm --user 0 --network none --entrypoint chown -v "$STATUS_DIR:/status" "$image" "$(id -u):$(id -g)" /status >/dev/null 2>&1; then
            die "$STATUS_DIR is not writable for $(id -un) - as root: chown $(id -un): $STATUS_DIR"
        fi
    fi
    install -d -m 755 "$STATUS_DIR"
}

# -----------------------------------------------------------------------------
# @description A value of the host status: letters, digits, dot, dash, underscore only, at most
#   40 characters (no quoting needed in the JSON).
# @param $1 Value.
# -----------------------------------------------------------------------------
safe_word() {
    printf '%s' "$1" | tr -cd 'A-Za-z0-9._-' | cut -c1-40
}

# -----------------------------------------------------------------------------
# @description Writes status/host.json (format 1; times in unix seconds, null = unknown):
#     release     the running release
#     backups     latest_at (newest complete backup - with its SHA256SUMS), count, remote
#                 (off | unknown | ok | failed - the last copy to BACKUP_REMOTE) and remote_at
#     containers  [{service, state, health}] of the stack (null = Docker did not answer)
#     updates     security (security updates waiting, null = unknown - counted from a simulated
#                 dist-upgrade, so a new kernel held back by a plain upgrade counts too),
#                 security_since (since when some wait), reboot_required, reboot_since
#   No secret, no path, no personal data. Written to a temporary file and moved (the API never
#   reads half a file). Thresholds are the application's (Core → Stav systému).
# -----------------------------------------------------------------------------
write_host_status() {
    ensure_status_dir
    local now d t latest="null" count=0
    now="$(date +%s)"
    while IFS= read -r d; do
        [[ -f "$d/SHA256SUMS" ]] || continue
        count=$((count + 1))
        t="$(stat -c %Y "$d/SHA256SUMS")"
        [[ "$latest" == "null" || "$t" -gt "$latest" ]] && latest="$t"
    done < <(find "$BACKUP_DIR" -mindepth 1 -maxdepth 1 -type d 2>/dev/null)

    local remote="off" remote_at="null" state at
    if [[ -n "$(env_get BACKUP_REMOTE)" ]]; then
        remote="unknown"
        if [[ -f "$STATUS_DIR/backup-remote" ]] && read -r state at < "$STATUS_DIR/backup-remote" \
            && [[ "$state" =~ ^(ok|failed)$ && "$at" =~ ^[0-9]{1,12}$ ]]; then
            remote="$state"
            remote_at="$at"
        fi
    fi

    local containers="null" out svc cstate health
    if out="$(dc ps --all --format '{{.Service}}\t{{.State}}\t{{.Health}}' 2>/dev/null)"; then
        containers=""
        while IFS=$'\t' read -r svc cstate health; do
            svc="$(safe_word "$svc")"
            [[ -n "$svc" ]] || continue
            containers+="${containers:+,}{\"service\":\"$svc\",\"state\":\"$(safe_word "$cstate")\",\"health\":\"$(safe_word "$health")\"}"
        done <<< "$out"
        containers="[$containers]"
    fi

    local security="null" since="null" sim
    if sim="$(LC_ALL=C apt-get -s -o Debug::NoLocking=1 dist-upgrade 2>/dev/null)"; then
        security="$(grep -ciE '^Inst .*security' <<< "$sim" || true)"
        if [[ "$security" -gt 0 ]]; then
            [[ -f "$STATUS_DIR/security-since" ]] || printf '%s\n' "$now" > "$STATUS_DIR/security-since"
            since="$(tr -cd '0-9' < "$STATUS_DIR/security-since")"
            [[ -n "$since" ]] || since="$now"
        else
            rm -f "$STATUS_DIR/security-since"
        fi
    fi
    local reboot="false" reboot_at="null"
    if [[ -f /var/run/reboot-required ]]; then
        reboot="true"
        reboot_at="$(stat -c %Y /var/run/reboot-required)"
    fi

    local tmp
    tmp="$(mktemp "$STATUS_DIR/.host.XXXXXX")"
    printf '{"format":1,"written_at":%s,"release":"%s","backups":{"latest_at":%s,"count":%s,"remote":"%s","remote_at":%s},"containers":%s,"updates":{"security":%s,"security_since":%s,"reboot_required":%s,"reboot_since":%s}}\n' \
        "$now" "$(safe_word "$(env_get RELEASE)")" "$latest" "$count" "$remote" "$remote_at" "$containers" \
        "$security" "$since" "$reboot" "$reboot_at" > "$tmp"
    chmod 644 "$tmp"
    mv -f "$tmp" "$HOST_STATUS_FILE"
}

# -----------------------------------------------------------------------------
# @description Entry of the cron job: writes the host status, skipped while a release, rollback
#   or backup runs (the containers may be stopped on purpose - the next run writes).
# -----------------------------------------------------------------------------
cmd_host_status() {
    exec 9>"$LOCK_FILE"
    flock -n 9 || exit 0
    write_host_status
}

# -----------------------------------------------------------------------------
# @description Connects this installation to JS Servery of the central installation: reads the
#   three lines STATUS_REPORT_URL / _ID / _KEY (as shown once when the server is added there) on
#   stdin, checks them, writes them into .env (the key is never printed), recreates the API
#   containers and sends the first report (a run "by hand").
# @note The lines are read BEFORE the lock of the deployment steps is taken - a terminal left
#   waiting for the paste never blocks a release or the nightly backup.
# @note An installation already reporting as ANOTHER server (another STATUS_REPORT_ID - e.g. the
#   lines of a wrong server pasted) is switched only after a question on the terminal, or with
#   --replace; the same id (a new key) needs none.
# @param $1 optional --replace.
# @usage ssh -t <server> /srv/app/deploy.sh report-to   (paste the three lines, then Ctrl+D)
# -----------------------------------------------------------------------------
cmd_report_to() {
    local replace="${1:-}"
    [[ -z "$replace" || "$replace" == "--replace" ]] || die "usage: report-to [--replace]"
    [[ -n "$(env_get RELEASE)" ]] || die "no release is running yet - deploy the first release, then connect it"
    [[ -t 0 ]] && info "paste the three STATUS_REPORT_* lines from JS Servery, then Enter and Ctrl+D"
    # any separator between the three values: new lines, \r, the ESC E some terminals (kitty) send
    # for a new line in a paste, spaces; a value may be in quotes - only the values are taken
    local pair value url="" id="" secret=""
    while IFS= read -r pair; do
        value="${pair#*=}"
        value="${value#[\"\']}"
        case "${pair%%=*}" in
            STATUS_REPORT_URL) url="$value" ;;
            STATUS_REPORT_ID)  id="$value" ;;
            STATUS_REPORT_KEY) secret="$value" ;;
        esac
    done < <(LC_ALL=C grep -aoE "STATUS_REPORT_(URL|ID|KEY)=[\"']?[A-Za-z0-9._:/-]+" || true)
    [[ "$url" =~ ^https://[a-z0-9.-]+(:[0-9]+)?/api/js-servers/report$ ]] || die "STATUS_REPORT_URL must be https://<central>/api/js-servers/report"
    [[ "$id" =~ ^srv_[0-9a-f]{24}$ ]] || die "STATUS_REPORT_ID must be srv_ + 24 hex characters"
    [[ "$secret" =~ ^[0-9a-f]{64}$ ]] || die "STATUS_REPORT_KEY must be 64 hex characters"
    local current answer=""
    current="$(env_get STATUS_REPORT_ID)"
    if [[ -n "$current" && "$current" != "$id" && "$replace" != "--replace" ]]; then
        warn "this installation already reports to JS Servery as $current - the pasted lines are of $id"
        if { exec 3</dev/tty; } 2>/dev/null; then
            printf '      replace the connection (the server %s stops reporting)? [y/N] ' "$current" >&2
            read -r answer <&3 || true
            exec 3<&-
        fi
        [[ "$answer" =~ ^[yYaA]$ ]] || die "nothing changed - run it again with --replace to switch to $id"
    fi
    take_lock wait
    env_set STATUS_REPORT_URL "$url"
    env_set STATUS_REPORT_ID "$id"
    env_set STATUS_REPORT_KEY "$secret"
    chmod 600 "$ENV_FILE"
    info "STATUS_REPORT_* written to .env (the key is not shown) - copy .env into Bitwarden again"
    step "Restarting the API with the new values (unavailable for a few seconds)"
    dc up -d --wait --wait-timeout 300 app queue scheduler
    step "First report"
    if dc exec -T app php artisan system:check --manual >/dev/null; then
        info "sent - the server shows up in JS Servery within a minute"
    else
        warn "a check of this installation fails - the report was sent anyway; see Core → Stav systému"
    fi
}

# -----------------------------------------------------------------------------
# @description Checks the scheduled jobs and the host status (warnings only - a new server gets
#   them with its first release).
# -----------------------------------------------------------------------------
check_host() {
    step "Checking the scheduled jobs and the host status"
    if [[ -z "$(env_get RELEASE)" ]]; then
        info "no release yet - the first release sets them up"
        return 0
    fi
    local -a problems=()
    local jobs age
    jobs="$(crontab -l 2>/dev/null || true)"
    grep -qF "$CRON_MARK" <<< "$jobs" || problems+=("the nightly backup is not scheduled - $APP_DIR/deploy.sh install-cron")
    grep -qF "$CRON_HOST_MARK" <<< "$jobs" || problems+=("the host status is not scheduled - $APP_DIR/deploy.sh install-cron")
    if [[ -f "$HOST_STATUS_FILE" ]]; then
        age=$(( $(date +%s) - $(stat -c %Y "$HOST_STATUS_FILE") ))
        (( age > 1800 )) && problems+=("$HOST_STATUS_FILE is $((age / 60)) minutes old - is cron running? (systemctl status cron)")
    else
        problems+=("$HOST_STATUS_FILE is missing - $APP_DIR/deploy.sh install-cron")
    fi
    local p
    for p in "${problems[@]}"; do warn "$p"; done
    [[ ${#problems[@]} -eq 0 ]] && info "OK (backup and host status scheduled, host status fresh)"
    return 0
}

# -----------------------------------------------------------------------------
# @description Short summary of status/host.json for `status` (backups, containers, updates) -
#   python3 of Ubuntu reads the JSON; without it nothing is printed.
# -----------------------------------------------------------------------------
host_status_summary() {
    command -v python3 >/dev/null || return 0
    python3 - "$HOST_STATUS_FILE" <<'PY' 2>/dev/null || true
import json, sys, time
h = json.load(open(sys.argv[1]))
now = time.time()
b = h.get("backups") or {}
age = "none" if not b.get("latest_at") else "%d h ago" % ((now - b["latest_at"]) // 3600)
print("backups: newest %s, %s kept, copy outside: %s" % (age, b.get("count", 0), b.get("remote", "?")))
c = h.get("containers")
if c is None:
    print("containers: Docker did not answer")
else:
    bad = [x["service"] + " " + x["state"] for x in c if x.get("state") != "running" or x.get("health") == "unhealthy"]
    print("containers: %d of %d running%s" % (len(c) - len([x for x in c if x.get("state") != "running"]), len(c), ("; problem: " + ", ".join(bad)) if bad else ""))
u = h.get("updates") or {}
sec = u.get("security")
print("updates: %s security waiting%s" % ("?" if sec is None else sec, ", RESTART NEEDED" if u.get("reboot_required") else ""))
PY
}

cmd_status() {
    step "Release"
    info "running: $(env_get RELEASE)"
    [[ -f "$RELEASES_LOG" ]] && tail -n 5 "$RELEASES_LOG" | sed 's/^/      /'
    step "Containers"
    dc ps --format 'table {{.Service}}\t{{.Status}}'
    step "Backups"
    find "$BACKUP_DIR" -mindepth 1 -maxdepth 1 -type d -printf '%f\n' 2>/dev/null | sort | tail -n 5 | sed 's/^/      /'
    step "Host status"
    if [[ -f "$HOST_STATUS_FILE" ]]; then
        info "written $(( ($(date +%s) - $(stat -c %Y "$HOST_STATUS_FILE")) / 60 )) min ago ($HOST_STATUS_FILE)"
        host_status_summary | sed 's/^/      /'
    else
        info "not written yet - $APP_DIR/deploy.sh install-cron"
    fi
    step "JS Servery"
    local report_id report_url
    report_id="$(env_get STATUS_REPORT_ID)"
    report_url="$(env_get STATUS_REPORT_URL)"
    if [[ -n "$report_id" ]]; then
        report_url="${report_url#https://}"
        info "connected as $report_id - reports to ${report_url%%/*} (its own check: Core → Stav systému)"
    else
        info "not connected - $APP_DIR/deploy.sh report-to"
    fi
    step "Disk"
    df -h / | tail -n 1 | awk '{ print "      used " $3 " of " $2 " (" $5 "), free " $4 }'
}

# -----------------------------------------------------------------------------
# @description Entry of GitHub Actions (forced command of its SSH key): runs only the allowed
# commands of SSH_ORIGINAL_COMMAND; `release` reads the registry login from stdin first.
# -----------------------------------------------------------------------------
cmd_ci() {
    local -a args
    read -r -a args <<< "${SSH_ORIGINAL_COMMAND:-}"
    case "${args[0]:-}" in
        release)
            [[ ${#args[@]} -eq 2 ]] || die "usage: release <tag>"
            validate_tag "${args[1]}"
            registry_login_stdin
            cmd_release "${args[1]}" ;;
        rollback)
            [[ ${#args[@]} -le 2 ]] || die "usage: rollback [--with-db]"
            cmd_rollback "${args[1]:-}" ;;
        status)
            cmd_status ;;
        *)  die "command not allowed for the deploy key: '${SSH_ORIGINAL_COMMAND:-}'" ;;
    esac
}

main() {
    [[ $EUID -ne 0 ]] || die "run as the user deploy, not root"
    command -v docker >/dev/null || die "docker is missing - deploy/vps/bootstrap.sh"
    cd "$APP_DIR"
    local cmd="${1:-}"
    shift || true
    case "$cmd" in
        release)         cmd_release "$@" ;;
        rollback)        cmd_rollback "$@" ;;
        backup)          cmd_backup "$@" ;;
        restore-db)      cmd_restore_db "$@" ;;
        import)          cmd_import "$@" ;;
        create-sysadmin) cmd_create_sysadmin ;;
        install-cron)    cmd_install_cron ;;
        host-status)     cmd_host_status ;;
        report-to)       cmd_report_to "$@" ;;
        check)           check_env; check_host ;;
        status)          cmd_status ;;
        ci)              cmd_ci ;;
        *) sed -n '/^# @description/,/^# @usage/p' "$0" | sed 's/^# \{0,1\}//'; exit 1 ;;
    esac
}

main "$@"
