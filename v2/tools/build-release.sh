#!/bin/sh
# Construit le paquet de release : v2/release/postvisadmin-<version>.tar.gz
# Contenu : backend sans dépendances de dev (vendor optimisé), frontend compilé (dist), sql/, tools/, deploy/.
# Jamais inclus : .env, tests, node_modules, dumps (vmail.sql, amavisd.sql), anon-out/.
#
# Prérequis sur la machine de build : php (>= 8.1) + composer, node + npm.
# SKIP_FRONTEND=1 réutilise frontend/dist déjà construit (machine sans node).
set -eu

root=$(cd "$(dirname "$0")/.." && pwd)
version=$(git -C "$root" describe --always --dirty 2>/dev/null || date +%Y%m%d%H%M)
out="$root/release"
stage=$(mktemp -d)
trap 'rm -rf "$stage"' EXIT
pkg="$stage/postvisadmin"

if [ "${SKIP_FRONTEND:-0}" != 1 ]; then
    (cd "$root/frontend" && npm ci && npm run build)
fi
[ -f "$root/frontend/dist/index.html" ] || { echo "frontend/dist absent : lancer sans SKIP_FRONTEND" >&2; exit 1; }

mkdir -p "$pkg/backend" "$pkg/frontend"
cp -R "$root/backend/public" "$root/backend/src" "$root/backend/composer.json" "$root/backend/composer.lock" "$root/backend/.env.example" "$pkg/backend/"
(cd "$pkg/backend" && composer install --no-dev --optimize-autoloader --no-interaction --quiet)
cp -R "$root/frontend/dist" "$pkg/frontend/dist"
cp -R "$root/sql" "$root/tools" "$root/deploy" "$root/docs" "$root/README.md" "$pkg/"
rm -f "$pkg/tools/anonymize.sh" "$pkg/tools/anonymize.sql"   # outil de développement, pas pour le serveur
echo "$version" > "$pkg/VERSION"

mkdir -p "$out"
tar -czf "$out/postvisadmin-$version.tar.gz" -C "$stage" postvisadmin
echo "$out/postvisadmin-$version.tar.gz"
