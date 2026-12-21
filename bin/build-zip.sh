#!/usr/bin/env bash
# Builds motored-core.zip containing ONLY runtime files, and the zip of the paired store theme
# (engine + skin ship together; see AGENTS.md "Paired package").
# Usage: bin/build-zip.sh [output-dir]   (default: ./build)
# Env:   MOTORED_THEME_DIR=/path/to/theme  (default: ../../themes/flatsome, else ../../themes/motored-theme)
#        MOTORED_SKIP_THEME=1               (plugin zip only)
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
    # Python on Windows prints CRLF: strip it so exact-line matches (grep -x) work.
    "$PY" -I -c 'import sys, zipfile; print("\n".join(zipfile.ZipFile(sys.argv[1]).namelist()))' "$1" | tr -d '\r'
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

# Build-time minification of the STAGED copies only (the source tree stays readable).
# CSS: conservative in-repo minifier. JS: esbuild only when already installed (nothing is downloaded).
if command -v php >/dev/null 2>&1; then
  find "$STAGE/$SLUG/assets" -name '*.css' -type f -print0 | xargs -0 -r php "$ROOT/bin/minify-css.php" >/dev/null
else
  echo "notice: php not found; shipping CSS unminified" >&2
fi
ESBUILD=""
if command -v esbuild >/dev/null 2>&1; then ESBUILD="esbuild"
elif [ -x "$ROOT/node_modules/.bin/esbuild" ]; then ESBUILD="$ROOT/node_modules/.bin/esbuild"
elif [ -x "$ROOT/node_modules/.bin/esbuild.cmd" ]; then ESBUILD="$ROOT/node_modules/.bin/esbuild.cmd"; fi
if [ -n "$ESBUILD" ]; then
  while IFS= read -r -d '' js; do
    "$ESBUILD" "$js" --minify --target=es2017 --legal-comments=inline --allow-overwrite --outfile="$js" --log-level=warning
  done < <(find "$STAGE/$SLUG/assets" -name '*.js' -type f -print0)
else
  echo "notice: esbuild not installed; shipping JS unminified" >&2
fi

OUT="$(cd "$OUT" && pwd)"
rm -f "$OUT/$SLUG.zip"
make_zip "$STAGE" "$SLUG" "$OUT/$SLUG.zip"
# Guard: third-party reference copies and dev folders must never ship.
if list_zip "$OUT/$SLUG.zip" | grep -E "/(reference|tests|docs|vendor|\.claude|graphify-out)/" >/dev/null; then
  echo "error: dev-only folders found in the zip" >&2
  exit 1
fi
echo "Built $OUT/$SLUG.zip ($(list_zip "$OUT/$SLUG.zip" | grep -vc '/$') files)"

# Store admin policy: a must-use plugin cannot live inside the plugin zip (WordPress loads it only from
# wp-content/mu-plugins/). It is emitted next to the zip as a standalone file: upload it ONCE to
# wp-content/mu-plugins/. Later releases only need the zip while the policy itself does not change.
MU_SRC="$ROOT/bin/mu-plugins/motored-admin-experience.php"
if [ -f "$MU_SRC" ]; then
  if command -v php >/dev/null 2>&1 && ! php -l "$MU_SRC" >/dev/null; then
    echo "error: $MU_SRC has a syntax error" >&2
    exit 1
  fi
  cp "$MU_SRC" "$OUT/motored-admin-experience.php"
  echo "Built $OUT/motored-admin-experience.php (upload once to wp-content/mu-plugins/)"
fi

# ---------------------------------------------------------------------------------------------
# Paired theme. The zip keeps the theme's folder name (its slug), so uploading it in
# Appearance > Themes > Add New replaces the installed copy instead of creating a second theme.
[ "${MOTORED_SKIP_THEME:-0}" = "1" ] && exit 0

THEME_DIR="${MOTORED_THEME_DIR:-}"
if [ -z "$THEME_DIR" ]; then
  for cand in "$ROOT/../../themes/flatsome" "$ROOT/../../themes/motored-theme"; do
    if [ -f "$cand/style.css" ]; then THEME_DIR="$cand"; break; fi
  done
fi
if [ -z "$THEME_DIR" ] || [ ! -f "$THEME_DIR/style.css" ]; then
  echo "warning: store theme not found (set MOTORED_THEME_DIR); built the plugin zip only" >&2
  exit 0
fi
THEME_DIR="$(cd "$THEME_DIR" && pwd)"
THEME_SLUG="$(basename "$THEME_DIR")"

# Dev-only entries of the theme: agent tooling, VCS, docs and local leftovers.
THEME_EXCLUDE=(
  ".git" ".gitignore" ".gitattributes" ".github"
  ".claude" ".agents" ".codex" ".opencode" ".codegraph"
  "graphify-out" ".graphifyignore"
  "docs" "AGENTS.md" "CLAUDE.md"
  "node_modules" "tests" "build"
)

mkdir -p "$STAGE/theme/$THEME_SLUG"
# Skip live indexes and VCS files before copying: their contents can change mid-build.
(
  shopt -s dotglob nullglob
  for src in "$THEME_DIR"/*; do
    for item in "${THEME_EXCLUDE[@]}"; do
      [[ "${src##*/}" == "$item" ]] && continue 2
    done
    cp -R "$src" "$STAGE/theme/$THEME_SLUG/"
  done
)
find "$STAGE/theme/$THEME_SLUG" \( -name '*.zip' -o -name '*.log' -o -name '.DS_Store' -o -name 'Thumbs.db' -o -name '*.po~' -o -name '*.pot~' \) -type f -delete

rm -f "$OUT/$THEME_SLUG.zip"
make_zip "$STAGE/theme" "$THEME_SLUG" "$OUT/$THEME_SLUG.zip"
# Guard: the theme must be installable and carry no dev folders. The listing is read once into a variable:
# `grep -q` on a pipe would stop early and fail the pipeline under pipefail.
THEME_LIST="$(list_zip "$OUT/$THEME_SLUG.zip")"
if ! grep -qx "$THEME_SLUG/style.css" <<<"$THEME_LIST"; then
  echo "error: $THEME_SLUG.zip has no $THEME_SLUG/style.css" >&2
  exit 1
fi
if grep -qE "^$THEME_SLUG/(\.git|\.claude|\.agents|\.codex|\.opencode|\.codegraph|graphify-out|docs|node_modules|tests)/" <<<"$THEME_LIST"; then
  echo "error: dev-only folders found in $THEME_SLUG.zip" >&2
  exit 1
fi
THEME_VERSION="$(sed -nE 's/^[[:space:]]*Version:[[:space:]]*//p' "$THEME_DIR/style.css" | head -n1 | tr -d '\r')"
echo "Built $OUT/$THEME_SLUG.zip (theme ${THEME_VERSION:-?}, $(grep -vc '/$' <<<"$THEME_LIST") files)"
