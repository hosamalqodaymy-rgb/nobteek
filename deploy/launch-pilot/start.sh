#!/usr/bin/env bash
set -euo pipefail

if [[ ! "${RENDER_EXTERNAL_URL:-}" =~ ^https://[a-z0-9-]+\.onrender\.com$ ]]; then
    echo 'The launch pilot requires its managed HTTPS URL.' >&2
    exit 1
fi
if [[ ! "${DB_URL:-}" =~ ^postgres(ql)?://[^/?#]+/nobteek_launch_pilot$ ]]; then
    echo 'The launch pilot requires its dedicated PostgreSQL database.' >&2
    exit 1
fi
if [[ ! "${NOBTEEK_LAUNCH_KEY_MATERIAL:-}" =~ ^[A-Za-z0-9+/]{43}=$ ]]; then
    echo 'The launch pilot requires its own 32-byte Laravel key.' >&2
    exit 1
fi

export PORT="${PORT:-10000}"
[[ "$PORT" =~ ^[0-9]{4,5}$ ]] && ((10#$PORT <= 65535))
export APP_ENV=production APP_DEBUG=false APP_URL="$RENDER_EXTERNAL_URL"
export APP_KEY="base64:$NOBTEEK_LAUNCH_KEY_MATERIAL"
export DB_CONNECTION=pgsql DB_DATABASE=nobteek_launch_pilot
export SESSION_DRIVER=database SESSION_SECURE_COOKIE=true SESSION_ENCRYPT=true
export CACHE_STORE=file QUEUE_CONNECTION=sync MAIL_MAILER=array
export LOG_CHANNEL=stderr LOG_LEVEL=error
export NOBTEEK_DEMO_SEED=false NOBTEEK_PUBLIC_DIRECTORY=true NOBTEEK_PUBLIC_INTAKE=false
unset NOBTEEK_QA_ENTRY_CODE NOBTEEK_CONNECTED_PREVIEW_ORIGIN

runuser -u www-data -- php artisan migrate --force --no-interaction

sed -i "s/^Listen 80$/Listen $PORT/" /etc/apache2/ports.conf
sed -i "s/__PORT__/$PORT/" /etc/apache2/sites-available/000-default.conf
apache2ctl -t
exec apache2-foreground
