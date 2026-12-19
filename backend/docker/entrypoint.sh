#!/bin/sh
# Schoolchoice backend entrypoint.
#
# Runs as root (when the platform allows) only to fix ownership of the
# mounted storage volume, then drops privileges: supervisord starts
# nginx/php-fpm as www-data, and any command override (queue worker,
# scheduler, one-off artisan) is exec'd as www-data via su-exec.
#
# Environment switches:
#   PORT             HTTP port nginx listens on (Render injects this).
#   RUN_MIGRATIONS   "true" runs `php artisan migrate --force` before the
#                    main process starts. Enable on exactly ONE web
#                    instance (compose backend), or leave false and use
#                    the platform pre-deploy command (Render). It is
#                    IGNORED for worker/scheduler/one-off commands so a
#                    stray env copy can never make them race migrations.
#   RUN_STORAGE_LINK "true"/"false" forces the public/storage symlink
#                    check. Default: only the web role (supervisord).
#                    Worker/scheduler never need the symlink.
#
# The public/storage symlink is created at IMAGE BUILD time
# (backend/Dockerfile: ln -s /var/www/html/storage/app/public
# public/storage) because public/ is root-owned/read-only at runtime:
# running `artisan storage:link` as www-data there fails with a
# permission error and previously crash-looped every role. The runtime
# check below is therefore idempotent and non-fatal: an existing link
# is left untouched, a missing link is recreated only if public/ is
# writable, and failure degrades public images, never the API.
set -eu

cd /var/www/html
export PORT="${PORT:-8080}"
export LOG_LEVEL="${LOG_LEVEL:-warning}"

is_web_role() {
    [ "${1:-}" = "supervisord" ]
}

mkdir -p \
    storage/app/public \
    storage/app/private \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs \
    bootstrap/cache

if [ "$(id -u)" = "0" ]; then
    # A freshly mounted named volume / Render disk may be root-owned.
    # Deliberately NOT public/: app code stays root-owned/read-only.
    # Recursive chown on every boot is slow on a large storage
    # volume, so only do it when ownership is actually wrong:
    # marker file present AND the top-level dirs already owned by
    # www-data means a previous boot fixed the tree.
    need_chown=false
    if [ ! -f storage/.ownership-ok ]; then
        need_chown=true
    else
        for dir in storage storage/app storage/app/private bootstrap/cache; do
            if [ "$(stat -c %U "$dir" 2>/dev/null || echo unknown)" != "www-data" ]; then
                need_chown=true
            fi
        done
    fi
    if [ "$need_chown" = "true" ]; then
        chown -R www-data:www-data storage bootstrap/cache
        touch storage/.ownership-ok
        chown www-data:www-data storage/.ownership-ok
    fi
fi

# Render the nginx server block for the runtime port (web role only;
# worker/scheduler have no HTTP listener and must not depend on it).
if is_web_role "${1:-}"; then
    mkdir -p /etc/nginx/http.d
    # shellcheck disable=SC2016 # literal ${PORT} is envsubst's input
    envsubst '${PORT}' \
        < /etc/nginx/templates/default.conf.template \
        > /etc/nginx/http.d/default.conf
fi

# Fail fast on a misconfigured production container instead of serving
# 500s or leaking stack traces. APP_KEY must come from the platform
# secret store, never the image.
if [ "${APP_ENV:-production}" = "production" ]; then
    if [ -z "${APP_KEY:-}" ]; then
        echo "FATAL: APP_KEY is not set. Generate one with 'php artisan key:generate --show' and set it as a platform secret." >&2
        exit 1
    fi
    # Hard fail, not a warning: APP_DEBUG=true in production exposes
    # stack traces and environment values to anyone who can trigger
    # an error. Accept Laravel's truthy spellings.
    case "$(printf '%s' "${APP_DEBUG:-false}" | tr '[:upper:]' '[:lower:]')" in
        true|1|yes|on|"(true)")
            echo "FATAL: APP_DEBUG is enabled with APP_ENV=production. Set APP_DEBUG=false (debug output leaks stack traces and env values)." >&2
            exit 1
            ;;
    esac
fi

run_as_app() {
    if [ "$(id -u)" = "0" ]; then
        su-exec www-data "$@"
    else
        "$@"
    fi
}

# Public images are served through public/storage -> storage/app/public
# (build-time symlink, see header). Private documents live in
# storage/app/private, outside the symlink target, and are never
# web-served; nginx also 404s /storage/private/*.
storage_link="${RUN_STORAGE_LINK:-}"
if [ -z "$storage_link" ]; then
    if is_web_role "${1:-}"; then
        storage_link=true
    else
        storage_link=false
    fi
fi
if [ "$storage_link" = "true" ]; then
    if [ -L public/storage ] || [ -e public/storage ]; then
        : # Link (or a deliberate replacement) already exists: idempotent no-op.
    elif [ -w public ]; then
        # Missing link and we can write: recreate directly, no artisan
        # boot needed. Non-fatal on failure (see header).
        if ! ln -s /var/www/html/storage/app/public public/storage; then
            echo "WARNING: could not create public/storage symlink; public images will 404 until it is restored." >&2
        fi
    else
        echo "WARNING: public/storage symlink is missing and public/ is not writable by $(id -un); public images will 404. Rebuild the image (the symlink is created at build time)." >&2
    fi
fi

if [ "${RUN_MIGRATIONS:-false}" = "true" ]; then
    if is_web_role "${1:-}"; then
        echo "RUN_MIGRATIONS=true: running database migrations..."
        attempt=1
        until run_as_app php artisan migrate --force --no-interaction; do
            if [ "$attempt" -ge 10 ]; then
                echo "FATAL: migrations failed after ${attempt} attempts." >&2
                exit 1
            fi
            echo "Migration attempt ${attempt} failed (database not ready?); retrying in 3s..."
            attempt=$((attempt + 1))
            sleep 3
        done
    else
        echo "WARNING: RUN_MIGRATIONS=true ignored for non-web command '${1:-}'; only the web/migrator role runs migrations." >&2
    fi
fi

# Cache configuration in production so env changes require a restart
# (the normal container contract). Route/view caches only matter for web.
if [ "${APP_ENV:-production}" = "production" ]; then
    run_as_app php artisan config:cache --no-interaction
    if is_web_role "${1:-}"; then
        run_as_app php artisan route:cache --no-interaction
        run_as_app php artisan view:cache --no-interaction
    fi
fi

if is_web_role "${1:-}"; then
    # supervisord stays root as PID 1; its programs run as www-data.
    exec "$@"
fi

# Worker / scheduler / one-off command override.
if [ "$(id -u)" = "0" ]; then
    exec su-exec www-data "$@"
fi
exec "$@"
