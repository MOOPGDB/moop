#!/bin/bash
# Build the JBrowse bundle that scripts/install_jbrowse_cli.sh installs: ONE Node runtime plus
#   @jbrowse/cli  -- `jbrowse text-index` (gene search index), GFF sorting
#   @jbrowse/img  -- `jb2export`, draws tracks to SVG/PNG without a browser (gene page track
#                    picture, docs/plans/GENE_PAGE_TRACK_IMAGE_PLAN_2026-12-03.md). Needs Node >= 23,
#                    so it cannot use the system node (v20 on RHEL 9) -- one more reason the
#                    bundle carries its own.
# in the layout the installer expects (node + lib/node_modules/@jbrowse/{cli,img}).
# Runs as an ordinary user, needs network; the install step is the only one that needs sudo.
#
# @jbrowse/img draws with node-canvas, a NATIVE module. Its prebuilt binary (cairo etc. bundled,
# no -devel packages needed) is fetched by prebuild-install during npm's install step; npm runs
# that from TMPDIR, and /tmp is mounted noexec on hardened hosts, so TMPDIR points inside $OUT.
# If no prebuilt binary matches, canvas falls back to compiling (node-gyp + cairo-devel) -- the
# build stops if canvas.node is missing rather than leaving a jb2export that cannot draw.
#
# Node comes from nodejs.org and is checked against the release's SHASUMS256.txt. Use a
# CURRENT LTS line: the bundle used to carry Node 20, which stopped receiving security fixes
# in April 2026 with nothing on the dashboard saying so (dnf does not know about this copy).
#
# Usage:  scripts/build_jbrowse_cli.sh [out_dir]      (default ~/jbrowse-cli-build)
#         NODE_VERSION=v24.22.1 CLI_VERSION=4.3.0 IMG_VERSION=4.3.0 scripts/build_jbrowse_cli.sh
#         Keep CLI_VERSION and IMG_VERSION equal to jbrowse2/version.txt (the browser app):
#         the picture should be drawn by the same JBrowse release visitors see.
# Then:   sudo scripts/install_jbrowse_cli.sh <out_dir>
#
# NODE_VERSION defaults to the newest release of the NODE_LINE (24) LTS line.
#
# Small /home? Build on a bigger disk. On a host whose big disk is the web root (this one:
# /var/www/html), use a DOT-directory at mode 700 -- the nginx guard refuses dot-names and nginx
# cannot read it anyway:  sudo install -d -o $USER -g $USER -m 700 /var/www/html/.smr-build
#   scripts/build_jbrowse_cli.sh /var/www/html/.smr-build/jbrowse-cli-build
# (and `npm config set cache /var/www/html/.smr-build/npm-cache` keeps npm's own cache there too).
set -euo pipefail

SCRIPTS="$(cd "$(dirname "$0")" && pwd)"
OUT="${1:-$HOME/jbrowse-cli-build}"
NODE_LINE="${NODE_LINE:-24}"
# Default: the release of the browser app in jbrowse2/ -- so CLI, picture and browser agree.
APP_VERSION="$(cat "$SCRIPTS/../jbrowse2/version.txt" 2>/dev/null | tr -d '[:space:]v' || true)"
CLI_VERSION="${CLI_VERSION:-${APP_VERSION:-latest}}"
IMG_VERSION="${IMG_VERSION:-$CLI_VERSION}"

if [ -z "${NODE_VERSION:-}" ]; then
    NODE_VERSION=$(curl -sf --max-time 30 https://nodejs.org/dist/index.json \
        | python3 -c "import json,sys; print(next(r['version'] for r in json.load(sys.stdin) if r['version'].startswith('v$NODE_LINE.') and r['lts']))")
fi
TARBALL="node-$NODE_VERSION-linux-x64.tar.xz"

rm -rf "$OUT"
# The build peaks near 1.3 GB (Node, npm cache ~500 MB, ~500 MB of packages; measured 2026-12-04). A full disk shows
# up as a canvas "download failed" and a node-gyp compile error, not as "no space" -- check first.
PARENT="$(dirname "$OUT")"
FREE_MB=$(df -Pm "$PARENT" | awk 'NR==2 {print $4}')
[ "${FREE_MB:-0}" -ge 1300 ] || { echo "Only ${FREE_MB} MB free under $PARENT; the build needs ~1.3 GB." >&2; exit 1; }
mkdir -p "$OUT/dl" "$OUT/tmp"
export TMPDIR="$OUT/tmp"        # npm's install scripts run from here; /tmp may be noexec
export npm_config_cache="$OUT/tmp/npm-cache"   # deleted with tmp/ -- ~500 MB that would otherwise stay in ~/.npm
cd "$OUT/dl"
echo "Node $NODE_VERSION"
curl -sfO --max-time 300 "https://nodejs.org/dist/$NODE_VERSION/$TARBALL"
curl -sfO --max-time 30  "https://nodejs.org/dist/$NODE_VERSION/SHASUMS256.txt"
grep " $TARBALL\$" SHASUMS256.txt | sha256sum -c -
tar -xJf "$TARBALL"
NODE_DIR="$OUT/dl/node-$NODE_VERSION-linux-x64"
cp "$NODE_DIR/bin/node" "$OUT/node"

echo "@jbrowse/cli $CLI_VERSION, @jbrowse/img $IMG_VERSION"
PATH="$NODE_DIR/bin:$PATH" npm install -g --prefix "$OUT" --no-fund --no-audit --loglevel=error \
    "@jbrowse/cli@$CLI_VERSION" "@jbrowse/img@$IMG_VERSION"

CANVAS="$OUT/lib/node_modules/@jbrowse/img/node_modules/canvas/build/Release/canvas.node"
[ -f "$CANVAS" ] || CANVAS="$(find "$OUT/lib/node_modules" -path '*canvas/build/Release/canvas.node' | head -1)"
[ -n "$CANVAS" ] && [ -f "$CANVAS" ] || { echo "canvas.node missing -- jb2export cannot draw (see header)" >&2; exit 1; }

# Smoke tests the way the web server will run them (--jitless: SELinux denies php-fpm execmem).
"$OUT/node" --jitless "$OUT/lib/node_modules/@jbrowse/cli/dist/bin.js" --version
"$OUT/node" --jitless -e "require('$CANVAS'); console.log('canvas loads')"
"$OUT/node" --jitless "$OUT/lib/node_modules/@jbrowse/img/esm/bin.js" --help >/dev/null && echo "jb2export runs"
rm -rf "$OUT/dl" "$OUT/tmp"
echo "Built in $OUT -- now: sudo $SCRIPTS/install_jbrowse_cli.sh $OUT"
