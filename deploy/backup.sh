#!/usr/bin/env bash
# Sauvegarde d'ACI : base MySQL + fichiers joints (justificatifs) + configuration (.env).
# Lancée chaque nuit par /etc/cron.d/aci ; peut être lancée à la main à tout moment.
#
# Conservation : 14 sauvegardes quotidiennes, puis celle du 1er de chaque mois pendant 12 mois.
# Copie hors du serveur : si BACKUP_REMOTE est défini dans .env (ex. « gdrive:aci »),
# les fichiers sont copiés avec rclone (à installer et configurer : voir docs/production.md).
set -euo pipefail

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
env_value() { grep -E "^$1=" "$APP_DIR/.env" | tail -1 | cut -d= -f2- | sed -E 's/^"(.*)"$/\1/'; }

BACKUP_DIR="$(env_value ACI_BACKUP_DIR)"; BACKUP_DIR="${BACKUP_DIR:-/var/backups/aci}"
REMOTE="$(env_value BACKUP_REMOTE || true)"
STAMP="$(date +%Y%m%d-%H%M)"
umask 077
mkdir -p "$BACKUP_DIR"

# Identifiants passés par un fichier temporaire : jamais sur la ligne de commande.
CNF="$(mktemp)"; trap 'rm -f "$CNF"' EXIT
cat > "$CNF" <<CNF
[client]
host=$(env_value DB_HOST)
port=$(env_value DB_PORT)
user=$(env_value DB_USERNAME)
password=$(env_value DB_PASSWORD)
CNF

SQL="$BACKUP_DIR/aci-$STAMP.sql.gz"
FILES="$BACKUP_DIR/aci-$STAMP-fichiers.tar.gz"

mysqldump --defaults-extra-file="$CNF" --single-transaction --routines --triggers --no-tablespaces \
    "$(env_value DB_DATABASE)" | gzip -9 > "$SQL.tmp"
mv "$SQL.tmp" "$SQL"
tar -czf "$FILES" -C "$APP_DIR" .env storage/app

# Contrôle : l'archive SQL se relit et se termine normalement.
gzip -t "$SQL"
zcat "$SQL" | tail -1 | grep -q "Dump completed" || { echo "Sauvegarde SQL incomplète : $SQL" >&2; exit 1; }

# Rotation : on garde les 14 plus récentes, plus le premier jour de chaque mois sur 12 mois.
ls -1t "$BACKUP_DIR"/aci-*.sql.gz | tail -n +15 | while read -r f; do
    day="$(basename "$f" | cut -c11-12)"
    if [ "$day" != 01 ] || [ "$(find "$f" -mtime +366)" ]; then
        rm -f "$f" "${f%.sql.gz}-fichiers.tar.gz"
    fi
done

if [ -n "$REMOTE" ]; then
    rclone copy "$BACKUP_DIR" "$REMOTE" --include "aci-$STAMP*"
fi

echo "$(date '+%d/%m/%Y %H:%M') sauvegarde OK : $(basename "$SQL") ($(du -h "$SQL" | cut -f1)), $(basename "$FILES") ($(du -h "$FILES" | cut -f1))"
