#!/usr/bin/env bash
# Is now a good time to reboot this server? Run as yourself (no sudo):
#
#   scripts/reboot_check.sh              # visitors in the last 10 minutes
#   scripts/reboot_check.sh 30           # ... or the last 30
#
# Checks, then ends with ONE line: "OK to reboot", "Wait: ..." or "No reboot needed".
#   1. Does the running system need a reboot (dnf needs-restarting -r), and which security
#      updates are still not installed (the daily report root writes into the cache,
#      scripts/install_security_report.sh)?
#   2. Per MOOP site on this host (scripts/reboot_check.php, run from each checkout): logged-in
#      and institute-network visitors, running/queued BLAST and primer searches, background
#      BLAST jobs, genome-browser pictures being drawn.
#
# Exit: 0 OK to reboot, 1 wait, 2 no reboot needed, 3 something could not be checked.
set -u
MINUTES="${1:-10}"
[[ "$MINUTES" =~ ^[0-9]+$ ]] || { echo "Usage: $0 [minutes]"; exit 3; }

# Intent: same site discovery as update_sites.sh (simrbase = /moop first here; order is cosmetic)
mapfile -t SITES < <(for d in /var/www/html/*/; do
    d="${d%/}"
    [[ -d "$d/.git" && -f "$d/scripts/reboot_check.php" && -f "$d/includes/ConfigManager.php" ]] && echo "$d"
done | awk '{ print ($0 ~ /\/moop$/ ? "0 " : "1 ") $0 }' | sort | cut -d' ' -f2-)

wait_reasons=()
unknown=0

# --- 1. Does the system need a reboot? --------------------------------------------------------
echo "System"
echo "  running kernel: $(uname -r)"
need_reboot=unknown
if command -v dnf >/dev/null 2>&1; then
    nr_out=$(timeout 120 dnf -q needs-restarting -r 2>&1); nr_rc=$?
    case $nr_rc in
        0) need_reboot=no;  echo "  ok    no reboot needed for installed updates" ;;
        1) need_reboot=yes
           # Intent: name what changed (kernel, glibc, ...) from dnf's own "  * pkg" list
           what=$(grep -E '^\s+\* ' <<<"$nr_out" | sed -E 's/^\s+\* //' | paste -sd, - | sed 's/,/, /g')
           echo "  ->    reboot needed for: ${what:-updated core packages}" ;;
        *) echo "  ??    could not ask dnf whether a reboot is needed (exit $nr_rc)"; unknown=1 ;;
    esac
elif [[ -f /var/run/reboot-required ]]; then
    need_reboot=yes; echo "  ->    reboot needed (/var/run/reboot-required)"
else
    need_reboot=no
fi

# Security updates still not installed: worth doing BEFORE the reboot so one restart covers them.
# The report is per host; take the first site whose cache holds one.
report=""
for s in "${SITES[@]}"; do
    c=$(php "$s/scripts/reboot_check.php" --cache-root 2>/dev/null)
    [[ -n "$c" && -r "$c/security_updates.txt" ]] && { report="$c/security_updates.txt"; break; }
done
if [[ -z "$report" ]]; then
    echo "  ??    no security report found (sudo scripts/install_security_report.sh)"
else
    gen=$(sed -n 's/^# generated: //p' "$report")
    # Intent: dnf keeps listing a kernel advisory until that kernel RUNS, so an advisory whose
    # packages are all installed already is "waiting for the reboot", not "still to install".
    advisories=""; installed=""
    while read -r adv sev pkg; do
        [[ -z "$adv" ]] && continue
        label="$adv (${sev%%/*})"
        if rpm -q "$pkg" >/dev/null 2>&1; then installed+="$label"$'\n'; else advisories+="$label"$'\n'; fi
    done < <(grep -E '^[A-Z]+SA-' "$report")
    advisories=$(sort -u <<<"$advisories" | sed '/^$/d')
    installed=$(sort -u <<<"$installed" | sed '/^$/d')
    # An advisory with some packages missing is still to install, whatever else is in
    [[ -n "$advisories" && -n "$installed" ]] && installed=$(grep -vxF -f <(echo "$advisories") <<<"$installed")
    if [[ -n "$installed" ]]; then
        echo "  ok    installed, take effect after the reboot (report of $gen):"
        sed 's/^/          /' <<<"$installed"
    fi
    if [[ -n "$advisories" ]]; then
        echo "  ->    security updates not yet installed (report of $gen):"
        sed 's/^/          /' <<<"$advisories"
        echo "        install first, so one reboot covers them:  sudo dnf upgrade --security"
    else
        echo "  ok    no pending security updates (report of $gen)"
    fi
fi

# --- 2. Each site -----------------------------------------------------------------------------
for s in "${SITES[@]}"; do
    echo
    echo "$(basename "$s")  (last $MINUTES min)"
    php "$s/scripts/reboot_check.php" --minutes="$MINUTES"
    case $? in
        0) ;;
        1) wait_reasons+=("$(basename "$s") is busy") ;;
        *) unknown=1 ;;
    esac
done

# --- Verdict ----------------------------------------------------------------------------------
echo
if [[ "$need_reboot" == no && -z "${advisories:-}" ]]; then
    echo "No reboot needed."; exit 2
elif (( ${#wait_reasons[@]} )); then
    echo "Wait: $(IFS=';'; echo "${wait_reasons[*]}" | sed 's/;/; /g') (see WAIT lines above)."; exit 1
elif (( unknown )); then
    echo "Wait: some checks could not be read (?? lines above); check by hand."; exit 3
elif [[ -n "${advisories:-}" ]]; then
    echo "OK to reboot -- after installing the security updates listed above."; exit 0
else
    echo "OK to reboot."; exit 0
fi
