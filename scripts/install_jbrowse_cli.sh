#!/bin/bash
# Install the JBrowse command-line tools where the web server may use them, and the service that
# draws genome-browser pictures for the gene page.
#
# 1. The JBrowse CLI (`jbrowse text-index`, the gene search index JBrowse's search box uses), run
#    by php-fpm from admin requests. It used to live in tools/jbrowse-cli/, inside the document
#    root, where it carries the SELinux label httpd_sys_content_t -- which the web server may read
#    but never EXECUTE. Every text-index from the web failed with "jbrowse CLI not found", while
#    the same command worked from a shell, so no gene set ever had a search index (2026-10-21).
#
#    /usr/local/bin gets bin_t by default, like blastn and bgzip, so no semanage rule is needed:
#      /usr/local/bin/jbrowse-node      the Node runtime (executed)
#      /usr/local/lib/jbrowse-cli/      the CLI's (and jb2export's) JavaScript (only read)
#      /usr/local/bin/jbrowse           wrapper -- moop_find_jbrowse_cli() looks here first
#
# 2. jb2export (@jbrowse/img) + the moop-jbimg service (2026-12-04). jb2export draws tracks to SVG
#    for the gene page's track picture. It CANNOT run inside php-fpm: JBrowse 4.3 decodes bigWig,
#    bgzip and BAM with WebAssembly, which needs executable memory -- denied to the web server
#    (httpd_execmem off) -- and --jitless, the CLI's workaround, switches WebAssembly off, so
#    every track draws "Error: fetch failed". Instead of granting execmem to the whole web
#    server, a sandboxed systemd service draws: PHP drops a request into its site's queue
#    ({cache_path}/jbimg-queue/), a .path unit starts the service, the worker
#    (scripts/jbimg_worker.mjs) draws one picture at a time and writes the result back.
#      /usr/local/bin/jb2export                       wrapper, for use from a shell
#      /usr/local/lib/jbrowse-cli/moop/jbimg_worker.mjs
#      /etc/moop-jbimg.json                           the sites' queues + the data each may read
#      /etc/systemd/system/moop-jbimg.{path,service}
#    Every MOOP site under /var/www/html is listed (as update_sites.sh finds them). A NEW SITE on
#    this host: rerun this script -- setup-check says so until you do.
#
# Source: a bundle built by scripts/build_jbrowse_cli.sh (node + lib/node_modules/@jbrowse/{cli,img}),
# given as $1. To upgrade Node, the CLI or jb2export, rebuild and rerun this -- after upgrading the
# browser app (jbrowse2/), so all three stay on one JBrowse release.
#
# Usage: sudo scripts/install_jbrowse_cli.sh <bundle_dir>
set -euo pipefail

SCRIPTS="$(cd "$(dirname "$0")" && pwd)"
SRC="${1:-}"
BIN_JS="lib/node_modules/@jbrowse/cli/dist/bin.js"
IMG_JS="lib/node_modules/@jbrowse/img/esm/bin.js"
LIB=/usr/local/lib/jbrowse-cli

[ "$(id -u)" -eq 0 ] || { echo "Run with sudo." >&2; exit 1; }
[ -n "$SRC" ] || { echo "Usage: sudo $0 <bundle_dir>   (build it with scripts/build_jbrowse_cli.sh)" >&2; exit 1; }
[ -x "$SRC/node" ] && [ -f "$SRC/$BIN_JS" ] || { echo "No node + $BIN_JS under $SRC" >&2; exit 1; }

# ---- 1. Node + JavaScript --------------------------------------------------------------------
echo "== JBrowse CLI"
install -d -m 755 "$LIB"
rm -rf "$LIB/lib"
cp -r "$SRC/lib" "$LIB/"
install -m 755 "$SRC/node" /usr/local/bin/jbrowse-node
# --jitless: V8 normally compiles to executable memory, which SELinux denies the web server
# (httpd_execmem off) -- node then aborts with "Check failed: 12 == errno" in SetPermissions.
# Turning httpd_execmem on would grant that to EVERY web-server process. Interpreted only, the
# NV2 text index takes 8 s instead of 3 s and is byte-identical. (The text index needs no
# WebAssembly; jb2export does, which is why it runs as a service instead -- section 2.)
cat > /usr/local/bin/jbrowse <<EOF
#!/bin/bash
# JBrowse CLI for MOOP -- installed by scripts/install_jbrowse_cli.sh
exec /usr/local/bin/jbrowse-node --jitless $LIB/$BIN_JS "\$@"
EOF
chmod 755 /usr/local/bin/jbrowse
echo "   $(/usr/local/bin/jbrowse --version 2>&1 | head -1)"

# ---- 2. jb2export + the picture service ---------------------------------------------------------
HAVE_IMG=0
[ -f "$SRC/$IMG_JS" ] && HAVE_IMG=1
if [ "$HAVE_IMG" -eq 1 ]; then
    echo "== jb2export + moop-jbimg service"
    # No --jitless: jb2export needs WebAssembly. Fine from a shell; php-fpm uses the service.
    cat > /usr/local/bin/jb2export <<EOF
#!/bin/bash
# jb2export (@jbrowse/img) for MOOP -- installed by scripts/install_jbrowse_cli.sh.
# For use from a shell. The web server cannot run it (no executable memory under SELinux);
# MOOP's pages go through the moop-jbimg service instead (lib/jbimg.php).
exec /usr/local/bin/jbrowse-node $LIB/$IMG_JS "\$@"
EOF
    chmod 755 /usr/local/bin/jb2export
    install -d -m 755 "$LIB/moop"
    install -m 644 "$SCRIPTS/jbimg_worker.mjs" "$LIB/moop/jbimg_worker.mjs"

    WEB_USER=apache
    id -u apache >/dev/null 2>&1 || WEB_USER=www-data
    WEB_GROUP="$(id -gn "$WEB_USER")"
    PHP="$(command -v php || true)"
    [ -n "$PHP" ] || { echo "php not found -- needed to read each site's settings" >&2; exit 1; }

    # Every MOOP checkout under the document root (the same test update_sites.sh uses).
    QUEUES_JSON=""; PATH_LINES=""; RW_LINES=""; DENY=""
    for d in /var/www/html/*/; do
        d="${d%/}"
        [[ -d "$d/.git" && -f "$d/setup-check.php" && -f "$d/includes/ConfigManager.php" ]] || continue
        if [ ! -f "$d/scripts/jbimg_site_info.php" ]; then
            echo "   $(basename "$d"): skipped -- its checkout predates the picture service (update it, then rerun)"
            continue
        fi
        INFO="$(cd "$d" && sudo -u "$WEB_USER" "$PHP" scripts/jbimg_site_info.php)" \
            || { echo "   $(basename "$d"): could not read its settings -- skipped" >&2; continue; }
        Q="$(printf '%s' "$INFO" | python3 -c 'import json,sys; print(json.load(sys.stdin)["queue"])')"
        # 2770: requests carry signed track URLs (1 h) -- never world-readable.
        install -d -o "$WEB_USER" -g "$WEB_GROUP" -m 2770 "$Q"
        command -v restorecon >/dev/null && restorecon "$Q" || true
        QUEUES_JSON+="${QUEUES_JSON:+,}$(printf '%s' "$INFO" | python3 -c 'import json,sys; d=json.load(sys.stdin); print(json.dumps({k: d[k] for k in ("site","queue","roots")}))')"
        PATH_LINES+="PathExistsGlob=$Q/*.req"$'\n'
        RW_LINES+="ReadWritePaths=$Q"$'\n'
        for p in $(printf '%s' "$INFO" | python3 -c 'import json,sys; print(" ".join(json.load(sys.stdin)["deny"]))'); do
            DENY+="InaccessiblePaths=-$p"$'\n'
        done
        echo "   $(basename "$d"): queue $Q"
    done
    [ -n "$QUEUES_JSON" ] || { echo "No MOOP sites found under /var/www/html -- service not installed" >&2; exit 1; }

    printf '{"queues": [%s]}\n' "$QUEUES_JSON" | python3 -m json.tool > /etc/moop-jbimg.json
    chmod 644 /etc/moop-jbimg.json

    cat > /etc/systemd/system/moop-jbimg.path <<EOF
# MOOP genome-browser pictures: start moop-jbimg.service when a request lands in a site's queue.
# Written by scripts/install_jbrowse_cli.sh -- rerun it to add a site; do not edit by hand.
[Unit]
Description=MOOP genome-browser picture queue

[Path]
${PATH_LINES}
[Install]
WantedBy=multi-user.target
EOF

    cat > /etc/systemd/system/moop-jbimg.service <<EOF
# MOOP genome-browser pictures (jb2export), drawn outside the web server: it needs executable
# memory (WebAssembly), which SELinux denies php-fpm. Drains every queue, one picture at a time,
# then exits. Written by scripts/install_jbrowse_cli.sh -- do not edit by hand.
[Unit]
Description=MOOP genome-browser pictures (jb2export)

[Service]
Type=oneshot
User=$WEB_USER
Group=$WEB_GROUP
UMask=0007
ExecStart=/usr/local/bin/jbrowse-node $LIB/moop/jbimg_worker.mjs
TimeoutStartSec=15min
Nice=10
MemoryMax=1536M
CPUQuota=200%
TasksMax=64
# Sandbox: reads the system + each site's genome files, writes only the queues, never sees
# users, keys or secrets. (No MemoryDenyWriteExecute -- the JIT is the point.)
NoNewPrivileges=yes
PrivateTmp=yes
PrivateDevices=yes
ProtectSystem=strict
ProtectHome=yes
ProtectKernelTunables=yes
ProtectKernelModules=yes
ProtectKernelLogs=yes
ProtectControlGroups=yes
ProtectClock=yes
ProtectHostname=yes
RestrictNamespaces=yes
RestrictRealtime=yes
RestrictSUIDSGID=yes
LockPersonality=yes
SystemCallArchitectures=native
RestrictAddressFamilies=AF_UNIX AF_INET AF_INET6
${RW_LINES}${DENY}
EOF
    systemctl daemon-reload
    systemctl enable --now moop-jbimg.path >/dev/null
    systemctl restart moop-jbimg.path
    echo "   service: $(systemctl is-active moop-jbimg.path) (moop-jbimg.path); log: journalctl -u moop-jbimg"
else
    echo "== jb2export: not in this bundle -- gene-page track pictures stay off."
    echo "   Rebuild with scripts/build_jbrowse_cli.sh (it includes @jbrowse/img) and rerun."
fi

chown -R root:root "$LIB" /usr/local/bin/jbrowse /usr/local/bin/jbrowse-node
[ -f /usr/local/bin/jb2export ] && chown root:root /usr/local/bin/jb2export
chmod -R a+rX,go-w "$LIB"
if command -v restorecon >/dev/null; then
    restorecon -R "$LIB" /usr/local/bin/jbrowse /usr/local/bin/jbrowse-node
    [ -f /usr/local/bin/jb2export ] && restorecon /usr/local/bin/jb2export
fi
echo "Done. Check with: php setup-check.php (JBrowse section), as yourself, for each site."
