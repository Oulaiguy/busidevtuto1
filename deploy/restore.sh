#!/usr/bin/env bash
# Restauration d'une sauvegarde d'ACI.
#
#   sudo -u aci deploy/restore.sh /var/backups/aci/aci-20270115-0230.sql.gz [--fichiers]
#
# La base actuelle est d'abord sauvegardée, puis remplacée par celle de l'archive.
# Avec --fichiers, les justificatifs (storage/app) sont aussi remplacés par ceux de la sauvegarde.
set -euo pipefail

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SQL="${1:?Indiquez le fichier aci-AAAAMMJJ-HHMM.sql.gz à restaurer}"
WITH_FILES="${2:-}"
[ -f "$SQL" ] || { echo "Fichier introuvable : $SQL" >&2; exit 1; }
gzip -t "$SQL"

env_value() { grep -E "^$1=" "$APP_DIR/.env" | tail -1 | cut -d= -f2- | sed -E 's/^"(.*)"$/\1/'; }
DB="$(env_value DB_DATABASE)"

echo "La base « $DB » va être remplacée par $(basename "$SQL")."
[ "$WITH_FILES" = --fichiers ] && echo "Les justificatifs seront aussi remplacés."
if [ "${CONFIRM:-}" != oui ]; then
    read -r -p "Tapez « oui » pour continuer : " answer
    [ "$answer" = oui ] || { echo "Annulé."; exit 1; }
fi

echo "Sauvegarde de l'état actuel…"
"$APP_DIR/deploy/backup.sh"

# En cas d'échec, le site reste en maintenance : rien n'est montré d'une base à moitié restaurée.
CNF="$(mktemp)"; trap 'rm -f "$CNF"' EXIT
cat > "$CNF" <<CNF
[client]
host=$(env_value DB_HOST)
port=$(env_value DB_PORT)
user=$(env_value DB_USERNAME)
password=$(env_value DB_PASSWORD)
CNF

php "$APP_DIR/artisan" down --retry=60
zcat "$SQL" | mysql --defaults-extra-file="$CNF" "$DB"

if [ "$WITH_FILES" = --fichiers ]; then
    FILES="${SQL%.sql.gz}-fichiers.tar.gz"
    [ -f "$FILES" ] || { echo "Archive des fichiers introuvable : $FILES" >&2; exit 1; }
    tmp="$(mktemp -d)"
    tar -xzf "$FILES" -C "$tmp" storage/app
    rsync -a --delete "$tmp/storage/app/" "$APP_DIR/storage/app/"
    rm -rf "$tmp"
fi

php "$APP_DIR/artisan" migrate --force
php "$APP_DIR/artisan" optimize:clear >/dev/null
php "$APP_DIR/artisan" optimize >/dev/null
php "$APP_DIR/artisan" up
echo "Restauration terminée."
