#!/usr/bin/env bash
# Builds motored-core.zip containing ONLY runtime files.
# Usage: bin/build-zip.sh [output-dir]   (default: ./build)
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
OUT="${1:-$ROOT/build}"
SLUG="motored-core"
STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT

# Archiver: Info-ZIP `zip` when present, else Python's zipfile (Git Bash on Windows ships no `zip`).
PY=""
for cand in python3 python py; do
  if command -v "$cand" >/dev/null 2>&1 && "$cand" -c 'import zipfile' >/dev/null 2>&1; then PY="$cand"; break; fi
done
command -v zip >/dev/null 2>&1 || [ -n "$PY" ] || { echo "error: 'zip' or Python 3 is required" >&2; exit 1; }

# Zips directory $2 (inside $1) into $3; lists entries for the guard below.
make_zip() {
  if command -v zip >/dev/null 2>&1; then
    ( cd "$1" && zip -rq "$3" "$2" )
  else
    ( cd "$1" && "$PY" -I -c '
import os, sys, zipfile
src, dest = sys.argv[1], sys.argv[2]
with zipfile.ZipFile(dest, "w", zipfile.ZIP_DEFLATED) as z:
    for base, dirs, files in os.walk(src):
        dirs.sort()
        for name in sorted(files):
            path = os.path.join(base, name)
            z.write(path, path.replace(os.sep, "/"))
' "$2" "$3" )
  fi
}

list_zip() {
  if command -v unzip >/dev/null 2>&1; then
    unzip -Z1 "$1"
  else
    "$PY" -I -c 'import sys, zipfile; print("\n".join(zipfile.ZipFile(sys.argv[1]).namelist()))' "$1"
  fi
}

# Runtime allow-list: anything not listed here never ships.
RUNTIME=(
  "motored-core.php"
  "uninstall.php"
  "readme.txt"
  "LICENSE"
  "src"
  "templates"
  "assets"
  "languages"
)

mkdir -p "$STAGE/$SLUG" "$OUT"
for item in "${RUNTIME[@]}"; do
  if [ -e "$ROOT/$item" ]; then
    cp -R "$ROOT/$item" "$STAGE/$SLUG/$item"
  fi
done

# Strip placeholders and dev-only leftovers from the shipped tree.
find "$STAGE/$SLUG" \( -name '.gitkeep' -o -name '*.md' -o -name '*.po~' -o -name '*.pot~' \) -type f -delete

OUT="$(cd "$OUT" && pwd)"
rm -f "$OUT/$SLUG.zip"
make_zip "$STAGE" "$SLUG" "$OUT/$SLUG.zip"
# Guard: third-party reference copies and dev folders must never ship.
if list_zip "$OUT/$SLUG.zip" | grep -E "/(reference|tests|docs|vendor|\.claude)/" >/dev/null; then
  echo "error: dev-only folders found in the zip" >&2
  exit 1
fi
echo "Built $OUT/$SLUG.zip ($(list_zip "$OUT/$SLUG.zip" | grep -vc '/$') files)"
