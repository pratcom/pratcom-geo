#!/usr/bin/env bash
# Construit dist/pratcom-geo.zip (dossier pratcom-geo/, fichiers du plugin seulement)
# a attacher a la release GitHub vX.Y.Z. Usage : ./build-zip.sh
set -euo pipefail
cd "$(dirname "$0")"
VER=$(grep -m1 -E '^[ *]*Version:' pratcom-geo.php | sed -E 's/.*Version:[[:space:]]*//')
php -l pratcom-geo.php >/dev/null
TMP=$(mktemp -d)
mkdir -p "$TMP/pratcom-geo" dist
cp index.php pratcom-geo.php readme.txt LICENSE "$TMP/pratcom-geo/"
rm -f dist/pratcom-geo.zip
(cd "$TMP" && zip -qrX "$OLDPWD/dist/pratcom-geo.zip" pratcom-geo)
rm -rf "$TMP"
echo "dist/pratcom-geo.zip construit (version $VER)"
