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
(cd "$DIST" && zip -qr "brain-alt-text-$VERSION.zip" brain-alt-text)

echo "Built $DIST/brain-alt-text-$VERSION.zip"
