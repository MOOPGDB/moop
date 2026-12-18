#!/bin/bash
# fix_organism_permissions.sh — give newly copied organism data the permissions the site needs.
#
# Run as the repo owner (NOT sudo), on this web server, after organism data lands in organisms/
# (copy2moop_v2.sh calls it at the end over ssh, 2026-12-18). Until then every copied organism
# needed fixing by hand: rsync -a keeps the modes and group the files had on the cluster.
#
#   scripts/fix_organism_permissions.sh <Organism> [<Organism> ...]   fix these organisms
#   scripts/fix_organism_permissions.sh --all                          every organism
#   add --check                                                        report only, change nothing
#
# What "right" means (CLAUDE.md §11 — judged by impact, not one exact mode):
#   directories  group = the organisms/ tree's group (apache), g+rwx + setgid (the web server
#                builds BLAST/.fai indexes in place and renames assembly folders), never o+w
#   files        same group, g+r, never executable (data is never run), never o+w;
#                organism.json also g+w (Manage Organisms edits it in place) unless the web
#                user owns it already. Index files need
#                no g+w: copy2moop sends fresh ones, and a web rebuild writes new files.
# Other bits are left as they are, so a file that is 640 (not world-readable) stays that way.
#
# Only files YOU own can be changed without sudo; anything else that is wrong is listed, with
# the command to fix it, and the script exits 1. Exit 0 = everything checked is right.

set -uo pipefail

# Intent: resolve the organisms/ folder through the site's own config, not a hard-coded path.
SCRIPT_DIR=$(cd "$(dirname "$0")" && pwd)
SITE_DIR=$(dirname "$SCRIPT_DIR")
# MOOP_ORG_ROOT: tests only (point it at a scratch tree); normally the site config decides.
ORG_ROOT=${MOOP_ORG_ROOT:-}
[ -n "$ORG_ROOT" ] || ORG_ROOT=$(cd "$SITE_DIR" && php -r 'require "includes/config_init.php"; echo ConfigManager::getInstance()->getPath("organism_data");' 2>/dev/null)
if [ -z "$ORG_ROOT" ] || [ ! -d "$ORG_ROOT" ]; then
    echo "ERROR: cannot find the organisms folder (organism_data) for $SITE_DIR" >&2
    exit 2
fi
# The tree's own group is the web group (organisms/ is setgid apache); asking PHP from the
# command line would answer for you, not for the web server.
WEB_GROUP=$(stat -c %G "$ORG_ROOT")
# The web user, for "owns organism.json, so can save it": named like its group on RHEL (apache)
# and Debian (www-data); MOOP_WEB_USER overrides.
WEB_USER=${MOOP_WEB_USER:-$WEB_GROUP}
ME=$(id -un)

CHECK=0
ALL=0
ORGS=()
for arg in "$@"; do
    case "$arg" in
        --check) CHECK=1 ;;
        --all)   ALL=1 ;;
        -h|--help) sed -n '2,22p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
        -*) echo "Unknown option: $arg" >&2; exit 2 ;;
        *)  ORGS+=("$arg") ;;
    esac
done
if [ "$ALL" = 1 ]; then
    # Hidden folders (.cache, .retired) are not organisms.
    while IFS= read -r d; do ORGS+=("$(basename "$d")"); done < <(find "$ORG_ROOT" -mindepth 1 -maxdepth 1 -type d ! -name '.*' | sort)
fi
if [ ${#ORGS[@]} -eq 0 ]; then
    echo "Usage: $0 [--check] <Organism> [<Organism> ...] | --all" >&2
    exit 2
fi

bad_total=0
others_total=0
for org in "${ORGS[@]}"; do
    # Intent: an organism NAME only -- never a path that could reach outside organisms/.
    if [[ ! "$org" =~ ^[A-Za-z0-9][A-Za-z0-9_.-]*$ ]]; then
        echo "SKIP  $org  -- not an organism folder name" >&2; bad_total=$((bad_total + 1)); continue
    fi
    dir="$ORG_ROOT/$org"
    if [ ! -d "$dir" ]; then
        echo "SKIP  $org  -- no folder $dir" >&2; bad_total=$((bad_total + 1)); continue
    fi

    # Wrong = wrong group, missing the group bits the web needs, executable file, world-writable,
    # or an organism.json the admin pages cannot save.
    bad_dirs=$(find "$dir" -type d \( ! -group "$WEB_GROUP" -o ! -perm -2070 -o -perm -0002 \) | wc -l)
    bad_files=$(find "$dir" -type f \( ! -group "$WEB_GROUP" -o ! -perm -0040 -o -perm /0111 -o -perm -0002 -o \( -name organism.json ! -perm -0060 ! -user "$WEB_USER" \) \) | wc -l)

    if [ "$CHECK" = 0 ] && [ $((bad_dirs + bad_files)) -gt 0 ]; then
        # Only what you own: chgrp/chmod on someone else's file fails without sudo.
        find "$dir" -user "$ME" ! -group "$WEB_GROUP" \( -type d -o -type f \) -exec chgrp "$WEB_GROUP" {} +
        find "$dir" -user "$ME" -type d \( ! -perm -2070 -o -perm -0002 \) -exec chmod g+rwxs,o-w {} +
        find "$dir" -user "$ME" -type f \( ! -perm -0040 -o -perm /0111 -o -perm -0002 \) -exec chmod g+r,a-x,o-w {} +
        find "$dir" -user "$ME" -type f -name organism.json ! -perm -0060 -exec chmod g+rw {} +
        left_dirs=$(find "$dir" -type d \( ! -group "$WEB_GROUP" -o ! -perm -2070 -o -perm -0002 \) | wc -l)
        left_files=$(find "$dir" -type f \( ! -group "$WEB_GROUP" -o ! -perm -0040 -o -perm /0111 -o -perm -0002 -o \( -name organism.json ! -perm -0060 ! -user "$WEB_USER" \) \) | wc -l)
        fixed=$(( bad_dirs + bad_files - left_dirs - left_files ))
        left=$(( left_dirs + left_files ))
        if [ "$left" -eq 0 ]; then
            echo "FIXED $org  -- $fixed item(s) corrected"
        else
            echo "PART  $org  -- $fixed corrected; $left not yours to change (owned by another user):"
            find "$dir" \( -type d \( ! -group "$WEB_GROUP" -o ! -perm -2070 -o -perm -0002 \) -o \
                           -type f \( ! -group "$WEB_GROUP" -o ! -perm -0040 -o -perm /0111 -o -perm -0002 -o \( -name organism.json ! -perm -0060 ! -user "$WEB_USER" \) \) \) \
                 -printf '        %u:%g %m %p\n' | head -5
            echo "      fix with: sudo chgrp -R $WEB_GROUP '$dir' && sudo find '$dir' -type d -exec chmod g+rwxs,o-w {} + && sudo find '$dir' -type f -exec chmod g+r,a-x,o-w {} + && sudo chmod g+rw '$dir/organism.json'"
            others_total=$((others_total + left))
        fi
    elif [ $((bad_dirs + bad_files)) -gt 0 ]; then
        echo "WRONG $org  -- $bad_dirs folder(s), $bad_files file(s); e.g.:"
        find "$dir" \( -type d \( ! -group "$WEB_GROUP" -o ! -perm -2070 -o -perm -0002 \) -o \
                       -type f \( ! -group "$WEB_GROUP" -o ! -perm -0040 -o -perm /0111 -o -perm -0002 -o \( -name organism.json ! -perm -0060 ! -user "$WEB_USER" \) \) \) \
             -printf '        %u:%g %m %p\n' | head -5
        bad_total=$((bad_total + bad_dirs + bad_files))
    else
        echo "OK    $org"
    fi
done

[ $((bad_total + others_total)) -eq 0 ] && exit 0 || exit 1
