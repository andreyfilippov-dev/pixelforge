#!/bin/sh
# Builds release/pixelforge-<timestamp>.zip: everything the site needs on a server without a shell (FTP hosting).
# Runs inside the pixelforge-app container (PHP + composer + zip) from the project root: `make release`
# (which builds the frontend first). The zip holds one folder, pixelforge/, with:
#   - the app code, production vendor/ (no dev packages), built assets (public/build)
#   - .env.prod (secrets!) and NO .env.local
#   - a fresh, migrated, empty database/database.sqlite
#   - empty storage/ and bootstrap/cache/ folders (writable)
#   - a root .htaccess that routes everything into public/ (Apache fallback if the document root can't be public/)
# Left out: tests, Docker files, node_modules, frontend sources, public/hot, logs, sessions, caches.
set -eu

ROOT=$(pwd)
WORK=/tmp/pixelforge-release
STAGE=$WORK/pixelforge
STAMP=$(date +%Y%m%d-%H%M%S)
ZIP=$ROOT/release/pixelforge-$STAMP.zip

[ -f .env.prod ] || { echo ".env.prod is missing (copy .env.prod.example and fill it in)" >&2; exit 1; }
[ -f public/build/manifest.json ] || { echo "public/build is missing: run 'make assets' first" >&2; exit 1; }
grep -q '^APP_KEY=base64:' .env.prod || { echo ".env.prod has no APP_KEY" >&2; exit 1; }
grep -q '^APP_DEBUG=false' .env.prod || { echo ".env.prod must have APP_DEBUG=false" >&2; exit 1; }

rm -rf "$WORK"
mkdir -p "$STAGE" "$ROOT/release"

echo "→ copying files"
tar -C "$ROOT" -cf - \
    --exclude='./.git' --exclude='./.idea' --exclude='./.vscode' --exclude='*.DS_Store' \
    --exclude='./.docker' --exclude='./.dockerignore' --exclude='./docker-sync.yml' \
    --exclude='./.editorconfig' --exclude='./.gitattributes' --exclude='./.gitignore' --exclude='./.npmrc' \
    --exclude='./.env.local' --exclude='./.env.local.example' --exclude='./.env.prod.example' --exclude='./.env' \
    --exclude='./.phpunit.result.cache' --exclude='./.phpunit.cache' --exclude='./phpunit.xml' --exclude='./tests' \
    --exclude='./Makefile' --exclude='./arguments.mk' --exclude='./arguments.mk.example' --exclude='./README.md' \
    --exclude='./node_modules' --exclude='./package.json' --exclude='./package-lock.json' --exclude='./vite.config.js' \
    --exclude='./resources/js' --exclude='./resources/css' \
    --exclude='./vendor' --exclude='./release' \
    --exclude='./public/hot' --exclude='./public/fonts-manifest.dev.json' --exclude='./public/storage' \
    --exclude='./bootstrap/cache/*.php' \
    --exclude='./database/*.sqlite' --exclude='./database/*.sqlite-*' \
    --exclude='./storage/inertia-devtools' --exclude='./storage/framework/testing' \
    --exclude='./storage/logs/*.log' \
    --exclude='./storage/framework/cache/*' --exclude='./storage/framework/sessions/*' \
    --exclude='./storage/framework/views/*' \
    --exclude='./storage/app/private/*' --exclude='./storage/app/public/*' \
    . | tar -C "$STAGE" -xf -

cd "$STAGE"
mkdir -p storage/logs storage/framework/cache storage/framework/sessions storage/framework/views \
    storage/app/private storage/app/public bootstrap/cache

echo "→ composer install --no-dev"
XDEBUG_MODE=off composer install --no-dev --optimize-autoloader --no-interaction --no-progress --quiet

echo "→ fresh database"
touch database/database.sqlite
XDEBUG_MODE=off php artisan migrate --force --no-interaction --quiet
# Make sure everything is in the main file (no -wal/-shm files beside it).
php -r '$d = new PDO("sqlite:database/database.sqlite"); $d->exec("PRAGMA wal_checkpoint(TRUNCATE)");'
rm -f database/database.sqlite-wal database/database.sqlite-shm
# Anything artisan wrote while building (logs, caches) must not ship.
rm -rf storage/logs/* storage/framework/cache/* storage/framework/sessions/* storage/framework/views/*

echo "→ root .htaccess (fallback when the document root is the project folder instead of public/)"
cat > .htaccess <<'HTACCESS'
# Only used if the domain's document root is this folder (the right setup is document root = public/).
# Sends every request into public/, so nothing outside it (.env.prod, database, code) can be downloaded.
# No automatic "add a slash" redirects for real folders here (storage/, app/, ...): Laravel answers 404 instead.
<IfModule mod_dir.c>
    DirectorySlash Off
</IfModule>
<IfModule mod_rewrite.c>
    RewriteEngine On
    # Drop a trailing slash here (public/.htaccess would otherwise redirect to /public/...).
    RewriteCond %{REQUEST_URI} (.+)/$
    RewriteRule ^ %1 [L,R=301]
    RewriteRule ^(.*)$ public/$1 [L]
</IfModule>
<IfModule !mod_rewrite.c>
    Require all denied
</IfModule>
HTACCESS

echo "→ permissions"
find . -type d -exec chmod 755 {} +
find . -type f -exec chmod 644 {} +
chmod 775 storage database bootstrap/cache
find storage -type d -exec chmod 775 {} +
chmod 664 database/database.sqlite

echo "→ zip"
cd "$WORK"
zip -qr -X "$ZIP" pixelforge
rm -rf "$WORK"

echo "✓ $(basename "$ZIP") ($(du -h "$ZIP" | cut -f1)) in release/ — contains .env.prod with secrets, don't share it"
