#!/usr/bin/env bash
# Démarrage de l'image d'essai : configuration et base dans /data (conservées entre deux lancements).
set -euo pipefail
cd /app

if [ ! -f /data/.env ]; then
    echo "Premier lancement : préparation de la base…"
    cp .env.example /data/.env
    sed -i -E \
        -e 's|^APP_ENV=.*|APP_ENV=local|' \
        -e 's|^APP_DEBUG=.*|APP_DEBUG=false|' \
        -e "s|^APP_URL=.*|APP_URL=${APP_URL:-http://localhost:8000}|" \
        -e 's|^DB_CONNECTION=.*|DB_CONNECTION=sqlite|' \
        -e 's|^#? *DB_DATABASE=.*|DB_DATABASE=/data/aci.sqlite|' \
        /data/.env
    touch /data/aci.sqlite
fi
ln -sf /data/.env .env

grep -q '^APP_KEY=base64' .env || php artisan key:generate --force
php artisan migrate --force
php artisan db:seed --force
if [ "${DEMO:-1}" = 1 ] && [ ! -f /data/.demo ]; then
    php artisan db:seed --class=DemoSeeder --force
    touch /data/.demo
fi
php artisan optimize >/dev/null

cat <<MSG

  ACI est prêt : ${APP_URL:-http://localhost:8000}
  Comptes de démonstration (mot de passe « password ») :
    admin@aci.test · accountant@aci.test · sales@aci.test · viewer@aci.test

MSG
export PHP_CLI_SERVER_WORKERS=4
exec php artisan serve --host=0.0.0.0 --port=8000 --no-reload
