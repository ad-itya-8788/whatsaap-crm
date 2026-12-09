#!/usr/bin/env bash
set -euo pipefail

port="${PORT:-10000}"
if [[ ! "$port" =~ ^[1-9][0-9]{0,4}$ ]] || (( port > 65535 )); then
    echo "PORT must be a valid TCP port." >&2
    exit 1
fi

export RENDER_HTTP_PORT="$port"
export APP_URL="${APP_URL:-${RENDER_EXTERNAL_URL:-http://localhost:$port}}"
: "${APP_KEY:?Set a stable Laravel APP_KEY in the service environment}"
if [[ "${RENDER_RUN_BACKGROUND:-true}" == true && "$1" == apache2-foreground && "${QUEUE_CONNECTION:-database}" == database ]]; then
    export CRM_INBOUND_QUEUE="${CRM_INBOUND_QUEUE:-inbound}"
fi

app_origin="${APP_URL%/}"
app_host="${app_origin#*://}"
app_host="${app_host%%/*}"
export REVERB_HOST="${REVERB_HOST:-$app_host}"
export REVERB_PORT="${REVERB_PORT:-443}"
export REVERB_SCHEME="${REVERB_SCHEME:-https}"
export REVERB_ALLOWED_ORIGINS="${REVERB_ALLOWED_ORIGINS:-${app_host%%:*}}"
export REVERB_SERVER_HOST="${REVERB_SERVER_HOST:-127.0.0.1}"
export REVERB_SERVER_PORT="${REVERB_SERVER_PORT:-8080}"
if [[ "${RENDER_RUN_BACKGROUND:-true}" == true && "${RUN_REVERB:-true}" == true && "$1" == apache2-foreground ]]; then
    export REVERB_PUBLISH_HOST="${REVERB_PUBLISH_HOST:-127.0.0.1}"
    export REVERB_PUBLISH_PORT="${REVERB_PUBLISH_PORT:-$REVERB_SERVER_PORT}"
    export REVERB_PUBLISH_SCHEME="${REVERB_PUBLISH_SCHEME:-http}"
fi

if [[ "${RENDER:-}" == true ]]; then
    export APP_DEBUG=false
    export MYSQL_ATTR_SSL_CA="${MYSQL_ATTR_SSL_CA:-/etc/ssl/certs/ca-certificates.crt}"
fi

as_app() {
    setpriv --reuid=www-data --regid=www-data --init-groups -- "$@"
}

mysql_ca="${MYSQL_ATTR_SSL_CA:-}"
if [[ -n "$mysql_ca" ]]; then
    as_app php -r '
    $path = $argv[1];
    if (!str_starts_with($path, "/")) {
        fwrite(STDERR, "MYSQL_ATTR_SSL_CA must be a Linux absolute path. Enter only the path as the variable value, without quotes.\n");
        exit(1);
    }
    if (!is_file($path)) {
        fwrite(STDERR, "MYSQL_ATTR_SSL_CA file is missing or inaccessible to the PHP worker.\n");
        exit(1);
    }
    $pem = @file_get_contents($path);
    if ($pem === false) {
        fwrite(STDERR, "MYSQL_ATTR_SSL_CA file is unreadable by the PHP worker.\n");
        exit(1);
    }
    if (@openssl_x509_read($pem) === false) {
        fwrite(STDERR, "MYSQL_ATTR_SSL_CA file does not contain a valid PEM certificate.\n");
        exit(1);
    }
' -- "$mysql_ca"
    echo "MySQL TLS CA is readable and contains a PEM certificate."
fi

printf 'Listen %s\n' "$port" > /etc/apache2/ports.conf
as_app php artisan config:cache --no-interaction --quiet
as_app php artisan route:cache --no-interaction --quiet
as_app php artisan view:cache --no-interaction --quiet

if [[ "${RENDER_RUN_BACKGROUND:-true}" != true ]] || [[ "$1" != apache2-foreground ]]; then
    exec "$@"
fi

run_reverb() {
    while true; do
        as_app php artisan reverb:start --host="$REVERB_SERVER_HOST" --port="$REVERB_SERVER_PORT" \
            --no-interaction || true
        sleep 5
    done
}

run_queue() {
    local queues="${DB_QUEUE:-default}"
    if [[ -n "${CRM_INBOUND_QUEUE:-}" && "${QUEUE_CONNECTION:-database}" == database ]]; then
        queues="$CRM_INBOUND_QUEUE,$queues"
    fi
    local timeout=100
    if [[ "${QUEUE_CONNECTION:-database}" == database && "${DB_QUEUE_RETRY_AFTER:-120}" =~ ^[0-9]+$ ]]; then
        local retry_after="${DB_QUEUE_RETRY_AFTER:-120}"
        if (( retry_after <= timeout )); then
            timeout=$(( retry_after > 1 ? retry_after - 1 : 1 ))
        fi
    fi
    while true; do
        as_app php -d memory_limit=256M artisan queue:work --queue="$queues" --sleep=1 --timeout="$timeout" \
            --memory=256 --max-time=3600 --no-interaction || true
        sleep 5
    done
}

run_schedule() {
    while true; do
        sleep "$((60 - $(date +%s) % 60))"
        as_app php -d memory_limit=64M artisan schedule:run --no-interaction || true
    done
}

if [[ "${RUN_REVERB:-true}" == true ]]; then
    run_reverb &
fi
run_queue &
run_schedule &
exec "$@"
