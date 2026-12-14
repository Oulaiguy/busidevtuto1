#!/usr/bin/env bash
# Mise à jour d'ACI vers la dernière version de la branche installée.
#
#   sudo -u aci /var/www/aci/deploy/deploy.sh
#
# Sauvegarde d'abord, met le site en maintenance (une minute environ), installe,
# met la base à jour, puis rouvre le site. En cas d'erreur, le site reste en maintenance :
# corrigez, relancez, ou restaurez la sauvegarde faite au début (deploy/restore.sh).
set -euo pipefail

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$APP_DIR"

echo "==> Sauvegarde avant mise à jour"
deploy/backup.sh

echo "==> Récupération de la nouvelle version"
BRANCH="$(git rev-parse --abbrev-ref HEAD)"
BEFORE="$(git rev-parse --short HEAD)"
git fetch --quiet origin "$BRANCH"
if [ "$(git rev-parse HEAD)" = "$(git rev-parse "origin/$BRANCH")" ] && [ "${FORCE:-0}" != 1 ]; then
    echo "Déjà à jour ($BEFORE). FORCE=1 pour réinstaller quand même."
    exit 0
fi

php artisan down --retry=60
git merge --ff-only --quiet "origin/$BRANCH"

echo "==> Dépendances et interface"
composer install --no-dev --optimize-autoloader --no-interaction --no-progress
npm ci --no-audit --no-fund --silent
npm run build >/dev/null

echo "==> Base de données"
php artisan migrate --force

echo "==> Caches"
php artisan optimize:clear >/dev/null
php artisan optimize >/dev/null

php artisan up
echo "Mise à jour terminée : $BEFORE → $(git rev-parse --short HEAD)."
echo "PHP garde l'ancien code en cache quelques secondes ; pour l'effacer tout de suite :"
echo "  sudo systemctl reload php8.3-fpm"
