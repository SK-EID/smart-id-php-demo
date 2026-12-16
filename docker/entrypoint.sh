#!/bin/sh
set -e

if [ -z "${APP_SECRET:-}" ]; then
    APP_SECRET="$(php -r 'echo bin2hex(random_bytes(16));')"
    export APP_SECRET
fi

php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration

echo "Smart-ID PHP demo is listening on port 8000"

exec php -S 0.0.0.0:8000 -t public
