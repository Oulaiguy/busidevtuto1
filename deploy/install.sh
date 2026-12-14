#!/usr/bin/env bash
# Installation d'ACI sur un serveur Ubuntu 24.04 neuf (à lancer en root, une seule fois).
#
#   DOMAIN=aci.mon-entreprise.com EMAIL=admin@mon-entreprise.com \
#   REPO=git@github.com:oulaiguy/busidevtuto1.git BRANCH=main \
#   bash deploy/install.sh
#
# Variables :
#   DOMAIN   nom de domaine du site (obligatoire), déjà pointé vers ce serveur
#   EMAIL    adresse pour le certificat HTTPS (Let's Encrypt) et ses alertes d'expiration
#   REPO     dépôt Git à installer ; ou SOURCE_DIR=/chemin pour copier un dossier local
#   BRANCH   branche à installer (défaut : main)
#   HTTPS    1 (défaut) : certificat Let's Encrypt ; 0 : HTTP seul (essai uniquement)
#   FIREWALL 1 (défaut) : pare-feu ufw (SSH, HTTP, HTTPS) ; 0 : ne pas toucher
#
# Le script peut être relancé : il ne refait que ce qui manque.
set -euo pipefail

DOMAIN="${DOMAIN:?Indiquez DOMAIN=nom.de.domaine}"
EMAIL="${EMAIL:-}"
BRANCH="${BRANCH:-main}"
HTTPS="${HTTPS:-1}"
FIREWALL="${FIREWALL:-1}"
APP_DIR="${APP_DIR:-/var/www/aci}"
APP_USER="aci"
BACKUP_DIR="/var/backups/aci"
NODE_VERSION="22.12.0"
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

step() { printf '\n\033[1;34m==> %s\033[0m\n' "$*"; }
svc() { # systemd si présent, sinon « service » (conteneurs)
    if [ -d /run/systemd/system ]; then systemctl "$2" "$1"; else service "$1" "$2"; fi
}
[ "$(id -u)" = 0 ] || { echo "Lancez ce script en root (sudo)." >&2; exit 1; }
[ "$HTTPS" = 0 ] || [ -n "$EMAIL" ] || { echo "Indiquez EMAIL=… pour le certificat HTTPS." >&2; exit 1; }
[ -n "${REPO:-}${SOURCE_DIR:-}" ] || { echo "Indiquez REPO=… (dépôt Git) ou SOURCE_DIR=… (dossier local)." >&2; exit 1; }

step "Paquets système"
export DEBIAN_FRONTEND=noninteractive
apt-get update -q
apt-get install -y -q nginx mysql-server-8.0 cron sudo git unzip curl rsync openssl xz-utils ca-certificates \
    php8.3-fpm php8.3-cli php8.3-mysql php8.3-mbstring php8.3-xml php8.3-curl php8.3-zip \
    php8.3-gd php8.3-intl php8.3-bcmath php8.3-sqlite3 composer
[ "$HTTPS" = 0 ] || apt-get install -y -q certbot python3-certbot-nginx
[ "$FIREWALL" = 0 ] || apt-get install -y -q ufw

# Node.js (construction de l'interface) : la version d'Ubuntu est trop ancienne pour Vite.
if ! node --version 2>/dev/null | grep -q "^v22"; then
    step "Node.js $NODE_VERSION"
    curl -fsSL "https://nodejs.org/dist/v$NODE_VERSION/node-v$NODE_VERSION-linux-x64.tar.xz" | tar -xJ -C /usr/local --strip-components=1
fi

step "Réglages PHP (envois jusqu'à 20 Mo, OPcache)"
cp "$HERE/php.ini" /etc/php/8.3/fpm/conf.d/99-aci.ini
cp "$HERE/php.ini" /etc/php/8.3/cli/conf.d/99-aci.ini

step "Services"
for s in mysql php8.3-fpm nginx cron; do svc "$s" start || true; done

step "Utilisateur système « $APP_USER »"
id "$APP_USER" >/dev/null 2>&1 || useradd --system --create-home --shell /bin/bash --groups www-data "$APP_USER"

step "Code de l'application dans $APP_DIR"
if [ ! -d "$APP_DIR" ]; then
    if [ -n "${SOURCE_DIR:-}" ]; then
        mkdir -p "$APP_DIR"
        rsync -a --exclude vendor --exclude node_modules --exclude .env --exclude 'storage/logs/*' \
            --exclude 'database/*.sqlite' --exclude public/build "$SOURCE_DIR"/ "$APP_DIR"/
    else
        git clone --branch "$BRANCH" "$REPO" "$APP_DIR"
    fi
fi
chown -R "$APP_USER":www-data "$APP_DIR"

step "Base de données MySQL"
ENV_FILE="$APP_DIR/.env"
if [ ! -f "$ENV_FILE" ]; then
    DB_PASSWORD="$(openssl rand -base64 24 | tr -d '/+=' | cut -c1-24)"
    mysql -uroot <<SQL
CREATE DATABASE IF NOT EXISTS aci CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'aci'@'localhost' IDENTIFIED BY '$DB_PASSWORD';
ALTER USER 'aci'@'localhost' IDENTIFIED BY '$DB_PASSWORD';
GRANT ALL PRIVILEGES ON aci.* TO 'aci'@'localhost';
FLUSH PRIVILEGES;
SQL

    step "Fichier de configuration .env"
    SCHEME=https; [ "$HTTPS" = 1 ] || SCHEME=http
    SECURE=true; [ "$HTTPS" = 1 ] || SECURE=false
    cp "$APP_DIR/.env.example" "$ENV_FILE"
    set_env() { # set_env CLÉ valeur : remplace ou ajoute la ligne
        if grep -qE "^#? *$1=" "$ENV_FILE"; then sed -i -E "s|^#? *$1=.*|$1=$2|" "$ENV_FILE"; else echo "$1=$2" >> "$ENV_FILE"; fi
    }
    set_env APP_ENV production
    set_env APP_DEBUG false
    set_env APP_URL "$SCHEME://$DOMAIN"
    set_env LOG_STACK daily
    set_env LOG_LEVEL warning
    set_env DB_CONNECTION mysql
    set_env DB_HOST 127.0.0.1
    set_env DB_PORT 3306
    set_env DB_DATABASE aci
    set_env DB_USERNAME aci
    set_env DB_PASSWORD "$DB_PASSWORD"
    set_env SESSION_ENCRYPT true
    set_env SESSION_SECURE_COOKIE "$SECURE"
    set_env ACI_BACKUP_DIR "$BACKUP_DIR"
    chown "$APP_USER":www-data "$ENV_FILE"
    chmod 640 "$ENV_FILE"
fi

step "Dépendances PHP et construction de l'interface"
cd "$APP_DIR"
# Les réglages de proxy et de certificats éventuels du serveur sont conservés.
as_app() { sudo -u "$APP_USER" -H --preserve-env=HTTPS_PROXY,HTTP_PROXY,https_proxy,http_proxy,NO_PROXY,SSL_CERT_FILE,NODE_EXTRA_CA_CERTS,CURL_CA_BUNDLE,GIT_SSL_CAINFO "$@"; }
as_app composer install --no-dev --optimize-autoloader --no-interaction --no-progress
grep -q "^APP_KEY=base64" "$ENV_FILE" || as_app php artisan key:generate --force
as_app npm ci --no-audit --no-fund
as_app npm run build

step "Tables et données de départ (rôles, catégories, niveaux de prix)"
as_app php artisan migrate --force
as_app php artisan db:seed --force

step "Droits d'écriture et mise en cache"
chown -R "$APP_USER":www-data storage bootstrap/cache
chmod -R ug+rwX storage bootstrap/cache
find storage bootstrap/cache -type d -exec chmod g+s {} +
as_app php artisan optimize

step "Serveur web (nginx)"
sed -e "s|__DOMAIN__|$DOMAIN|g" -e "s|__APP_DIR__|$APP_DIR|g" "$HERE/nginx.conf" > /etc/nginx/sites-available/aci
# Serveur sans IPv6 : on n'écoute qu'en IPv4.
[ -f /proc/net/if_inet6 ] || sed -i '/listen \[::\]/d' /etc/nginx/sites-available/aci
ln -sf /etc/nginx/sites-available/aci /etc/nginx/sites-enabled/aci
rm -f /etc/nginx/sites-enabled/default
nginx -t
svc php8.3-fpm restart
svc nginx restart

if [ "$HTTPS" = 1 ]; then
    step "Certificat HTTPS (Let's Encrypt) pour $DOMAIN"
    certbot --nginx --non-interactive --agree-tos --redirect -m "$EMAIL" -d "$DOMAIN"
fi

step "Sauvegardes quotidiennes et tâches planifiées"
mkdir -p "$BACKUP_DIR"
chown "$APP_USER":"$APP_USER" "$BACKUP_DIR"
chmod 750 "$BACKUP_DIR"
cat > /etc/cron.d/aci <<CRON
# ACI : tâches planifiées de Laravel, sauvegarde chaque nuit à 2 h 30.
* * * * * $APP_USER cd $APP_DIR && php artisan schedule:run >> /dev/null 2>&1
30 2 * * * $APP_USER $APP_DIR/deploy/backup.sh >> $APP_DIR/storage/logs/backup.log 2>&1
CRON
chmod 644 /etc/cron.d/aci
as_app "$APP_DIR/deploy/backup.sh"

if [ "$FIREWALL" = 1 ]; then
    step "Pare-feu : SSH, HTTP et HTTPS seulement"
    ufw allow OpenSSH
    ufw allow 'Nginx Full'
    ufw --force enable
fi

step "Vérification"
as_app php artisan aci:verifier || true

cat <<DONE

ACI est installé : $( [ "$HTTPS" = 1 ] && echo https || echo http )://$DOMAIN

Étapes suivantes :
  1. Ouvrez le site : l'écran « Première installation » crée le compte administrateur.
  2. Pour l'assistant, ajoutez ANTHROPIC_API_KEY=… dans $ENV_FILE,
     puis : sudo -u $APP_USER php $APP_DIR/artisan config:cache
  3. Copiez les sauvegardes hors du serveur (voir docs/production.md).
DONE
