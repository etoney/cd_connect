#!/bin/sh
# Build an installable plugin zip: dist/cd-connect-<version>.zip
set -e
cd "$(dirname "$0")/.."
VERSION=$(sed -n 's/^ \* Version: *//p' cd-connect/cd-connect.php)
mkdir -p dist
rm -f "dist/cd-connect-$VERSION.zip"
zip -qr "dist/cd-connect-$VERSION.zip" cd-connect -x '*.DS_Store'
echo "dist/cd-connect-$VERSION.zip"
