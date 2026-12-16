#!/bin/bash
# Apply MOOP's required SELinux contexts, booleans, and the cache directory on a
# hardened RHEL host. This is the canonical, reproducible SELinux setup for a
# MOOP deployment — run it on a fresh install, or to recover after a SCAP/
# OpenSCAP hardening run resets labels.
#
# WHO THIS IS FOR — it does NOT apply to every MOOP install:
#   * SELinux only. RHEL/CentOS/Rocky/Fedora. If `getenforce` says Disabled or
#     Permissive, or you are on Debian/Ubuntu (AppArmor, which does not label the
#     document root this way), you do not need this script at all.
#   * Assumes the RHEL web user `apache`. On Debian/Ubuntu it is `www-data` — another
#     reason this script is not for those hosts.
#   * Paths are DERIVED from this script's own location (it lives at <site>/scripts/), so
#     it labels whichever deployment it was run from — no editing needed, and a second
#     MOOP on the same host cannot relabel the first. Override MOOP / CACHE / SITE_DATA /
#     PRIVATE / GUARD_NAME from the environment if your layout differs.
#   * The nginx guard check assumes nginx. MOOP also supports Apache; the check is
#     skipped there, with a warning, because the underlying risk still applies.
#   * The 2026-07-13 incident this was written for is site-specific (a SCAP baseline
#     applied by central IT). The RULES are general to SELinux; the STORY is not.
#
# WHY semanage AND NOT chcon:
#   chcon sets a label now, but the next hardening relabel (restorecon) resets it
#   to the policy default and the site breaks again. semanage writes a PERSISTENT
#   policy rule, so future hardening runs RE-APPLY these labels automatically.
#   You do NOT need IT to redo these after a hardening run — that is the point.
#
# WHY the (/.*)? suffix:
#   semanage fcontext takes a REGEX. A bare path matches only that directory's own
#   inode, NOT its contents. A rule without the suffix leaves every subdirectory
#   at the policy default (read-only).
#
# Idempotent — safe to re-run.
set -euo pipefail
[[ $EUID -eq 0 ]] || { echo "must run as root: sudo $0"; exit 1; }

# Derived from THIS SCRIPT'S location (it lives at <site>/scripts/), so a second MOOP on
# the same host labels ITS OWN directories instead of silently relabelling the first one.
# Hardcoding these was the same defect config/site_config.php had until 2026-07-22.
# For /var/www/html/moop these produce exactly the previous values, so this is a no-op there:
#   MOOP=/var/www/html/moop  SITE=moop  CACHE=/var/www/moop-cache
#   SITE_DATA=/var/www/moop-site-data  PRIVATE=/var/www/moop-private
# Override any of them from the environment if your layout differs, e.g.
#   sudo CACHE=/srv/cache SITE_DATA=/srv/backup $0
MOOP="${MOOP:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)}"
SITE="$(basename "$MOOP")"
_PARENT="$(dirname "$(dirname "$MOOP")")"   # /var/www/html/moop -> /var/www

CACHE="${CACHE:-$_PARENT/${SITE}-cache}"
SITE_DATA="${SITE_DATA:-$_PARENT/${SITE}-site-data}"
PRIVATE="${PRIVATE:-$_PARENT/${SITE}-private}"
# Web temp files (BLAST results, primer/MAFFT inputs): beside the app, on the web root's disk,
# NOT the small /tmp. Hidden (leading dot), so nginx's dot rule never serves it. Must match
# moop_temp_dir_path() in lib/temp_dir.php -- /var/www/html/moop -> /var/www/html/.moop-tmp
TEMP="${TEMP:-$(dirname "$MOOP")/.${SITE}-tmp}"
# The deployed guard's name, from the one rule (nginx_site_guard.sh --deploy-name): it must sort
# BEFORE php.conf, or php.conf's `location ~ \.php` wins and the guard blocks nothing (2026-11-11).
GUARD_NAME="${GUARD_NAME:-$(bash "$MOOP/scripts/nginx_site_guard.sh" --deploy-name "$SITE")}"

# Directories the web server (php-fpm as apache) must be able to WRITE.
# organisms/ IS in this list, deliberately — see the note below it.
RW_DIRS=(
    "$MOOP/logs"                    # error.log, login_attempts.json
    "$MOOP/config"                  # config_editable.json (admin UI)
    "$MOOP/metadata"                # jbrowse2-configs/{tracks,assemblies,sheets}, groups, taxonomy
    "$MOOP/data/genomes"            # annotations.gff3.gz + tabix indexes (regenerated on re-prep)
    # The whole images/ tree is web-written, so label it recursively rather than listing
    # subdirs. Top level: organism images uploaded from the edit-organism modal land HERE
    # (admin/api/handle_image_upload.php -> $config->getPath('absolute_images_path')).
    # Below it: banners/ (manage_site_config.php uploads), wikimedia/ + ncbi_taxonomy/
    # (php downloads remote images into these caches).
    # Safe despite being served: nginx denies .php under /moop/images/ (moop-security.conf).
    "$MOOP/images"
    # docs/ holds function_registry.json + function_registry_js.json, which the admin
    # "Generate/update registry" button REWRITES (tools/generate_registry_json.php). The
    # rest of docs/ is git-tracked source, so this is a generated artefact living in a
    # source tree — worth moving one day, but until then the tree must be web-writable or
    # the button just reports "Failed to generate php registry". Its DAC was already fine
    # (2775 smr:apache); only the SELinux label blocked it. Safe because nginx now denies
    # .php under /moop/docs/ (moop-security.conf) — verified it executed before that rule.
    "$MOOP/docs"
    "$SITE_DATA"                    # site-data backup (config, secrets, users.json)
    "$PRIVATE"                      # users.json (bcrypt hashes) — LIVE file, outside docroot,
                                    # NOT web-served; php-fpm reads+writes it via Manage Users.
                                    # Without this rule a relabel reverts it to httpd_sys_content_t
                                    # (read-only) and Manage Users 500s — happened 2026-07-17.
    "$CACHE"                        # generated caches (organism scan, annotation counts, ...)
    "$TEMP"                         # web temp files (lib/temp_dir.php); users' queries, so 2770
    "$MOOP/organisms"               # organism data + in-tree BLAST/.fai indexes the web builds
)
# WHY organisms/ is writable (settled 2026-07-16 — this is the intended end state, not a TODO):
# It was briefly read-only, which blocked in-app BLAST/.fai index building AND made SQLite log a
# { write } denial on every DB open (PDO opened read-write and fell back to read-only — ~740
# denials/min of audit spam). The webshell risk from a writable data tree is closed at the
# EXECUTION layer instead, by nginx: docs/nginx/moop-security.conf denies HTTP to /moop/organisms/
# and .php under /moop/data/, so a .php written into a data tree cannot run. Verified by direct
# test 2026-07-16 (a real .php in data/genomes/ 404s; the same file in the docroot executes).
# Do NOT "re-tighten" this to read-only without reading docs/plans/MOOP_INDEXES_PLAN.md first — the
# index/-subdir plan that would have required it was evaluated and declined.

# ── 0. The guard MUST exist before we make anything writable ──────────────────
# This script's whole promise is "safe writable trees". The trees below are served
# over HTTP, so the ONLY thing making them safe to write is the nginx rule denying
# .php inside them: without it, one file-write bug becomes a persistent webshell.
# The two halves are coupled, so verify the protective half BEFORE applying the
# dangerous half — the same guard-first ordering the tracks proxy needed.
echo "== 0. Verify the nginx execution-layer guard =="
# The DEPLOYED guard is named per-site ($GUARD_NAME), so two MOOPs on one host each get
# their own file instead of the second overwriting the first's. The canonical source keeps
# its repo filename — that one is per-checkout, not per-host.
NGINX_GUARD="/etc/nginx/default.d/$GUARD_NAME"
NGINX_CANON="$MOOP/docs/nginx/moop-security.conf"
# What THIS site's guard must be: the template for "moop", re-keyed (and without the server-wide
# rules) for any other site -- scripts/nginx_site_guard.sh, the one definition. Comparing against
# the raw template only ever matched simrbase, and its "fix" (cp the /moop/ template in) gave a
# second site no protection and a duplicate-location nginx error (found 2026-11-05).
NGINX_GEN="$MOOP/scripts/nginx_site_guard.sh"
# The default.d copy serves the site under the machine's address, http://<ip>/<folder>/, so it is
# keyed to the folder even for a site at its own domain's root (that copy is moop-sites/<site>/
# guard.conf). Without the argument the script reads link_prefix ("/") -- wrong here (2026-11-25).
DEPLOY_GUARD="sudo bash -c '$NGINX_GEN $SITE /$SITE > $NGINX_GUARD' && sudo chmod 644 $NGINX_GUARD"

if [[ "${SKIP_NGINX_CHECK:-0}" == "1" ]]; then
    echo "  SKIPPED (SKIP_NGINX_CHECK=1) — writable trees will NOT be protected from .php execution"
elif [[ ! -d /etc/nginx ]]; then
    # nginx is not the web server here — MOOP supports Apache too. Do not block the
    # SELinux setup over an nginx-specific file; the RISK is not nginx-specific, so
    # check for the Apache guard instead of waving it through.
    APACHE_CANON="$MOOP/docs/apache/moop-security.conf"
    if [[ -f "/etc/httpd/conf.d/$GUARD_NAME" ]] || [[ -f "/etc/apache2/conf-available/$GUARD_NAME" ]]; then
        echo "  nginx not detected; Apache guard is deployed — continuing"
        echo "  NOTE: verify it actually blocks execution (see the VERIFY block in $APACHE_CANON)."
    else
        cat <<MSG
  nginx not detected, and no Apache guard is deployed.

  IMPORTANT: the directories this script makes writable are served over HTTP. They are
  only safe if your web server refuses to execute .php inside them; without that, one
  file-write bug in the app becomes a persistent webshell.

  For Apache, deploy the shipped rule:

    RHEL:    sudo cp $APACHE_CANON /etc/httpd/conf.d/$GUARD_NAME
             sudo apachectl configtest && sudo systemctl reload httpd
    Debian:  sudo cp $APACHE_CANON /etc/apache2/conf-available/$GUARD_NAME
             sudo a2enconf moop-security && sudo systemctl reload apache2

  Continuing anyway — refusing here would block SELinux setup over a web-server file,
  and a half-labelled host is its own kind of broken. But do not leave this undone.
MSG
    fi
elif [[ ! -f "$NGINX_CANON" ]]; then
    echo "  WARN: canonical copy missing ($NGINX_CANON) — cannot verify; continuing"
elif [[ ! -f "$NGINX_GUARD" && "$GUARD_NAME" != "${SITE}-security.conf" && -f "/etc/nginx/default.d/${SITE}-security.conf" ]]; then
    cat >&2 <<MSG

  REFUSING TO RUN — the nginx guard is deployed under a name that does NOT protect anything.

    deployed:  /etc/nginx/default.d/${SITE}-security.conf
    needed:    $NGINX_GUARD

  nginx reads default.d/ in name order and the first matching regex wins: "${SITE}-security.conf"
  sorts after php.conf, so php.conf runs .php files before the guard can refuse them. Rename it:

    sudo mv /etc/nginx/default.d/${SITE}-security.conf $NGINX_GUARD
    sudo nginx -t && sudo systemctl reload nginx

MSG
    exit 1
elif [[ ! -f "$NGINX_GUARD" ]]; then
    cat >&2 <<MSG

  REFUSING TO RUN — the nginx no-exec guard is NOT deployed.

  This script makes data trees writable by the web server. Those trees are served
  over HTTP, so without the guard a single file-write bug becomes a webshell
  (persistent remote code execution). Deploy it FIRST, then re-run this script:

    $DEPLOY_GUARD
    sudo nginx -t && sudo systemctl reload nginx

  Override with SKIP_NGINX_CHECK=1 only if you know exactly why.

MSG
    exit 1
# Rules only (comment and blank lines ignored), as setup-check.php compares: a comment edit in the
# template must not make every deployed guard read as outdated.
elif ! diff -q <(bash "$NGINX_GEN" "$SITE" "/$SITE" | grep -Ev '^[[:space:]]*(#|$)') <(grep -Ev '^[[:space:]]*(#|$)' "$NGINX_GUARD") >/dev/null 2>&1; then
    cat >&2 <<MSG

  REFUSING TO RUN — the deployed nginx guard DIFFERS from the canonical copy.

    deployed:  $NGINX_GUARD
    expected:  output of $NGINX_GEN $SITE /$SITE (from $NGINX_CANON)

  The deployed copy may predate a rule that closes a real hole — the .php deny was
  extended to images/, jbrowse2/ and archived_gene_sets/ on 2026-07-16, and before
  that images/ was writable AND executing PHP. Re-deploy, then re-run:

    $DEPLOY_GUARD && sudo nginx -t && sudo systemctl reload nginx

  Override with SKIP_NGINX_CHECK=1 only if you know exactly why.

MSG
    exit 1
else
    echo "  deployed, matches what this site needs: $NGINX_GUARD"
    # Deployed is not the same as IN FORCE — nginx only picks it up on reload.
    if nginx -T 2>/dev/null | grep -qF "/$SITE/organisms/"; then
        echo "  in force (present in nginx's running config)"
    else
        echo "  WARN: on disk but NOT in nginx's running config — it has not been reloaded:"
        echo "        sudo nginx -t && sudo systemctl reload nginx"
    fi
fi

echo "== 1. Remove a historical typo'd rule ('configs' — no such directory) =="
semanage fcontext -d "$MOOP/configs(/.*)?" 2>/dev/null && echo "  removed" || echo "  not present (fine)"

echo "== 2. Create the cache directory if missing (apache-owned, SGID) =="
if [[ ! -d "$CACHE" ]]; then
    mkdir -p "$CACHE"
    echo "  created $CACHE"
fi
chown apache:apache "$CACHE"
chmod 2775 "$CACHE"   # SGID: new cache files inherit group apache (php-fpm + CLI both read/write)

echo "== 2b. Create the web temp directory if missing (apache-owned, SGID, no world access) =="
if [[ ! -d "$TEMP" ]]; then
    mkdir -p "$TEMP"
    echo "  created $TEMP"
fi
chown apache:apache "$TEMP"
chmod 2770 "$TEMP"    # users' query sequences and results: group apache only, never world-readable

echo "== 3. Persistent read-write SELinux rules (recursive) =="
for d in "${RW_DIRS[@]}"; do
    [[ -d "$d" ]] || { echo "  SKIP (missing): $d"; continue; }
    spec="${d}(/.*)?"
    semanage fcontext -a -t httpd_sys_rw_content_t "$spec" 2>/dev/null \
      || semanage fcontext -m -t httpd_sys_rw_content_t "$spec"
    echo "  rw  $spec"
done

echo "== 4. Clean up the retired organism.json narrow rule (organisms/ is now writable) =="
# organisms/ is fully writable via RW_DIRS above. Remove the Phase-1.5 narrow rule if present.
semanage fcontext -d "$MOOP/organisms/[^/]+/organism\.json" 2>/dev/null && echo "  removed retired narrow rule" || echo "  not present (fine)"

echo "== 5. Apply all labels now =="
for d in "${RW_DIRS[@]}"; do
    [[ -d "$d" ]] && restorecon -R "$d"
done
echo "  relabelled"

echo "== 6. Allow php-fpm outbound connections (Google Sheets sync) =="
setsebool -P httpd_can_network_connect on
echo "  httpd_can_network_connect -> $(getsebool httpd_can_network_connect | awk '{print $3}')"

echo "== 7. Restore apache ownership under the JBrowse track configs =="
TRACKS="$MOOP/metadata/jbrowse2-configs/tracks"
if [[ -d "$TRACKS" ]]; then
    chown -R apache:apache "$TRACKS"
    find "$TRACKS" -type d -exec chmod 2775 {} +
    find "$TRACKS" -type f -exec chmod 664 {} +
    echo "  $TRACKS -> apache:apache, dirs 2775 / files 664"
fi

cat <<EOF

DONE. Verify:
  ls -ldZ $CACHE                                         # httpd_sys_rw_content_t
  ls -ldZ $TEMP                                          # httpd_sys_rw_content_t, 2770 apache
  ls -ldZ $MOOP/organisms                                # httpd_sys_rw_content_t (writable)
  getsebool httpd_can_network_connect                    # on

Also ensure this site's nginx execution-layer rules are deployed (they make the writable
data trees safe) -- step 0 checked them: $NGINX_GUARD, generated by
  $DEPLOY_GUARD
EOF
