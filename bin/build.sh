#!/usr/bin/env bash
#
# Builds dist/brain-alt-text/ and dist/brain-alt-text-<version>.zip.
# Files listed in .distignore are left out. The plugin has no runtime dependencies.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DIST="$ROOT/dist"
TARGET="$DIST/brain-alt-text"
VERSION="$(sed -n 's/^ \* Version:[[:space:]]*//p' "$ROOT/brain-alt-text.php" | tr -d '[:space:]')"

rm -rf "$TARGET" "$DIST/brain-alt-text-$VERSION.zip"
mkdir -p "$TARGET"
rsync -a --exclude-from="$ROOT/.distignore" "$ROOT/" "$TARGET/"
# Same files in the same order with the same date: the same commit always gives the same ZIP.
STAMP="$(TZ=UTC0 git -C "$ROOT" log -1 --date=format-local:%Y%m%d%H%M.%S --format=%cd)"
find "$TARGET" -type d -exec chmod 755 {} +
find "$TARGET" -type f -exec chmod 644 {} +
find "$TARGET" -exec env TZ=UTC0 touch -t "$STAMP" {} +
(cd "$DIST" && find brain-alt-text -type f | LC_ALL=C sort | TZ=UTC0 zip -qX "brain-alt-text-$VERSION.zip" -@)

echo "Built $DIST/brain-alt-text-$VERSION.zip"
shasum -a 256 "$DIST/brain-alt-text-$VERSION.zip"
