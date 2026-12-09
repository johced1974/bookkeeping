#!/usr/bin/env bash
# Builds dist/bookkeeping.zip: upload and unzip into <webroot>/bookkeeping on one.com.
# config.php is NOT included; create it on the server from config.example.php.
set -euo pipefail
cd "$(dirname "$0")/.."
OUT=dist/bookkeeping
rm -rf dist && mkdir -p "$OUT"
composer install --no-dev --optimize-autoloader --no-interaction --quiet
cp -R index.php routes.php bootstrap.php .htaccess config.example.php composer.json composer.lock \
      assets src views lang data database bin vendor "$OUT"/
mkdir -p "$OUT/storage/attachments" "$OUT/storage/logs" "$OUT/storage/cache"
for d in storage vendor src views lang data database bin; do printf "Require all denied\n" > "$OUT/$d/.htaccess"; done
rm -f "$OUT/bin/build.sh"
(cd dist && zip -qr bookkeeping.zip bookkeeping)
composer install --no-interaction --quiet
echo "Built dist/bookkeeping.zip"
