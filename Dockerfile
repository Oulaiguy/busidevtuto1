# ACI — image d'essai (un seul conteneur, base SQLite, données de démonstration).
# Pour la production, utiliser deploy/install.sh (voir docs/production.md).

# 1. Interface (CSS/JS). Déjà construite dans le dossier ? Elle est reprise telle quelle.
FROM node:22-bookworm-slim AS assets
WORKDIR /app
COPY . .
RUN if [ ! -f public/build/manifest.json ]; then npm ci --no-audit --no-fund && npm run build; fi

# 2. Application
FROM ubuntu:24.04
ENV DEBIAN_FRONTEND=noninteractive TZ=Africa/Abidjan
RUN apt-get update -q && apt-get install -y -q --no-install-recommends \
        php8.3-cli php8.3-sqlite3 php8.3-mysql php8.3-mbstring php8.3-xml php8.3-curl php8.3-zip \
        php8.3-gd php8.3-intl php8.3-bcmath composer unzip git ca-certificates tzdata \
    && rm -rf /var/lib/apt/lists/*
COPY deploy/php.ini /etc/php/8.3/cli/conf.d/99-aci.ini

WORKDIR /app
COPY . .
COPY --from=assets /app/public/build public/build
RUN composer install --no-dev --optimize-autoloader --no-interaction --no-progress \
    && rm -f .env database/*.sqlite \
    && chmod +x docker/entrypoint.sh

VOLUME /data
EXPOSE 8000
ENTRYPOINT ["docker/entrypoint.sh"]
