#!/usr/bin/env bash
# =============================================================================
# @file verify.sh
# @path deploy/vps/verify.sh
# @project JS web-platform
# @author JS
# @created 2026
# @description READ-ONLY check of one production installation, run from YOUR computer
#   (./dev.sh verify). It looks at the server from three sides and prints one line per check -
#   PASS / WARN / FAIL - and a summary:
#     server    as the user `deploy` over SSH (the alias of ~/.ssh/config): deploy.sh check, the
#               containers and their health, Redis, the cache of the app, backups, cron, disk,
#               mode of .env, published ports
#     external  as a visitor (curl / openssl from this computer): HTTPS and the certificate,
#               redirects http → https and www → domain, security headers, noindex only on the
#               client portal, /.env and /.git hidden, /api/version = the running release,
#               robots.txt
#     root      as root with your server key (optional): firewall, connection limit per IP,
#               fail2ban, SSH without passwords, automatic updates, pending reboot, open ports
# @usage From the repository root:
#     ./dev.sh verify                          # alias klient-vps, domain read from the server
#     deploy/vps/verify.sh --alias jonclsolutions-vps --key ~/.ssh/id_ed25519_server
#     deploy/vps/verify.sh --skip-root         # without the root checks
#     deploy/vps/verify.sh --skip-server --domain example.com   # only the visitor's view
#   Options: --alias <ssh alias> (default klient-vps), --domain <domain> (default SITE_DOMAIN of
#   the server), --root-host <IP / host> (default HostName of the alias), --key <root key>
#   (default ~/.ssh/id_ed25519_server), --skip-server, --skip-external, --skip-root, -h.
# @security Only READS: nothing on the server is changed, restarted or installed. No secret is
#   printed - the Redis password is used only inside its container, .env is never shown (only
#   SITE_DOMAIN and RELEASE are read from it). Uses your existing SSH keys / agent; may ask for the
#   passphrase of your key once per side. Works with the bash 3.2 of macOS.
# @return 0 = no FAIL (warnings allowed), 1 = at least one FAIL, 2 = wrong usage.
# =============================================================================
set -uo pipefail

ALIAS="klient-vps"
DOMAIN=""
ROOT_HOST=""
KEY="$HOME/.ssh/id_ed25519_server"
DO_SERVER=1
DO_EXTERNAL=1
DO_ROOT=1
RELEASE=""
N_PASS=0
N_WARN=0
N_FAIL=0

if [[ -t 1 ]]; then
    C_PASS=$'\e[32m'; C_WARN=$'\e[33m'; C_FAIL=$'\e[31m'; C_HEAD=$'\e[34m'; C_OFF=$'\e[0m'
else
    C_PASS=""; C_WARN=""; C_FAIL=""; C_HEAD=""; C_OFF=""
fi

usage() {
    sed -n '/^# @usage/,/^# @security/p' "$0" | sed -e '$d' -e 's/^# \{0,1\}//'
    exit 2
}

# -----------------------------------------------------------------------------
# @description Prints one result line and counts it.
# @param $1 PASS | WARN | FAIL. @param $2 Side (server / external / root). @param $3 Message.
# -----------------------------------------------------------------------------
report() {
    local color
    case "$1" in
        PASS) N_PASS=$((N_PASS + 1)); color="$C_PASS" ;;
        WARN) N_WARN=$((N_WARN + 1)); color="$C_WARN" ;;
        FAIL) N_FAIL=$((N_FAIL + 1)); color="$C_FAIL" ;;
        *) return 0 ;;
    esac
    printf '%s%-4s%s  %-8s  %s\n' "$color" "$1" "$C_OFF" "$2" "$3"
}

section() { printf '\n%s== %s%s\n' "$C_HEAD" "$*" "$C_OFF"; }

# -----------------------------------------------------------------------------
# @description Reads the `STATUS|message` lines of a remote check (INFO lines carry values).
# @param $1 Side name.
# -----------------------------------------------------------------------------
read_remote() {
    local side="$1" status message complete=0
    while IFS='|' read -r status message; do
        case "$status" in
            PASS|WARN|FAIL) report "$status" "$side" "$message" ;;
            INFO)
                case "$message" in
                    SITE_DOMAIN=*) [[ -z "$DOMAIN" ]] && DOMAIN="${message#SITE_DOMAIN=}" ;;
                    RELEASE=*) RELEASE="${message#RELEASE=}" ;;
                    END) complete=1 ;;
                esac ;;
        esac
    done
    # Every remote check ends with INFO|END - without it the check stopped half-way.
    [[ $complete -eq 1 ]] || report FAIL "$side" "the check stopped before its end - some checks did not run"
}

parse_args() {
    while [[ $# -gt 0 ]]; do
        case "$1" in
            --alias) ALIAS="${2:-}"; shift 2 ;;
            --domain) DOMAIN="${2:-}"; shift 2 ;;
            --root-host) ROOT_HOST="${2:-}"; shift 2 ;;
            --key) KEY="${2:-}"; shift 2 ;;
            --skip-server) DO_SERVER=0; shift ;;
            --skip-external) DO_EXTERNAL=0; shift ;;
            --skip-root) DO_ROOT=0; shift ;;
            -h|--help) usage ;;
            *) printf 'unknown option: %s\n' "$1" >&2; usage ;;
        esac
    done
    [[ "$ALIAS" =~ ^[A-Za-z0-9._@-]+$ ]] || { echo "invalid --alias" >&2; exit 2; }
    [[ -z "$DOMAIN" || "$DOMAIN" =~ ^[a-z0-9.-]+$ ]] || { echo "invalid --domain" >&2; exit 2; }
    if [[ $DO_SERVER -eq 0 && $DO_EXTERNAL -eq 1 && -z "$DOMAIN" ]]; then
        echo "--skip-server needs --domain <domain>" >&2; exit 2
    fi
}

# =============================================================================
# Server - as `deploy` (runs on the server, read-only)
# =============================================================================
server_script() {
    cat <<'REMOTE'
set -u
# The script itself comes on stdin (ssh … bash -s): every command that could read stdin gets
# </dev/null, otherwise it would swallow the rest of the script (docker compose exec does).
say() { echo "$1|$2"; }
cd /srv/app 2>/dev/null || { say FAIL "/srv/app is missing - docs/deploy/setup_hosting.md, step 10"; exit 0; }
envv() {
    sed -n "s/^[[:space:]]*$1[[:space:]]*=[[:space:]]*//p" .env 2>/dev/null | tail -n1 \
        | sed -e 's/\r$//' -e 's/[[:space:]]*$//' -e 's/^"\(.*\)"$/\1/' -e "s/^'\(.*\)'$/\1/"
}
echo "INFO|SITE_DOMAIN=$(envv SITE_DOMAIN)"
echo "INFO|RELEASE=$(envv RELEASE)"
say PASS "release $(envv RELEASE) is set in .env"

mode="$(stat -c %a .env 2>/dev/null)"
if [ "$mode" = "600" ]; then say PASS ".env readable by its owner only (600)"
else say FAIL ".env has mode ${mode:-?} - chmod 600 /srv/app/.env"; fi

out="$(./deploy.sh check </dev/null 2>&1 | sed 's/\x1b\[[0-9;]*m//g')"
if ! printf '%s\n' "$out" | grep -q 'OK ('; then
    say FAIL "deploy.sh check refused .env - run /srv/app/deploy.sh check"
else
    warnings="$(printf '%s\n' "$out" | grep -c '^[[:space:]]*!')"
    if [ "$warnings" -eq 0 ]; then say PASS "deploy.sh check: .env OK, no warning"
    else say WARN "deploy.sh check: $warnings warning(s) - run /srv/app/deploy.sh check"; fi
fi

# the WebSocket server of the instant updates runs only while REALTIME_ENABLED is on (deploy.sh)
services="proxy app queue scheduler db redis"
[[ "$(envv REALTIME_ENABLED)" =~ ^(false|0|off|no)$ ]] || services="$services realtime"
for service in $services; do
    line="$(docker compose ps --format '{{.Service}} {{.State}} {{.Health}}' "$service" </dev/null 2>/dev/null | head -n1)"
    state="$(echo "$line" | awk '{print $2}')"
    health="$(echo "$line" | awk '{print $3}')"
    if [ "$state" != "running" ]; then say FAIL "container $service is ${state:-missing}"
    elif [ -n "$health" ] && [ "$health" != "healthy" ]; then say FAIL "container $service is running but $health"
    else say PASS "container $service running${health:+ ($health)}"; fi
done

pong="$(docker compose exec -T redis sh -c 'case "$REDIS_PASSWORD" in ""|null) ;; *) export REDISCLI_AUTH="$REDIS_PASSWORD" ;; esac; redis-cli ping' </dev/null 2>/dev/null | tr -d '\r')"
if [ "$pong" = "PONG" ]; then say PASS "Redis answers its password-protected ping"
else say FAIL "Redis does not answer (${pong:-no reply}) - docker compose logs redis"; fi

memory="$(docker compose exec -T redis sh -c 'case "$REDIS_PASSWORD" in ""|null) ;; *) export REDISCLI_AUTH="$REDIS_PASSWORD" ;; esac; redis-cli info memory' </dev/null 2>/dev/null | tr -d '\r')"
used="$(echo "$memory" | sed -n 's/^used_memory://p')"
max="$(echo "$memory" | sed -n 's/^maxmemory://p')"
if [ -n "$used" ] && [ -n "$max" ] && [ "$max" -gt 0 ]; then
    pct=$((used * 100 / max))
    if [ "$pct" -ge 90 ]; then say WARN "Redis uses $pct % of its memory - the oldest keys are being dropped"
    else say PASS "Redis uses $pct % of its memory limit"; fi
fi

reach="$(docker compose exec -T app php -r 'try { $r = new Redis(); $r->connect(getenv("REDIS_HOST") ?: "redis", (int) (getenv("REDIS_PORT") ?: 6379), 3); $p = getenv("REDIS_PASSWORD"); if ($p !== false && $p !== "" && $p !== "null") { $r->auth($p); } $a = $r->ping(); echo ($a === true || $a === "+PONG" || $a === "PONG") ? "OK" : "NO"; } catch (Throwable $e) { echo "ERR " . get_class($e); }' </dev/null 2>/dev/null | tr -d '\r')"
if [ "$reach" = "OK" ]; then say PASS "the app reaches Redis (phpredis, password)"
else say FAIL "the app cannot reach Redis (${reach:-no reply})"; fi

drivers="$(docker compose exec -T app php artisan about --only=drivers --json </dev/null 2>/dev/null | tr -d ' \r\n')"
case "$drivers" in
    *'"cache":"redis"'*) say PASS "Laravel cache store is redis" ;;
    "") say WARN "Laravel drivers could not be read (php artisan about)" ;;
    *) say FAIL "Laravel cache store is not redis" ;;
esac

newest="$(find backups -mindepth 1 -maxdepth 1 -type d 2>/dev/null | sort | tail -n1)"
if [ -z "$newest" ]; then say FAIL "no backup in /srv/app/backups - deploy.sh backup manual"
elif [ -n "$(find backups -mindepth 1 -maxdepth 1 -type d -mmin -1560 2>/dev/null | head -n1)" ]; then
    say PASS "latest backup $(basename "$newest") is younger than 26 h"
else say FAIL "the latest backup $(basename "$newest") is older than 26 h - check logs/backup.log"; fi

if crontab -l </dev/null 2>/dev/null | grep -q 'web-platform-backup'; then say PASS "nightly backup scheduled (cron)"
else say FAIL "nightly backup not scheduled - /srv/app/deploy.sh install-cron"; fi

if crontab -l </dev/null 2>/dev/null | grep -q 'web-platform-host-status'; then say PASS "host status scheduled every 10 minutes (cron)"
else say FAIL "host status not scheduled - /srv/app/deploy.sh install-cron"; fi

if [ -n "$(find status/host.json -mmin -31 2>/dev/null)" ]; then say PASS "host status written in the last 30 minutes (status/host.json)"
elif [ -f status/host.json ]; then say FAIL "host status older than 30 minutes - is cron running? (systemctl status cron)"
else say FAIL "no host status (status/host.json) - /srv/app/deploy.sh install-cron"; fi

if [ -n "$(envv BACKUP_REMOTE)" ]; then say PASS "backups are copied off the server (BACKUP_REMOTE)"
else say WARN "backups stay only on this VPS (BACKUP_REMOTE empty) - docs/deploy/deploy_workflow.md, chapter 9"; fi

disk="$(df -P / | awk 'NR == 2 { gsub("%", "", $5); print $5 }')"
if [ "${disk:-0}" -ge 90 ]; then say FAIL "disk $disk % full"
elif [ "${disk:-0}" -ge 80 ]; then say WARN "disk $disk % full"
else say PASS "disk $disk % used"; fi

published="$(docker ps --format '{{.Names}} {{.Ports}}' </dev/null 2>/dev/null)"
bad=""
while read -r name ports; do
    [ -n "$name" ] || continue
    for port in $(echo "$ports" | grep -oE '(0\.0\.0\.0|\[::\]|::):[0-9]+' | sed 's/.*://' | sort -u); do
        case "$name:$port" in
            *proxy*:80|*proxy*:443) ;;
            *) bad="$bad $name:$port" ;;
        esac
    done
done <<EOF_PORTS
$published
EOF_PORTS
if [ -z "$bad" ]; then say PASS "only the proxy publishes ports (80, 443) - database and Redis stay inside"
else say FAIL "ports published to the internet:$bad"; fi
echo "INFO|END"
REMOTE
}

check_server() {
    section "Server ($ALIAS, as deploy)"
    local output
    if ! output="$(server_script | ssh -o ConnectTimeout=10 "$ALIAS" 'bash -s' 2>/dev/null)"; then
        [[ -z "$output" ]] && { report FAIL server "cannot connect: ssh $ALIAS"; return; }
    fi
    read_remote server <<< "$output"
}

# =============================================================================
# External - as a visitor (curl / openssl on this computer)
# =============================================================================

# @description Response headers of a URL (status line first), empty when it cannot be fetched.
headers() { curl -sI --max-time 15 "$1" 2>/dev/null | tr -d '\r' || true; }

# @description Header value from a headers block. @param $1 headers @param $2 lower-case name
header_value() { printf '%s\n' "$1" | awk -v n="$2:" 'tolower($1) == n { $1 = ""; sub(/^ /, ""); print; exit }'; }

# @description HTTP status of a URL (000 = no connection).
status_of() {
    local code
    code="$(curl -s -o /dev/null --max-time 15 -w '%{http_code}' "$1" 2>/dev/null)"
    echo "${code:-000}"
}

check_external() {
    section "External (https://$DOMAIN, as a visitor)"
    local base="https://$DOMAIN" code h location value

    code="$(status_of "$base/cs")"
    if [[ "$code" == "200" ]]; then report PASS external "$base/cs answers 200"
    elif [[ "$code" == "503" && -n "$(header_value "$(headers "$base/cs")" retry-after)" ]]; then report WARN external "$base/cs answers 503 - the website is in maintenance"
    else report FAIL external "$base/cs answers $code"; return; fi

    if command -v openssl >/dev/null 2>&1; then
        local cert
        cert="$(echo | openssl s_client -connect "$DOMAIN:443" -servername "$DOMAIN" 2>/dev/null | openssl x509 2>/dev/null)"
        if [[ -z "$cert" ]]; then report WARN external "certificate could not be read (openssl)"
        elif echo "$cert" | openssl x509 -noout -checkend $((21 * 86400)) >/dev/null 2>&1; then
            report PASS external "certificate valid more than 21 days ($(echo "$cert" | openssl x509 -noout -enddate | sed 's/notAfter=//'))"
        elif echo "$cert" | openssl x509 -noout -checkend $((7 * 86400)) >/dev/null 2>&1; then
            report WARN external "certificate expires within 21 days - Caddy renews it itself; check docker compose logs proxy"
        else report FAIL external "certificate expires within 7 days or has expired"; fi
    else
        report WARN external "openssl missing on this computer - certificate not checked"
    fi

    h="$(headers "http://$DOMAIN/")"
    code="$(printf '%s\n' "$h" | awk 'NR == 1 { print $2 }')"
    location="$(header_value "$h" location)"
    if [[ "$code" =~ ^30[178]$ && "$location" == https://* ]]; then report PASS external "http:// redirects to https:// ($code)"
    else report FAIL external "http:// does not redirect to https:// (${code:-no answer})"; fi

    h="$(headers "https://www.$DOMAIN/")"
    code="$(printf '%s\n' "$h" | awk 'NR == 1 { print $2 }')"
    location="$(header_value "$h" location)"
    if [[ -z "$h" ]]; then report WARN external "www.$DOMAIN does not answer (DNS of www - docs/deploy/setup_hosting.md, step 12)"
    elif [[ "$code" =~ ^30[178]$ && "$location" == "https://$DOMAIN/"* ]]; then report PASS external "www.$DOMAIN redirects to $DOMAIN"
    else report FAIL external "www.$DOMAIN does not redirect to https://$DOMAIN ($code ${location:-})"; fi

    h="$(headers "$base/cs")"
    local name
    for name in strict-transport-security content-security-policy x-content-type-options x-frame-options referrer-policy permissions-policy; do
        if [[ -n "$(header_value "$h" "$name")" ]]; then report PASS external "header $name present"
        else report FAIL external "header $name missing on the pages"; fi
    done
    value="$(header_value "$h" x-robots-tag)"
    if [[ -z "$value" ]]; then report PASS external "public pages are open to search engines (no X-Robots-Tag)"
    else report FAIL external "public pages send X-Robots-Tag: $value - they would disappear from search engines"; fi
    if [[ -z "$(header_value "$h" server)" ]]; then report PASS external "no Server header (software not revealed)"
    else report WARN external "Server header present: $(header_value "$h" server)"; fi

    h="$(headers "$base/cs/projects/login/verify-check")"
    value="$(header_value "$h" x-robots-tag)"
    if [[ "$value" == *noindex* ]]; then report PASS external "client portal is kept out of search engines ($value)"
    else report FAIL external "client portal has no X-Robots-Tag noindex"; fi

    value="$(header_value "$(headers "$base/admin")" x-robots-tag)"
    if [[ "$value" == *noindex* ]]; then report PASS external "administration is kept out of search engines ($value)"
    else report FAIL external "administration has no X-Robots-Tag noindex"; fi

    local path
    for path in /.env /.git/config /api/.env /composer.json; do
        code="$(status_of "$base$path")"
        if [[ "$code" == "404" || "$code" == "403" ]]; then report PASS external "$path is hidden ($code)"
        else report FAIL external "$path answers $code - must be 404"; fi
    done

    local version
    version="$(curl -sS --max-time 15 "$base/api/version" 2>/dev/null | sed -n 's/.*"version"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p')"
    if [[ -z "$version" ]]; then report FAIL external "/api/version does not answer"
    elif [[ -n "$RELEASE" && "$version" != "$RELEASE" ]]; then report FAIL external "/api/version is $version, .env says $RELEASE"
    else report PASS external "/api/version answers $version"; fi

    h="$(headers "$base/api/version")"
    if [[ "$(header_value "$h" content-security-policy)" == *"default-src 'none'"* ]]; then report PASS external "API answers carry their strict CSP"
    else report WARN external "API answer without CSP default-src 'none'"; fi

    local robots
    robots="$(curl -sS --max-time 15 "$base/robots.txt" 2>/dev/null)"
    if [[ "$robots" == *"Sitemap:"* ]]; then report PASS external "robots.txt lists the sitemap"
    else report WARN external "robots.txt without Sitemap - docs/deploy/setup_hosting.md, step 13"; fi
}

# =============================================================================
# Root - firewall and system (runs on the server as root, read-only)
# =============================================================================
root_script() {
    cat <<'REMOTE'
set -u
say() { echo "$1|$2"; }

st="$(ufw status 2>/dev/null)"
if echo "$st" | grep -q 'Status: active'; then say PASS "firewall ufw active"
else say FAIL "firewall ufw is not active - bootstrap.sh"; fi
# "OpenSSH" is the ufw profile of port 22 (some server images add it) - the same as 22/tcp.
extra="$(echo "$st" | awk '/ALLOW/ { print $1 }' | sort -u | grep -vxE '22/tcp|80/tcp|443/tcp|443/udp|OpenSSH' | tr '\n' ' ')"
if [ -z "$extra" ]; then say PASS "ufw allows only 22/tcp, 80/tcp, 443/tcp, 443/udp"
else say WARN "ufw also allows: $extra"; fi

rule="$(iptables -S DOCKER-USER 2>/dev/null | grep 'web-platform-connlimit' | head -n1)"
limit="$(echo "$rule" | sed -n 's/.*--connlimit-above \([0-9]*\).*/\1/p')"
if [ -n "$limit" ] && [ "$(systemctl is-active web-platform-connlimit 2>/dev/null)" = "active" ]; then
    say PASS "connection limit $limit per IP on 80 / 443 (survives a reboot)"
elif [ -n "$limit" ]; then say WARN "connection limit set but its service is not active - it would be lost after a reboot"
else say WARN "no connection limit per IP - fine only behind Cloudflare (CONN_LIMIT=0), else bash bootstrap.sh"; fi

if [ "$(systemctl is-active fail2ban 2>/dev/null)" = "active" ] && fail2ban-client status sshd >/dev/null 2>&1; then
    say PASS "fail2ban guards SSH"
else say FAIL "fail2ban (jail sshd) is not running"; fi

sshd_conf="$(sshd -T 2>/dev/null)"
if echo "$sshd_conf" | grep -qi '^passwordauthentication no'; then say PASS "SSH: passwords off (keys only)"
else say FAIL "SSH accepts passwords - bootstrap.sh"; fi
if echo "$sshd_conf" | grep -qiE '^permitrootlogin (prohibit-password|without-password|no)'; then say PASS "SSH: root only with a key"
else say FAIL "SSH: root may log in with a password"; fi

if grep -qs 'Unattended-Upgrade "1"' /etc/apt/apt.conf.d/20auto-upgrades; then say PASS "automatic security updates on"
else say WARN "automatic security updates off - bootstrap.sh"; fi

if [ -f /var/run/reboot-required ]; then say WARN "the system waits for a reboot (security update) - it reboots at 04:30 by itself when AUTO_REBOOT=yes"
else say PASS "no reboot pending"; fi

open="$(ss -Htln 2>/dev/null | awk '{ print $4 }' | grep -vE '^(127\.|\[::1\]|::1|\[::ffff:127\.)' | grep -v '%lo' | sed 's/.*://' | sort -un | grep -vxE '22|80|443' | tr '\n' ' ')"
if [ -z "$open" ]; then say PASS "listening to the outside only on 22, 80, 443"
else say WARN "also listening on port(s) $open (ufw blocks them, check what it is: ss -tlnp)"; fi
echo "INFO|END"
REMOTE
}

check_root() {
    if [[ -z "$ROOT_HOST" ]]; then
        ROOT_HOST="$(ssh -G "$ALIAS" 2>/dev/null | awk '$1 == "hostname" { print $2; exit }')"
    fi
    section "System (root@$ROOT_HOST)"
    [[ -n "$ROOT_HOST" ]] || { report WARN root "host unknown - use --root-host <IP>"; return; }
    local -a key_args=()
    [[ -f "$KEY" ]] && key_args=(-i "$KEY" -o IdentitiesOnly=yes)
    local output
    if ! output="$(root_script | ssh "${key_args[@]+"${key_args[@]}"}" -o ConnectTimeout=10 "root@$ROOT_HOST" 'bash -s' 2>/dev/null)"; then
        [[ -z "$output" ]] && { report FAIL root "cannot connect: ssh root@$ROOT_HOST (key $KEY)"; return; }
    fi
    read_remote root <<< "$output"
}

main() {
    parse_args "$@"
    printf 'Read-only check of the installation - nothing is changed.\n'
    [[ $DO_SERVER -eq 1 ]] && check_server
    if [[ $DO_EXTERNAL -eq 1 ]]; then
        if [[ -n "$DOMAIN" ]]; then check_external
        else section "External"; report FAIL external "domain unknown - use --domain <domain>"; fi
    fi
    [[ $DO_ROOT -eq 1 ]] && check_root
    printf '\n%d PASS, %d WARN, %d FAIL\n' "$N_PASS" "$N_WARN" "$N_FAIL"
    [[ $N_FAIL -eq 0 ]]
}

main "$@"
