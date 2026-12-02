<?php
/**
 * Filesystem permission checks — shared collector.
 *
 * The permission rules (which paths need which perms/owner/group) and the
 * organism-tree walk used to live inline in admin/manage_filesystem_permissions.php.
 * They are extracted here so TWO callers can produce the SAME result without the
 * logic drifting (the same reason computeDataHealthAlerts() is shared):
 *
 *   1. admin/manage_filesystem_permissions.php — the full detail page.
 *   2. lib/housekeeping.php — a once-per-interval aggregate count for the dashboard
 *      pointer card (see PAGE_BY_PAGE_AUDIT_PLAN §N). This walk stat()s many files,
 *      so it must NOT run on every dashboard load — housekeeping runs it at most once
 *      per HOUSEKEEPING_MIN_INTERVAL and persists the count.
 *
 * Pure logic: defines functions only, no include-time side effects. All helper
 * calls (getWebServerUser/getMoopOwner/moop_organism_cache_file) happen at call time,
 * by which point admin_init has loaded them for both callers.
 */

require_once __DIR__ . '/functions_filesystem.php';   // moop_organism_dirs()
require_once __DIR__ . '/temp_dir.php';   // moop_temp_dir_path(): the Temp Directory rule

require_once __DIR__ . '/jbrowse/track_token.php';   // moop_jwt_key_paths(): the keys signing really uses

/**
 * How to judge a path — by IMPACT, not by an exact permission string.
 *
 * The old checker demanded an exact mode (e.g. FASTA must be 644). After the SELinux
 * hardening most data files are 660 (group `apache`, no world) — the web server reads
 * them fine, and NOT being world-readable is *safer* for restricted data. So exact-644
 * flagged hundreds of files that aren't actually problems. Instead we classify each rule
 * and check what actually matters:
 *
 *   'data'     — read-only files the web serves (FASTA, genome, SQLite). Fine as long as
 *                the web user can READ it, it is not world-writable, and it is not
 *                executable. 640/660/664/644 all pass; 666/777/exec fail.
 *   'writable' — dirs/files the web maintains (logs, caches, config, metadata, images,
 *                the organism tree). Must be writable by the web user, correct group
 *                (so new files inherit it), and not world-writable.
 *   'secret'   — private key material (JWT). Must be readable by the web user and NOT
 *                exposed to other users on the host.
 */
/**
 * Resolve a rule's check_mode: an explicit 'check_mode' on the rule wins, else by name.
 *
 * Exists because there were two ways to ask. performPermissionCheck honoured an explicit
 * 'check_mode', while the writable-paths scan called moop_permission_check_mode($name)
 * directly and silently ignored it — so a rule that set its own mode was treated as one
 * mode by the checker and another by the scan. Ask through here, always.
 */
function moop_permission_item_mode(array $item): string {
    return (string)($item['check_mode'] ?? moop_permission_check_mode((string)$item['name']));
}

function moop_permission_check_mode(string $name): string {
    // 'secret' — private key material.
    if ($name === 'JWT Key Files' || $name === 'JWT Certificates Directory') return 'secret';

    // 'writable' — the ONLY paths the web server (apache/httpd_t) legitimately writes,
    // straight from the table in docs/SELINUX_AND_HARDENING.md §55. Everything else is
    // read-only served content.
    //
    // NOTE on organisms/: the tree IS writable to apache by design (§73 — the web builds
    // BLAST/.fai indexes in place), but its entries stay 'data' here deliberately. The
    // *directories* need apache write (makeblastdb creates new files); the FASTA/SQLite
    // *files* do not, and should stay unwritable. performPermissionCheck's 'data' branch
    // therefore checks writability for data-tree DIRECTORIES only.
    //
    // (An earlier version of this comment claimed 'data' mode "already reports a softened
    // not-writable for data trees". It did not — the check did not exist, and 22 assembly
    // dirs at 2755 were invisible to the dashboard because of it. Do not trust a comment
    // that says a check exists; grep for the check.)
    static $writable = [
        'Logs Directory'                  => 1,  // error.log, login_attempts.json
        'Site Configuration Files'        => 1,  // config/config_editable.json (admin UI)
        'Metadata Configuration Files'    => 1,  // metadata/*.json
        'Site Data Backup Directory'      => 1,  // site_data_path — housekeeping writes here
        'Site Data Backup Files'          => 1,  // the snapshot rewrites these in place
        'Taxonomy Lineage Cache'          => 1,  // metadata/taxonomy_lineage_cache.json
        'Metadata Directory'              => 1,
        'Content Pages Directory'         => 1,  // metadata/pages — Admin -> Manage Pages writes here
        'Translations Directory'          => 1,  // metadata/translations — Admin -> Manage Translations
        'Metadata Backups Directory'      => 1,
        'Change Log Directory'            => 1,
        'JBrowse2 Track Config Directory' => 1,  // metadata/jbrowse2-configs
        'Genome Data Directory'           => 1,  // data/genomes — gff.gz + tabix
        'Cache Directory'                 => 1,  // cache_path
        'Temp Directory'                  => 1,  // lib/temp_dir.php: BLAST, primer, MAFFT temp files
        'Organism Cache File'             => 1,  // under cache_path
        'Gene Set Identity Cache'         => 1,  // under cache_path — lib/gene_set_identity.php
        'Images Directory'                => 1,  // images/ — organism images upload HERE, flat
                                                //   (handle_image_upload.php -> absolute_images_path)
        'Documentation Directory'         => 1,  // docs/ — the admin "Generate registry" button
                                                //   rewrites function_registry.json here
        'Function Registry Files'         => 1,  // docs/*function_registry.json — rewritten in
                                                //   place, so the FILE must be group-writable
        'NCBI Taxonomy Images Cache'      => 1,  // images/ncbi_taxonomy (php downloads)
        'Wikimedia Images Cache'          => 1,  // images/wikimedia (php downloads)
        'Banner Images Directory'         => 1,  // images/banners — admin UI uploads/deletes
        'Organism Metadata Files'         => 1,  // organisms/*/organism.json — admin UI edits in place
    ];
    if (isset($writable[$name])) return 'writable';

    // Default: read-only served content (FASTA/genome/SQLite, the organism tree,
    // top-level images/, docs, data/tracks, jbrowse2/ app dir).
    return 'data';
}

/**
 * Plain statement of what a check_mode actually requires.
 *
 * Replaces the old "Should be: 644" column, which was a fossil of the exact-mode
 * checker: it told admins to make restricted data world-readable, and painted rows
 * red for modes that pass perfectly well by impact (660, 640, ...).
 */
function moop_permission_expectation(string $mode, string $type, bool $sensitive = false, bool $build_dir = false): string {
    $is_dir = ($type === 'directory');
    // Sensitivity is a separate axis from the check_mode — a path can be web-writable AND
    // hold credentials — so it is appended rather than switched on.
    $suffix = $sensitive ? '; holds credentials, so must not be readable by other users on the host' : '';
    switch ($mode) {
        case 'secret':
            return 'Readable by the web server; not accessible to any other user on the host';
        case 'writable':
            return ($is_dir
                ? 'Writable by the web server; SGID so new files inherit the group; not world-writable'
                : 'Writable by the web server; not world-writable; not executable') . $suffix;
        default:
            if ($is_dir && $build_dir) {
                // moop_permission_needs_build_write(): data the web server also builds into.
                return 'Writable by the web server (in-app builds create files here); SGID and the web '
                     . 'server group so new files inherit it; not world-writable' . $suffix;
            }
            return ($is_dir
                ? 'Readable and traversable by the web server; not world-writable'
                : 'Readable by the web server; not world-writable; not executable') . $suffix;
    }
}

/**
 * Every path any rule marks as credential-bearing, keyed by path.
 *
 * SINGLE SOURCE OF TRUTH for "does this hold secrets": mark a rule 'sensitive' and the
 * checker, the permissions page's fix commands, and the dashboard warning all follow.
 *
 * Before this existed the dashboard hardcoded `sudo chmod 2775` for every directory it
 * warned about — including the site-data backup, which holds users.json and secrets.php.
 * The app handed the admin a command that made its own credential store world-readable,
 * and re-handed it every time the directory looked unwritable. That is how it became 2775.
 */
function moop_permission_sensitive_paths($config, array $ctx): array {
    $paths = [];
    foreach (moop_build_permission_items($config, $ctx) as $item) {
        if (empty($item['sensitive'])) continue;
        foreach (($item['paths'] ?? []) as $p) {
            $p = rtrim((string)$p, '/');
            if ($p !== '') $paths[$p] = true;
        }
    }
    return $paths;
}

/**
 * The mode an admin should chmod a directory to: 2770 when credentials live in or under
 * it, 2775 otherwise. Never hardcode either number at a call site.
 *
 * A directory that merely CONTAINS a credential file counts: world-traverse on the parent
 * is what makes the file reachable in the first place.
 */
function moop_permission_dir_mode(string $dir, array $sensitive_paths): string {
    $dir = rtrim($dir, '/');
    if ($dir === '') return '2775';
    if (isset($sensitive_paths[$dir])) return '2770';
    foreach (array_keys($sensitive_paths) as $p) {
        if (strpos($p, $dir . '/') === 0) return '2770';
    }
    return '2775';
}

/**
 * Targeted remediation for the issues a check actually found.
 *
 * Deliberately NOT a blanket `chmod <required_perms>`: that is what the page used to
 * print, and it recommended 644 (world-readable) on restricted data — the exact stale
 * advice the impact rewrite removed. Only suggest what is actually wrong.
 *
 * @return list<string>
 */
function moop_permission_fix_commands(array $check, string $moop_owner): array {
    $path = (string)($check['path'] ?? '');
    if ($path === '') return [];

    $mode   = (string)($check['check_mode'] ?? 'data');
    $is_dir = (($check['type'] ?? 'file') === 'directory');
    $q      = escapeshellarg($path);
    $R      = $is_dir ? '-R ' : '';
    $bits   = octdec((string)($check['current_perms'] ?? '0'));
    $group  = (string)($check['required_group'] ?? '');
    $sensitive = !empty($check['sensitive']);
    $cmds   = [];

    // A wrong SELinux label cannot be fixed with chmod — say so first, it is the real gate.
    foreach (($check['issues'] ?? []) as $issue) {
        if (strpos((string)$issue, 'SELinux label') !== false) {
            $cmds[] = 'sudo scripts/fix_moop_selinux.sh   # label is the real gate — chmod will not help';
            break;
        }
    }

    if (empty($check['exists'])) {
        // A missing FILE has no group or mode to change: chgrp/chmod on it just fails.
        if (!$is_dir) return $cmds;
        $cmds[] = "sudo mkdir -p $q";
    }
    if ($mode === 'writable') {
        if ($group !== '' && (string)($check['current_group'] ?? '') !== $group) {
            $cmds[] = 'sudo chgrp ' . $R . escapeshellarg($group) . " $q";
        }
        if (empty($check['is_writable'])) {
            $cmds[] = $is_dir ? "sudo chmod -R g+rwX $q && sudo chmod g+s $q" : "sudo chmod g+rw $q";
        }
    } elseif ($mode === 'secret') {
        if (empty($check['is_readable'])) {
            $cmds[] = $is_dir ? "sudo chmod 2770 $q" : "sudo chmod 640 $q";
        }
    } else {
        if (empty($check['is_readable'])) $cmds[] = "sudo chmod {$R}g+rX $q";

        // Data directories the web server builds into (performPermissionCheck's
        // needs_build_write branch). DIRECTORIES only: `chmod -R 2775` would also mark
        // every genome, database and index file executable -- which is how 234 such
        // files got that way here.
        if ($is_dir && moop_permission_needs_build_write((string)($check['name'] ?? ''))) {
            if ($group !== '' && (string)($check['current_group'] ?? '') !== $group) {
                $cmds[] = 'sudo chgrp -R ' . escapeshellarg($group) . " $q";
            }
            if (empty($check['is_writable']) || ($bits & 02000) === 0) {
                $cmds[] = "sudo find $q -type d -exec chmod g+rwxs {} +";
            }
        }
    }

    // A path holding credentials that is open to `other`. Independent of check_mode: the
    // site-data backup is written by housekeeping AND holds users.json/secrets.php.
    //
    // 2770 for a directory, NOT 640 — which is what this used to print for every 'secret'
    // path regardless of type. `chmod 640 certs/` strips the traverse bit and locks the web
    // server out of the very keys it exists to read, so the advice broke the thing it was
    // fixing. 2770 keeps owner+group (the web server) working and drops world entirely.
    if (($sensitive || $mode === 'secret') && ($bits & 0007) !== 0) {
        $cmds[] = $is_dir ? "sudo chmod 2770 $q" : "sudo chmod 640 $q";
    }
    if (($bits & 0002) === 0002) $cmds[] = "sudo chmod {$R}o-w $q";
    if (!$is_dir && ($bits & 0111) !== 0) $cmds[] = "sudo chmod a-x $q";

    return $cmds;
}

/**
 * One command that clears every executable data file in the organism tree.
 *
 * The per-path fixes above are fine for one or two files, but this arrives in bulk: an
 * admin scp's in an organism whose BLAST databases were built elsewhere and the execute
 * bits come along for the ride. Nobody pastes 234 chmods.
 *
 * `-type f` is the whole point — the recursive form (`chmod -R 775`) is what CREATED this
 * problem, because -R hits files as well as directories. Directories keep their traverse
 * bit; files lose the exec bit they never needed.
 */
function moop_permission_fix_exec_files_command(string $organism_data): string {
    return 'sudo find ' . escapeshellarg($organism_data) . ' -type f -exec chmod a-x {} +';
}

/**
 * Collapse many failing checks into one entry per distinct problem.
 *
 * The permissions page used to render every failing path as its own block — 1,104
 * executable BLAST index files became 1,104 alerts, and each of 18 bad organism.json files
 * repeated the same grid, issue, fix and "Why". What an admin needs is "this problem, N
 * files, these organisms, one command".
 *
 * The key is the issue text with the octal mode stripped ("Marked executable (770)" and
 * "(775)" are one problem; the modes seen are kept in 'perms'). Organism is the first path
 * segment under $organism_data; paths outside it are bucketed under ''.
 *
 * @return array<int, array{issues: string[], count: int, perms: array<string,int>,
 *               by_organism: array<string, string[]>, first: array}>  biggest group first
 */
function moop_permission_consolidate(array $checks, string $organism_data = ''): array {
    $root   = rtrim($organism_data, '/') . '/';
    $groups = [];
    foreach ($checks as $c) {
        if (empty($c['issues'])) continue;
        $issues = array_map(fn($i) => preg_replace('/ \(\d{3,4}\)/', '', (string)$i), $c['issues']);
        $key    = implode("\n", $issues);
        $path   = (string)($c['path'] ?? '');
        $org    = '';
        if ($organism_data !== '' && strpos($path, $root) === 0) {
            $org = explode('/', substr($path, strlen($root)), 2)[0];
        }
        if (!isset($groups[$key])) {
            $groups[$key] = ['issues' => $issues, 'count' => 0, 'perms' => [], 'by_organism' => [], 'first' => $c, 'checks' => []];
        }
        $g = &$groups[$key];
        $g['count']++;
        $perm = (string)($c['current_perms'] ?? '');
        if ($perm !== '') $g['perms'][$perm] = ($g['perms'][$perm] ?? 0) + 1;
        $g['by_organism'][$org][] = $path;
        $g['checks'][] = $c;
        unset($g);
    }
    $groups = array_values($groups);
    usort($groups, fn($a, $b) => $b['count'] <=> $a['count']);
    return $groups;
}

/**
 * Per-path fix commands for many checks, merged so the same command over N paths is ONE
 * command naming N paths (`sudo chmod a-x 'a' 'b' 'c'`), not N lines. A command is merged
 * only when the path is its last argument and appears exactly once; anything else (the
 * `&&` pairs, the SELinux script) is kept verbatim and de-duplicated.
 *
 * @return string[]
 */
function moop_permission_merged_fix_commands(array $checks, string $moop_owner): array {
    $merged = [];   // prefix => [quoted paths]
    $order  = [];   // first-seen order across merged and verbatim commands
    foreach ($checks as $c) {
        $q = escapeshellarg((string)($c['path'] ?? ''));
        foreach (moop_permission_fix_commands($c, $moop_owner) as $cmd) {
            $tail = ' ' . $q;
            if (substr($cmd, -strlen($tail)) === $tail && substr_count($cmd, $q) === 1) {
                $prefix = substr($cmd, 0, -strlen($tail));
                if (!isset($merged[$prefix])) { $merged[$prefix] = []; $order[] = ['m', $prefix]; }
                $merged[$prefix][$q] = true;
            } elseif (!in_array(['v', $cmd], $order, true)) {
                $order[] = ['v', $cmd];
            }
        }
    }
    $out = [];
    foreach ($order as [$kind, $val]) {
        $out[] = $kind === 'v' ? $val : $val . ' ' . implode(' ', array_keys($merged[$val]));
    }
    return $out;
}

/**
 * Is SELinux in enforcing mode? (Cached; one getenforce per process.)
 * When enforcing, the SELinux label — not the Unix mode — is what actually decides
 * whether httpd_t can write. is_writable() sees only DAC, so a dir can be
 * is_writable()==true yet unwritable by php-fpm (the §O "false-green" trap).
 */
function moop_selinux_enforcing(): bool {
    static $enf = null;
    if ($enf !== null) return $enf;
    // Read the kernel state directly — PATH-independent. php-fpm runs with a restricted
    // PATH (often no /usr/sbin, where getenforce lives), so shell_exec('getenforce') would
    // return empty under the web server and silently disable the label check.
    $f = @file_get_contents('/sys/fs/selinux/enforce');
    if ($f !== false && $f !== '') return $enf = (trim($f) === '1');
    // Fallback: getenforce by absolute path.
    foreach (['/usr/sbin/getenforce', '/sbin/getenforce'] as $bin) {
        if (is_executable($bin)) {
            $out = @trim((string) shell_exec(escapeshellarg($bin) . ' 2>/dev/null'));
            return $enf = (strcasecmp($out, 'Enforcing') === 0);
        }
    }
    return $enf = false;
}

/**
 * SELinux *type* label of a path (e.g. httpd_sys_rw_content_t), or null if SELinux
 * context is unavailable. Uses `ls -dZ` — PHP has no native SELinux API.
 */
function moop_selinux_type(string $path): ?string {
    $out = [];
    @exec('ls -dZ ' . escapeshellarg($path) . ' 2>/dev/null', $out);
    if (empty($out[0])) return null;
    // context: user_u:object_r:<type>:s0
    return preg_match('/:([a-z0-9_]+_t):/', $out[0], $m) ? $m[1] : null;
}

/**
 * Collapse a per-path check name into a category so findings aggregate:
 * one "Sequence files (FASTA)" finding, not 233. Fixed rules are their own category.
 */
function moop_permission_category(string $name): string {
    if (str_starts_with($name, 'FASTA File:'))            return 'Sequence files (FASTA)';
    if (str_starts_with($name, 'Assembly Subdirectory:')) return 'Assembly directories';
    if (str_starts_with($name, 'Gene Set Subdirectory:')) return 'Gene-set directories';
    if ($name === 'Organism Directory')                   return 'Organism directories';
    return $name;
}

/**
 * Is this a data-TREE path (organism/assembly/gene-set/genome/jbrowse/tracks)?
 * Used to soften the severity of "not writable": the web only writes here during
 * occasional admin builds (BLAST index / rename), which are run from the compute
 * server anyway — so it is a future-build concern (medium), not a live breakage.
 */
function moop_permission_is_data_tree(string $name): bool {
    if (str_starts_with($name, 'Assembly Subdirectory:')) return true;
    if (str_starts_with($name, 'Gene Set Subdirectory:')) return true;
    return in_array($name, [
        'Organism Data Directories', 'Organism Directory', 'Genome Data Directory',
        'Track Data Directory',
    ], true);
}

/**
 * Does the WEB SERVER build things inside this directory? If so it needs write on the
 * DIRECTORY itself — makeblastdb, samtools faidx and assembly rename all create new
 * files, and creating a file needs write on its parent, not on the file.
 *
 * Distinct from moop_permission_is_data_tree(), which answers "is this bulk data?" and is
 * used to soften severity. The two questions look alike and are not: data/tracks IS a data
 * tree but is read-only by design (verified 2026-07-16 — not one apache-owned file in it),
 * so asking it to be writable is a false alarm. Reusing the other predicate here flagged
 * exactly that.
 */
function moop_permission_needs_build_write(string $name): bool {
    if (str_starts_with($name, 'Assembly Subdirectory:')) return true;
    if (str_starts_with($name, 'Gene Set Subdirectory:')) return true;
    return in_array($name, ['Organism Data Directories', 'Organism Directory'], true);
}

/**
 * Evidence that the web server has WRITTEN into a directory we classify read-only.
 *
 * Why this exists: the writable allowlist in moop_permission_check_mode() is the ONLY
 * thing linking "the app writes here" to "check the label here". It is hand-maintained,
 * so a missing entry fails silently — the label stays read-only, no label check runs, and
 * the feature simply stops. That is not hypothetical: banner upload was dead for three
 * days in July 2026 because images/banners was classified read-only, so nothing checked it.
 *
 * Files OWNED BY THE WEB USER are hard evidence the app writes somewhere the allowlist
 * does not know about. It is only evidence, not proof of a fault — the files may equally
 * be leftovers from a retired feature — so this reports the ambiguity for a human rather
 * than guessing.
 *
 * Prunes any path carrying its own writable rule: images/wikimedia lives under images/,
 * and flagging the parent for its own cache subdir would be a false alarm.
 *
 * @param  list<string> $prune_paths absolute paths to skip (the writable rules' own paths)
 * @return list<string> up to $limit offending paths; empty means no evidence
 */
/**
 * The rule for one organism directory (organisms/{Organism}/).
 *
 * One definition, used by the full scan above AND by the Organism Setup Checklist, which
 * checks each organism directory live. The checklist used to carry its own copy of this
 * judgement -- writable / SGID / group -- while this scan checked readable / world-writable
 * / writable, so each reported problems the other could not see.
 */
function moop_permission_organism_dir_rule(string $web_group): array {
    return [
        'name' => 'Organism Directory',
        'type' => 'directory',
        'required_perms' => '2775',
        'required_group' => $web_group,
        'reason' => 'SGID required for assembly rename operations',
        'why_write' => 'Web server needs to rename/move assembly subdirectories',
    ];
}

function moop_web_owned_evidence(string $dir, string $web_user, array $prune_paths = [], int $limit = 3): array {
    if ($web_user === '' || !is_dir($dir)) return [];

    $dir = rtrim($dir, '/');
    $cmd = 'find ' . escapeshellarg($dir) . ' -xdev';
    foreach ($prune_paths as $p) {
        $p = rtrim((string) $p, '/');
        // Only prune things actually inside $dir; a sibling rule is irrelevant here.
        if ($p === '' || strpos($p, $dir . '/') !== 0) continue;
        $cmd .= ' -path ' . escapeshellarg($p) . ' -prune -o';
    }
    $cmd .= ' -user ' . escapeshellarg($web_user) . ' -print 2>/dev/null';

    $out = [];
    @exec($cmd . ' | head -n ' . (int) $limit, $out);
    return array_values(array_filter(array_map('trim', $out), fn($s) => $s !== ''));
}

/**
 * The web user's numeric [uid, gid], either null when it cannot be resolved. posix_* when
 * the extension is loaded (it is not in this host's CLI PHP), else `id -u` / `getent group`.
 */
function moop_permission_web_ids(string $web_user, string $web_group): array {
    static $memo = [];
    $key = "$web_user:$web_group";
    if (isset($memo[$key])) return $memo[$key];
    $uid = null;
    $gid = null;
    if (function_exists('posix_getpwnam')) {
        $pw = $web_user !== '' ? @posix_getpwnam($web_user) : false;
        if ($pw !== false) $uid = $pw['uid'];
        $gr = $web_group !== '' ? @posix_getgrnam($web_group) : false;
        if ($gr !== false) $gid = $gr['gid'];
    } else {
        $o = []; if ($web_user !== '') @exec('id -u ' . escapeshellarg($web_user) . ' 2>/dev/null', $o);
        if (!empty($o[0]) && is_numeric(trim($o[0]))) $uid = (int)trim($o[0]);
        $o = []; if ($web_group !== '') @exec('getent group ' . escapeshellarg($web_group) . ' 2>/dev/null', $o);
        if (!empty($o[0])) { $p = explode(':', $o[0]); if (isset($p[2])) $gid = (int)$p[2]; }
    }
    return $memo[$key] = [$uid, $gid];
}

/**
 * Could the web user write $path, judged from its mode bits and the web user's numeric ids --
 * the same predicate as setup-check.php::webCanWrite(). Not is_writable(): from the CLI that
 * answers for the shell user, not the web server. Unresolvable ids => false (do not guess).
 */
function moop_permission_web_can_write(string $path, string $web_user, string $web_group): bool {
    $st = @stat($path);
    if ($st === false) return false;
    [$uid, $gid] = moop_permission_web_ids($web_user, $web_group);
    $m = $st['mode'];
    return ($uid !== null && $st['uid'] === $uid && ($m & 0200))
        || ($gid !== null && $st['gid'] === $gid && ($m & 0020))
        || ($m & 0002);
}

function performPermissionCheck($path, $item, $web_group = 'www-data') {
    $mode = moop_permission_item_mode($item);
    $sensitive = !empty($item['sensitive']);
    $result = [
        'name' => $item['name'],
        'path' => $path,
        'exists' => file_exists($path),
        'type' => $item['type'],
        'required_perms' => $item['required_perms'] ?? '',
        'required_group' => $item['required_group'] ?? $web_group,
        'reason' => $item['reason'] ?? '',
        'why_write' => $item['why_write'] ?? '',
        'sticky_bit' => $item['sticky_bit'] ?? false,
        'check_mode' => $mode,
        'sensitive' => $sensitive,
        'category' => moop_permission_category($item['name']),
        'severity' => 'low',
        'issues' => [],
    ];

    // A cache the web writes the first time it is needed is not missing before then: on a new
    // site (cuttingclass, 2026-11-05) .gene_set_identity.json does not exist until some page
    // resolves a gene set, and this used to report it -- with chgrp/chmod advice for a file
    // that is not there. Its directory is checked by its own rule.
    if (!$result['exists'] && !empty($item['created_on_demand'])) {
        $result['note'] = 'Not created yet -- the site writes it the first time it is needed';
        return $result;
    }
    if (!$result['exists']) {
        $result['issues'][] = 'Path does not exist';
        $result['severity'] = 'medium';
        return $result;
    }

    $perms_full = substr(sprintf('%o', fileperms($path)), -4);
    // Remove leading zero for comparison (0664 -> 664, 02775 -> 2775)
    $perms = ltrim($perms_full, '0') ?: '0';
    $mode_bits = octdec($perms_full) & 07777; // numeric perm bits for bit tests
    $file_uid = fileowner($path);
    $file_gid = filegroup($path);
    $owner = 'unknown';
    $group = 'unknown';
    if (function_exists('posix_getpwuid')) {
        $pw = posix_getpwuid($file_uid);
        if ($pw) { $owner = $pw['name']; }
    }
    if (function_exists('posix_getgrgid')) {
        $gr = posix_getgrgid($file_gid);
        if ($gr) { $group = $gr['name']; }
    }
    // Fallback: use stat command if posix not available
    if ($owner === 'unknown' || $group === 'unknown') {
        $stat_out = [];
        @exec("stat -c '%U:%G' " . escapeshellarg($path) . " 2>/dev/null", $stat_out);
        if (!empty($stat_out[0])) {
            $parts = explode(':', $stat_out[0]);
            if ($owner === 'unknown' && !empty($parts[0])) { $owner = $parts[0]; }
            if ($group === 'unknown' && !empty($parts[1])) { $group = $parts[1]; }
        }
    }

    $result['current_perms'] = $perms;
    $result['current_owner'] = $owner;
    $result['current_group'] = $group;
    $result['is_readable'] = is_readable($path);
    $result['is_writable'] = is_writable($path);

    $rank = ['low' => 1, 'medium' => 2, 'high' => 3];
    $sev  = 'low';
    $bump = function (string $s) use (&$sev, $rank) { if ($rank[$s] > $rank[$sev]) $sev = $s; };

    $world_writable = ($mode_bits & 0002) === 0002;
    $any_exec       = ($mode_bits & 0111) !== 0;
    $world_any      = ($mode_bits & 0007) !== 0;

    if ($mode === 'data') {
        // Read-only data the web serves. World-readability is NOT required.
        if (!$result['is_readable']) {
            $result['issues'][] = "Not readable by the web server ($web_group) — BLAST and sequence views will fail";
            $bump('high');
        }
        if ($world_writable) {
            $result['issues'][] = "World-writable ($perms) — any user on the host can overwrite it";
            $bump('high');
        }
        if ($any_exec && $result['type'] !== 'directory') {
            // Directories legitimately carry the traverse (x) bit; only flag executable FILES.
            $result['issues'][] = "Marked executable ($perms) — data files should not be executable";
            $bump('medium');
        }
        // Data-tree DIRECTORIES must stay web-writable even though their FILES need not be:
        // makeblastdb and samtools faidx create NEW files, which needs write on the
        // directory. Nothing checked this until 2026-07-16 — 'data' mode tested readable /
        // world-writable / exec and stopped, so 22 assembly dirs sat at 2755 (group r-x, no
        // write) with the dashboard reporting a clean bill of health while every in-app index
        // build there would fail. moop_permission_is_data_tree() was written for exactly this
        // ("future-build concern, medium — not live breakage") but was only ever wired into
        // the 'writable' branch, which these never reach.
        if ($result['type'] === 'directory'
            && moop_permission_needs_build_write($item['name'])
            && !$result['is_writable']) {
            $result['issues'][] = "Not writable by the web server ($web_group) — in-app builds"
                . ' here (Build BLAST Index, samtools faidx, assembly rename) will fail';
            $bump('medium');
        }
        // ...and what it builds must stay readable to the next tool along. The web server
        // and CLI scripts both create files in these directories; SGID makes every new
        // file inherit the directory's group instead of its creator's. The rules always
        // SAID this ('SGID required for assembly rename operations') but only the
        // 'writable' branch ever checked it, and these directories are 'data' -- so it was
        // enforced only by the Organism Setup Checklist's private copy of the rule.
        // (SGID on a DIRECTORY is not what the SCAP baseline's unauthorized-SGID rule is
        // about -- that one audits SGID executables.)
        if ($result['type'] === 'directory' && moop_permission_needs_build_write($item['name'])) {
            $want_group = $item['required_group'] ?? $web_group;
            if (($mode_bits & 02000) === 0) {
                $result['issues'][] = "Missing the SGID bit ($perms) — files built here will not inherit the $want_group group";
                $bump('medium');
            }
            if ($group !== $want_group) {
                $result['issues'][] = "Group is $group, should be $want_group — files built here inherit the wrong group";
                $bump('medium');
            }
        }
        // A tree the web server must NOT be able to write (jbrowse2/: JavaScript every visitor's
        // browser runs). 'data' mode only ever asked "can the web READ it", so jbrowse2/ sat at
        // 2775 group apache -- web-writable by its mode bits -- and passed (found 2026-10-20).
        // The SELinux label happened to block the write on this host; on Debian nothing would.
        // Predicted from mode bits + the web user's numeric ids, never is_writable() (CLI = smr).
        if (!empty($item['must_not_be_web_writable'])
            && moop_permission_web_can_write($path, (string)($item['_web_user'] ?? ''), $web_group)) {
            $result['issues'][] = "Writable by the web server ($perms) — this tree must be read-only to it;"
                . ' remove group write (chmod g-w) so a write bug cannot plant code here';
            $bump('medium');
        }
        // Does the web server write here despite being classified read-only? Skip the data
        // trees (organisms/, data/tracks): those ARE web-written by design and are only
        // 'data' here because their FILES need not be writable — see moop_permission_check_mode.
        if ($result['type'] === 'directory' && !moop_permission_is_data_tree($item['name'])) {
            $evidence = moop_web_owned_evidence($path, (string) ($item['_web_user'] ?? ''), $item['prune_paths'] ?? []);
            if ($evidence) {
                $result['issues'][] = 'Contains file(s) owned by the web server ('
                    . ($item['_web_user'] ?? '?') . ') — e.g. ' . $evidence[0]
                    . '. This path is classified read-only, so nothing here checks its SELinux'
                    . ' label. Either it belongs in the writable set, or these are leftovers'
                    . ' from a retired feature and should be chowned back.';
                $bump('medium');
            }
        }
    } elseif ($mode === 'secret') {
        if (!$result['is_readable']) {
            $result['issues'][] = "Not readable by the web server — JWT signing/verification will fail";
            $bump('high');
        }
    } else { // 'writable'
        // Under enforcing SELinux the LABEL decides writability, not the Unix mode —
        // is_writable() below sees only DAC and would false-green a wrong label.
        if (moop_selinux_enforcing()) {
            $type = moop_selinux_type($path);
            if ($type !== null && $type !== 'httpd_sys_rw_content_t') {
                $result['issues'][] = "SELinux label is '$type' — php-fpm (httpd_t) cannot write here regardless of Unix perms; needs httpd_sys_rw_content_t (see docs/SELINUX_AND_HARDENING.md / scripts/fix_moop_selinux.sh)";
                $bump('high');
            }
        }
        if (!$result['is_writable']) {
            $is_tree = moop_permission_is_data_tree($item['name']);
            $result['issues'][] = "Not writable by the web server ($web_group)"
                . ($is_tree ? ' — admin builds/renames into this tree will fail' : ' — admin saves/logging/caching here will fail');
            $bump($is_tree ? 'medium' : 'high');
        }
        if (isset($item['required_group']) && $group !== $item['required_group']) {
            $result['issues'][] = "Group is $group, should be " . $item['required_group'] . ' — new files here inherit the wrong group';
            $bump('medium');
        }
        if ($world_writable) {
            $result['issues'][] = "World-writable ($perms)";
            $bump('high');
        }
        if ($any_exec && $result['type'] !== 'directory') {
            // Same rule as the 'data' branch: directories legitimately carry the traverse (x)
            // bit, files never do. A file that is BOTH web-writable and executable is strictly
            // worse than a read-only one, so this matters more here, not less.
            $result['issues'][] = "Marked executable ($perms) — data files should not be executable";
            $bump('medium');
        }
    }

    // Credentials must not be readable by other users on the host.
    //
    // Deliberately OUTSIDE the mode branches, because sensitivity is a SEPARATE AXIS from
    // writability. The site-data backup directory holds users.json and secrets.php *and* is
    // rewritten by housekeeping, so it is 'writable' and secret at the same time — and the
    // 'writable' branch tests only world-WRITE (0002), never world-READ. That is exactly why
    // a mode 664 users.json full of bcrypt hashes passed this checker clean: no rule covered
    // the file, and the mode that did cover its directory could not see the problem.
    if ($sensitive && $world_any) {
        $result['issues'][] = "Readable by other users on the host ($perms) — this path holds credentials "
            . "and must not be accessible to `other`";
        $bump('high');
    }

    $result['severity'] = empty($result['issues']) ? 'low' : $sev;
    return $result;
}

/**
 * Build the list of fixed permission rules (directories + specific files).
 *
 * @param ConfigManager $config
 * @param array $ctx  ['web_group' => string, 'moop_owner' => string, 'metadata_path' => string,
 *                     'organism_data' => string, 'cache_path' => string, 'site_path' => string,
 *                     'absolute_images_path' => string, 'docs_path' => string]
 */
function moop_build_permission_items($config, array $ctx): array {
    $web_group            = $ctx['web_group'];
    $moop_owner           = $ctx['moop_owner'];
    $metadata_path        = $ctx['metadata_path'];
    $organism_data        = $ctx['organism_data'];
    $cache_path           = $ctx['cache_path'];
    $site_path            = $ctx['site_path'];
    $absolute_images_path = $ctx['absolute_images_path'];
    $docs_path            = $ctx['docs_path'];
    $site_data_path       = $ctx['site_data_path'] ?? '';

    return [
        // Site Configuration Files - Require Write
        [
            'name' => 'Site Configuration Files',
            'description' => 'Site configuration files edited through admin interface',
            'type' => 'file',
            'paths' => [
                $config->getPath('root_path') . '/' . $config->getString('site') . '/config/config_editable.json',
            ],
            'required_perms' => '664',
            'required_owner' => $moop_owner,
            'required_group' => $web_group,
            'reason' => 'Site configuration is edited by admins through the web interface',
            'why_write' => 'Admin interface needs to save changed site settings (title, email, etc.)',
        ],

        // Metadata Configuration Files - Require Write
        [
            'name' => 'Metadata Configuration Files',
            'description' => 'JSON configuration files for annotations, taxonomy, and groups',
            'type' => 'file',
            'paths' => [
                $metadata_path . '/annotation_config.json',
                $metadata_path . '/taxonomy_tree_config.json',
                $metadata_path . '/group_descriptions.json',
                $metadata_path . '/organism_assembly_groups.json',
                // Admin-editable through Manage Glossary, so the web server writes it.
                // Absent here — and therefore unchecked — until 2026-08-04.
                $metadata_path . '/glossary.json',
                // Written by admin/api/dismiss_group_suggestion.php when a curated
                // group is deliberately allowed to differ from the taxonomy tree.
                // Seeded from .example by setup.php: a MISSING path is reported as a
                // medium issue here, so it must exist rather than appear on first use.
                $metadata_path . '/group_taxon_exceptions.json',
                // Admin -> News (lib/home_panel.php). Optional: only sites showing news have it,
                // so it is checked once it exists rather than reported missing everywhere.
                ...array_filter([$metadata_path . '/news.json'], 'file_exists'),
            ],
            'required_perms' => '664',
            'required_owner' => $moop_owner,
            'required_group' => $web_group,
            'reason' => 'Configuration files are edited by admins and read by the web server',
            'why_write' => 'Admin interface needs to modify these files when you change settings',
        ],

        // Site Data Backup — the housekeeping snapshot writes here every run.
        //
        // This had NO rule at all until 2026-08-04, and the cost was exactly what §11
        // predicts: metadata/glossary.json in the backup was mode 640 owned by smr while
        // housekeeping runs as apache, so every snapshot from 2026-07-23 onward failed to
        // write it and reported success anyway. Twelve days of Manage Glossary edits were
        // never backed up, and nothing on this page could have said so, because the
        // directory the backup lives in was not among the things it looks at.
        //
        // scripts/fix_moop_selinux.sh ALREADY labels this path — so the SELinux half was
        // covered and the ownership half was not, which is why the failure was invisible
        // rather than loud. A correct label on an unwritable file looks fine from every
        // angle except the one that matters.
        [
            'name' => 'Site Data Backup Directory',
            'description' => 'Where housekeeping snapshots config, metadata and user accounts',
            'type' => 'directory',
            'sensitive' => true,   // holds users.json (bcrypt hashes) and config/secrets.php
            'paths' => array_values(array_filter([$site_data_path])),
            // 2770, NOT 2775. This field drives no logic (nothing reads required_perms — see
            // moop_permission_fix_commands), but admins read it and act on it, and the value
            // here said 2775 on a directory whose own description says it holds user accounts.
            // housekeeping_snapshot_site_data() creates this directory 0750; 2775 was never
            // the intent, it was advice drift.
            'required_perms' => '2770',
            // No required_owner: the web server CREATES these files, so apache owning
            // them is correct, not a fault. The writable branch does not evaluate
            // required_owner anyway — it checks is_writable, the SELinux label,
            // required_group and world-writable — so asserting an owner here would
            // be inert today and wrong the day it stopped being inert.
            'required_group' => $web_group,
            'reason' => 'Housekeeping copies site data here on every run',
            'why_write' => 'The snapshot task writes config, metadata and organism.json files into this directory',
        ],

        [
            'name' => 'Site Data Backup Files',
            'description' => 'The snapshot copies themselves — overwritten in place on each run',
            'type' => 'file',
            'paths' => $site_data_path === '' ? [] : array_values(array_filter([
                $site_data_path . '/metadata/annotation_config.json',
                $site_data_path . '/metadata/organism_assembly_groups.json',
                $site_data_path . '/metadata/taxonomy_tree_config.json',
                $site_data_path . '/metadata/group_descriptions.json',
                $site_data_path . '/metadata/glossary.json',
                $site_data_path . '/config/config_editable.json',
            ], 'file_exists')),
            'required_perms' => '664',
            // No required_owner: the web server CREATES these files, so apache owning
            // them is correct, not a fault. The writable branch does not evaluate
            // required_owner anyway — it checks is_writable, the SELinux label,
            // required_group and world-writable — so asserting an owner here would
            // be inert today and wrong the day it stopped being inert.
            'required_group' => $web_group,
            'reason' => 'Each is rewritten in place by the snapshot, not recreated',
            'why_write' => 'The snapshot overwrites these files; if one is not writable the backup silently stops updating it',
        ],

        // Taxonomy Lineage Cache - Write Required
        [
            'name' => 'Taxonomy Lineage Cache',
            'description' => 'Permanent per-organism NCBI lineage cache; written by cache refresh and taxonomy tree generation',
            'type' => 'file',
            'paths' => [
                $metadata_path . '/taxonomy_lineage_cache.json',
            ],
            'required_perms' => '664',
            'required_owner' => $moop_owner,
            'required_group' => $web_group,
            'reason' => 'Written by background cache refresh process (apache) and admin taxonomy tree page',
            'why_write' => 'Cache refresh and "Rebuild Tree" store NCBI lineage data here so subsequent runs need no network calls',
        ],

        // Metadata Directory - SGID for Group Assignment
        [
            'name' => 'Metadata Directory',
            'description' => 'Parent directory for all configuration files',
            'type' => 'directory',
            'paths' => [$metadata_path],
            'required_perms' => '2775',
            'required_owner' => $moop_owner,
            'required_group' => $web_group,
            'reason' => 'SGID (Set-Group-ID) bit (shown as \'s\' in permissions) ensures new files automatically get ' . $web_group . ' as group',
            'why_write' => 'Web server needs to create/write files here. SGID ensures group is always ' . $web_group . ' without manual fixes',
            'sgid_bit' => true,
        ],

        // Content pages (Admin -> Manage Pages, lib/content_pages.php). Created on the first save,
        // so it is checked only once it exists: a missing directory is not a fault, it is a site
        // with no pages yet (the save reports, rather than hides, a failure to create it).
        [
            'name' => 'Content Pages Directory',
            'description' => 'Pages written on Admin -> Manage Pages, one file each',
            'type' => 'directory',
            'paths' => array_values(array_filter([$metadata_path . '/pages'], 'is_dir')),
            'required_perms' => '2775',
            'required_owner' => $moop_owner,
            'required_group' => $web_group,
            'reason' => 'Admins write pages here from the web',
            'why_write' => 'Manage Pages saves, replaces and deletes page files here',
            'sgid_bit' => true,
        ],
        // Same shape: checked once it exists (a one-language site never creates it).
        [
            'name' => 'Translations Directory',
            'description' => 'Interface text in other languages, saved on Admin -> Manage Translations',
            'type' => 'directory',
            'paths' => array_values(array_filter([$metadata_path . '/translations'], 'is_dir')),
            'required_perms' => '2775',
            'required_owner' => $moop_owner,
            'required_group' => $web_group,
            'reason' => 'Admins save translations here from the web',
            'why_write' => 'Manage Translations rewrites one catalog file per language here',
            'sgid_bit' => true,
        ],

        // Organism Directories
        [
            'name' => 'Organism Data Directories',
            'description' => 'Parent directory and subdirectories for all organisms',
            'type' => 'directory',
            'paths' => [
                $organism_data,
            ],
            'required_perms' => '2775',
            'required_owner' => $moop_owner,
            'required_group' => $web_group,
            'reason' => 'SGID (Set-Group-ID) bit ensures new files automatically get ' . $web_group . ' as group',
            'why_write' => 'Web server needs to read databases, organism.json files, and RENAME/MOVE assembly subdirectories during admin operations',
            'sgid_bit' => true,
        ],

        // Organism.json Files - Require Write
        [
            'name' => 'Organism Metadata Files',
            'description' => 'JSON files describing each organism (genus, species, images, etc.)',
            'type' => 'file_pattern',
            'pattern' => $organism_data . '/*/organism.json',
            'required_perms' => '664',
            'required_owner' => $moop_owner,
            'required_group' => $web_group,
            'reason' => 'Edited by admin interface, read by web server',
            'why_write' => 'Admin can update organism metadata (descriptions, images, feature types)',
        ],

        // Organism Cache File - Write Required
        [
            'name' => 'Organism Cache File',
            'description' => 'JSON cache of all organism metadata, written by background cache refresh process',
            'type' => 'file',
            'paths' => [
                moop_organism_cache_file(),
            ],
            'required_perms' => '664',
            'required_owner' => $moop_owner,
            'required_group' => $web_group,
            'reason' => 'Written by background cache refresh process run as web server user',
            'created_on_demand' => true,
            'why_write' => 'The "Update Cache" background process (run as apache) must be able to overwrite this file',
        ],

        // Gene Set Identity Cache - Write Required
        [
            'name' => 'Gene Set Identity Cache',
            'description' => 'JSON cache of genome/gene_set ids and names, so resolving access does not open every organism database',
            'type' => 'file',
            // require_once, not an assumption: this file is also loaded by the DETACHED
            // background housekeeping process, whose include set is narrower than an admin
            // request's. On the web functions_access.php had already pulled this in, so the
            // call resolved and the rule looked fine; in the background it threw
            // "Call to undefined function", housekeeping's per-task try/catch swallowed it
            // into the root-only php-fpm log, and the dashboard silently kept serving a
            // 25-hour-old summary while the Permission Manager page reported 0 issues.
            'paths' => [
                (function () {
                    require_once __DIR__ . '/gene_set_identity.php';
                    return moop_gene_set_identity_file();
                })(),
            ],
            'required_perms' => '664',
            'required_owner' => $moop_owner,
            'required_group' => $web_group,
            'reason' => 'Rewritten by any web request whose organism database has changed',
            'created_on_demand' => true,
            'why_write' => 'getAccessibleGeneSets() (every tool page) refreshes this when an organism.sqlite mtime/size changes',
        ],

        // Cache Directory - Write Required. With cache_path unset it is organisms/.cache
        // (moop_cache_root()), which housekeeping creates -- not missing before then.
        [
            'name' => 'Cache Directory',
            'description' => 'Directory for generated caches (organism scan, annotation counts, chromosome names, annotated feature types). All contents are regenerable.',
            'type' => 'directory',
            'paths' => [$cache_path !== '' ? $cache_path : rtrim($organism_data, '/') . '/.cache'],
            'created_on_demand' => $cache_path === '',
            'required_perms' => '2775',
            'required_owner' => 'apache',
            'required_group' => $web_group,
            'reason' => 'SGID bit forces new cache files to group ' . $web_group . ' so both php-fpm (apache) and CLI scripts (in group ' . $web_group . ') can read and write them',
            'why_write' => 'Web server writes caches here; keeping them outside organisms/ lets that data tree stay read-only',
            'sgid_bit' => true,
        ],

        // Temp Directory - Write Required (lib/temp_dir.php). Checked once it exists; until then
        // MOOP uses the system temp dir. Sensitive: it holds users' query sequences and results,
        // some from restricted assemblies, so nobody outside apache's group may read it.
        [
            'name' => 'Temp Directory',
            'description' => 'BLAST results, sequence lists and primer/alignment inputs while a request runs. Removed after use; housekeeping clears anything over a day old.',
            'type' => 'directory',
            'paths' => (is_dir($ctx['temp_path'] ?? '') ? [$ctx['temp_path']] : []),
            'required_perms' => '2770',
            'required_owner' => 'apache',
            'required_group' => $web_group,
            'reason' => 'Kept off the small /tmp volume, on the disk that holds the web root; hidden (leading dot), so nginx never serves it',
            'why_write' => 'Every BLAST search, Primer BLAST/Maker run and MAFFT alignment writes its temp files here',
            'sgid_bit' => true,
            'sensitive' => true,
        ],

        // Database Files - Read Only
        [
            'name' => 'SQLite Database Files',
            'description' => 'Database files containing feature, annotation, and genome data',
            'type' => 'file_pattern',
            'pattern' => $organism_data . '/*/organism.sqlite',
            'required_perms' => '644',
            'required_owner' => $moop_owner,
            'required_group' => $web_group,
            'reason' => 'Web server reads data; the app opens every SQLite connection read-only (PDO::SQLITE_OPEN_READONLY), so these must be readable but never need to be web-writable',
        ],

        // Logs Directory - Write Required
        [
            'name' => 'Logs Directory',
            'description' => 'Application log files for debugging and monitoring',
            'type' => 'directory',
            'paths' => [$site_path . '/logs'],
            // 2770 + sensitive since 2026-12-02: error.log and login_attempts.json name visitors'
            // addresses and usernames. Before, a world-readable file here was never flagged
            // (login_attempts.json sat at 644 on all 3 sites until 2026-11-25).
            'required_perms' => '2770',
            'required_owner' => $moop_owner,
            'required_group' => $web_group,
            'reason' => 'SGID (Set-Group-ID) bit ensures new log files automatically get ' . $web_group . ' as group',
            'why_write' => 'Web server writes error and debug logs here',
            'sgid_bit' => true,
            'sensitive' => true,
        ],

        // Images Directory - Write for Uploads
        [
            'name' => 'Images Directory',
            'description' => 'Organism images and banners displayed on web pages',
            'type' => 'directory',
            'paths' => [$absolute_images_path],
            'required_perms' => '2775',
            'required_owner' => $moop_owner,
            'required_group' => $web_group,
            'reason' => 'SGID (Set-Group-ID) bit ensures new image files automatically get ' . $web_group . ' as group',
            'why_write' => 'Admin may upload new organism images via web interface',
            'sgid_bit' => true,
        ],

        // NCBI Taxonomy Images Cache - Write for Downloaded Images
        [
            'name' => 'NCBI Taxonomy Images Cache',
            'description' => 'Cached images downloaded from NCBI taxonomy database',
            'type' => 'directory',
            'paths' => [$absolute_images_path . '/ncbi_taxonomy'],
            'required_perms' => '2775',
            'required_owner' => $moop_owner,
            'required_group' => $web_group,
            'reason' => 'SGID (Set-Group-ID) bit ensures downloaded taxonomy images automatically get ' . $web_group . ' as group',
            'why_write' => 'Web server downloads and caches organism images from NCBI when generating taxonomy tree',
            'sgid_bit' => true,
        ],

        // Wikimedia Images Cache - Write for Downloaded Images (docs/SELINUX_AND_HARDENING.md §55)
        [
            'name' => 'Wikimedia Images Cache',
            'description' => 'Cached organism images downloaded from Wikipedia/Wikimedia',
            'type' => 'directory',
            'paths' => [$absolute_images_path . '/wikimedia'],
            'required_perms' => '2775',
            'required_owner' => $moop_owner,
            'required_group' => $web_group,
            'reason' => 'SGID (Set-Group-ID) bit ensures downloaded Wikipedia images automatically get ' . $web_group . ' as group',
            'why_write' => 'php-fpm (apache) downloads and caches organism images from Wikimedia here — needs httpd_sys_rw_content_t',
            'sgid_bit' => true,
        ],

        // Banner Images Directory - Write for Upload/Delete
        [
            'name' => 'Banner Images Directory',
            'description' => 'Banner images managed through site configuration interface',
            'type' => 'directory',
            'paths' => [$absolute_images_path . '/banners'],
            'required_perms' => '2775',
            'required_owner' => $moop_owner,
            'required_group' => $web_group,
            'reason' => 'SGID (Set-Group-ID) bit ensures new banner files automatically get ' . $web_group . ' as group',
            'why_write' => 'Web server uploads new banners and deletes old ones through admin interface. Existing files also need 664 permissions.',
            'sgid_bit' => true,
        ],

        // Genome Data Directory
        [
            'name' => 'Genome Data Directory',
            'description' => 'Reference genomes and annotations per organism/assembly',
            'type' => 'directory',
            'paths' => [$config->getPath('genomes_directory')],
            'required_perms' => '2775',
            'required_owner' => $moop_owner,
            'required_group' => $web_group,
            'reason' => 'SGID (Set-Group-ID) bit ensures new genome files automatically get ' . $web_group . ' as group',
            'why_write' => 'Web server reads genome files for JBrowse2 and BLAST; admin may upload new assemblies',
            'sgid_bit' => true,
        ],

        // JBrowse2 App Directory — the browser app's own code. Read-only.
        [
            'name' => 'JBrowse2 App Directory',
            'description' => 'Root of the JBrowse2 installation — the browser app\'s own JS/CSS/HTML, served to the client. Static code, not data: the web server only reads it.',
            'type' => 'directory',
            'paths' => [$site_path . '/jbrowse2'],
            'required_perms' => '755',
            'required_owner' => $moop_owner,
            'required_group' => $web_group,
            'must_not_be_web_writable' => true,
            'reason' => 'Served static assets — the web server needs read+traverse only. This tree must NOT be web-writable: it is fetched and executed by every user\'s browser, so a write bug here would mean injected JavaScript on every page, which the nginx no-exec rules cannot prevent (they stop .php, not .js).',
        ],

        // JBrowse2 Track Config Directory
        [
            'name' => 'JBrowse2 Track Config Directory',
            'description' => 'Per-assembly track JSON config files generated by Sync Tracks',
            'type' => 'directory',
            'paths' => [$metadata_path . '/jbrowse2-configs'],
            'required_perms' => '2775',
            'required_owner' => $moop_owner,
            'required_group' => $web_group,
            'reason' => 'SGID (Set-Group-ID) bit ensures track JSON files automatically get ' . $web_group . ' as group',
            'why_write' => 'Web server creates track JSON files during Sync Tracks and updates them when text-index is built',
            'sgid_bit' => true,
        ],

        // Track Data Directory
        [
            'name' => 'Track Data Directory',
            'description' => 'Additional track files (BigWig, BAM, VCF, etc.) served via JWT authentication',
            'type' => 'directory',
            'paths' => [$config->getPath('tracks_directory')],
            'required_perms' => '2775',
            'required_owner' => $moop_owner,
            'required_group' => $web_group,
            'reason' => 'SGID (Set-Group-ID) bit ensures new track files automatically get ' . $web_group . ' as group',
            'why_write' => 'Web server reads track files through api/jbrowse2/tracks.php; admin may add new tracks',
            'sgid_bit' => true,
        ],

        // Credential files — the ONLY files on the host that hold secrets.
        //
        // These had NO rule at all until 2026-09-16, which is the §11 failure shape: a path
        // absent from the rules is not checked, and the absence is silent. The backup copy of
        // users.json sat at 664 in a world-traversable directory — every local user on the box
        // could read the bcrypt hashes — while the checker reported no issue, because the only
        // rule that touched that tree was the DIRECTORY rule, and 'writable' tests world-WRITE
        // and not world-READ.
        //
        // Split by who writes them, because that is what check_mode means. Both carry
        // 'sensitive', which is what actually closes the world-read hole.
        [
            'name' => 'Credential Files (web-written)',
            'required_perms' => '640',
            'description' => 'User accounts and API keys that php-fpm itself writes',
            'type' => 'file',
            'check_mode' => 'writable',
            'sensitive' => true,
            'paths' => array_values(array_filter(array_unique(array_filter([
                $config->getPath('users_file'),               // Manage Users writes this
                dirname((string) $config->getPath('users_file')) . '/feedback.json',   // visitor messages (lib/feedback.php)
                $site_data_path === '' ? '' : $site_data_path . '/feedback.json',
                dirname((string) $config->getPath('users_file')) . '/user_activity.json',   // logins per account (lib/user_activity.php)
                $site_data_path === '' ? '' : $site_data_path . '/user_activity.json',
                $site_data_path === '' ? '' : $site_data_path . '/users.json',
                $site_data_path === '' ? '' : $site_data_path . '/config/secrets.php',
            ])), 'file_exists')),
            'required_group' => $web_group,
            'reason' => 'Bcrypt password hashes and API keys — readable by the web server only',
            'why_write' => 'Manage Users rewrites users.json; logins update user_activity.json; the snapshot rewrites the backup copies in place',
        ],

        [
            'name' => 'Credential Files (read-only)',
            'required_perms' => '640',
            'description' => 'API keys the web server reads but never writes',
            'type' => 'file',
            'check_mode' => 'data',
            'sensitive' => true,
            'paths' => array_values(array_filter([
                $site_path . '/config/secrets.php',
            ], 'file_exists')),
            'required_group' => $web_group,
            'reason' => 'Maintained by hand; php-fpm only ever reads it, so group-read is enough',
            'why_write' => 'Never written by the web server — an admin edits this file directly',
        ],

        // JWT Certificates Directory
        [
            'name' => 'JWT Certificates Directory',
            'sensitive' => true,
            'description' => 'Private and public keys for JBrowse2 track authentication',
            'type' => 'directory',
            'paths' => [moop_jwt_key_paths()['dir']],
            'required_perms' => '2750',
            'required_owner' => $moop_owner,
            'required_group' => $web_group,
            'reason' => 'SGID (Set-Group-ID) bit ensures new certificate files automatically get ' . $web_group . ' as group',
            'why_write' => 'Web server reads keys to sign/verify JWT tokens for track access',
            'sgid_bit' => true,
        ],

        // JWT Key Files
        [
            'name' => 'JWT Key Files',
            'sensitive' => true,
            'description' => 'RSA private and public keys used to sign JBrowse2 track tokens',
            'type' => 'file',
            'paths' => [
                moop_jwt_key_paths()['private'],
                moop_jwt_key_paths()['public'],
            ],
            'required_perms' => '640',
            'required_owner' => $moop_owner,
            'required_group' => $web_group,
            'reason' => 'Private key must never be world-readable; web server needs read access to sign tokens',
            'why_write' => 'Keys are generated once during setup and only read thereafter',
        ],

        // Documentation Directory
        [
            'name' => 'Documentation Directory',
            'description' => 'README files and documentation for the system',
            'type' => 'directory',
            'paths' => [$docs_path],
            'required_perms' => '2775',
            'required_owner' => $moop_owner,
            'required_group' => $web_group,
            'reason' => 'SGID (Set-Group-ID) bit ensures new documentation files automatically get ' . $web_group . ' as group',
            'why_write' => 'The admin "Generate/update registry" buttons rewrite the function registries here',
            'sgid_bit' => true,
        ],

        // Function Registry Files — the FILES, not just the directory they live in.
        //
        // A writable DIRECTORY lets the web CREATE files; rewriting an EXISTING file needs
        // write on the FILE. Nothing checked that until 2026-07-16, and it bit exactly
        // here: docs/ was rw and function_registry.json (664) regenerated fine, while
        // js_function_registry.json (644 — world-readable, NOT group-writable) failed with
        // "Permission denied". Same directory, same user, opposite outcome. The admin saw
        // only "Failed to generate js registry".
        //
        // A rule rather than a sweep, deliberately: "the web rewrites this file in place"
        // varies per file and cannot be derived from the filesystem. Most files in docs/
        // are git-tracked prose that SHOULD stay read-only — demanding 664 across the tree
        // would be wrong. Only these two are rewritten by a button.
        [
            'name' => 'Function Registry Files',
            'description' => 'Generated function registries (docs/function_registry.json, docs/js_function_registry.json)',
            'type' => 'file_pattern',
            'pattern' => $docs_path . '/*function_registry.json',
            'required_perms' => '664',
            'required_owner' => $moop_owner,
            'required_group' => $web_group,
            'reason' => 'Rewritten in place by the admin registry buttons, so the web group must be able to write the file itself — a writable docs/ is not enough.',
            'why_write' => 'Admin → PHP/JS Function Registry → "Generate/update registry" runs tools/generate_*_registry_json.php, which file_put_contents() over these files',
        ],

        // Backups Directory
        [
            'name' => 'Metadata Backups Directory',
            'description' => 'Automatic backups of configuration files',
            'type' => 'directory',
            'paths' => [$metadata_path . '/backups'],
            'required_perms' => '2775',
            'required_owner' => $moop_owner,
            'required_group' => $web_group,
            'reason' => 'SGID (Set-Group-ID) bit ensures backup files automatically get ' . $web_group . ' as group',
            'why_write' => 'Web server creates backup files when configs are updated',
            'sgid_bit' => true,
        ],

        // Change Log Directory
        [
            'name' => 'Change Log Directory',
            'description' => 'Records of changes made through admin interface',
            'type' => 'directory',
            'paths' => [$metadata_path . '/change_log'],
            'required_perms' => '2775',
            'required_owner' => $moop_owner,
            'required_group' => $web_group,
            'reason' => 'SGID (Set-Group-ID) bit ensures change log files automatically get ' . $web_group . ' as group',
            'why_write' => 'Web server logs all admin actions for auditing',
            'sgid_bit' => true,
        ],
    ];
}

/**
 * Run every permission check and return the full result set.
 *
 * @return array{
 *   checks: array, assembly_subdir_issues: array, fasta_file_issues: array,
 *   web_user: string, web_group: string, moop_owner: string, organism_data: string
 * }
 */
function moop_collect_permission_checks($config): array {
    $organism_data        = $config->getPath('organism_data');
    $metadata_path        = $config->getPath('metadata_path');
    $cache_path           = $config->getPath('cache_path'); // empty = caches live in organisms/
    $absolute_images_path = $config->getPath('absolute_images_path');
    $site_path            = $config->getPath('site_path');
    $docs_path            = $config->getPath('docs_path');

    $webserver = getWebServerUser();
    $web_user  = $webserver['user'];
    $web_group = $webserver['group'];
    $moop_owner = getMoopOwner();

    $permission_items = moop_build_permission_items($config, [
        'web_group'            => $web_group,
        'moop_owner'           => $moop_owner,
        'metadata_path'        => $metadata_path,
        'organism_data'        => $organism_data,
        'cache_path'           => $cache_path,
        'temp_path'            => moop_temp_dir_path(),
        'site_path'            => $site_path,
        'absolute_images_path' => $absolute_images_path,
        'docs_path'            => $docs_path,
        'site_data_path'       => $config->getPath('site_data_path'),
    ]);

    // Paths that carry their own writable rule. The read-only evidence scan must not
    // descend into them: images/wikimedia sits under images/, and flagging the parent for
    // its own cache subdir would be a false alarm.
    $writable_paths = [];
    foreach ($permission_items as $item) {
        if (moop_permission_item_mode($item) !== 'writable') continue;
        foreach ($item['paths'] ?? [] as $p) {
            $writable_paths[] = rtrim($p, '/');
        }
    }

    // Check permissions for each fixed item
    $checks = [];
    foreach ($permission_items as $item) {
        // Consumed by the read-only evidence scan in performPermissionCheck().
        $item['_web_user']   = $web_user;
        $item['prune_paths'] = $writable_paths;

        if ($item['type'] === 'directory' || ($item['type'] === 'file' && !isset($item['pattern']))) {
            foreach ($item['paths'] ?? [] as $path) {
                $checks[] = performPermissionCheck($path, $item, $web_group);
            }
        } elseif ($item['type'] === 'file_pattern' && !empty($item['pattern'])) {
            // Glob-expanded rules (organism.json, organism.sqlite). Until 2026-07-16 this
            // branch did not exist, so both rules were declared but never actually ran —
            // organism.json writability and DB readability went unverified.
            foreach (glob($item['pattern']) as $path) {
                $checks[] = performPermissionCheck($path, $item, $web_group);
            }
        }
    }

    // ── Executable data files, ANY extension ─────────────────────────────────────────
    //
    // Ask the filesystem instead of a pattern list. The per-file rules below enumerate
    // *.fa, organism.json and organism.sqlite — a hand-maintained second copy of "what
    // files live here", which cannot know about a type nobody added to it. BLAST index
    // files (.nsq/.nin/.nhr/.pto/...) were never in that list, so 234 executable ones sat
    // invisible on this box (2026-07-16) while the checker reported clean.
    //
    // It matters for the realistic workflow: an admin scp's in a new organism with
    // pre-built BLAST databases, and whatever modes the source had come with it. A pattern
    // list will never cover that; a sweep does. ~9ms over the whole tree.
    // Cache SUBDIRECTORIES — the same "one path checked, a whole tree unchecked" trap.
    //
    // The 'Cache Directory' rule above checks only $cache_path itself. On 2026-08-03 that
    // root was a correct 2775 apache:apache and the dashboard reported clean, while 281 of
    // its 282 subdirectories were 2750 smr:apache — created by CLI scripts running as the
    // owner, so the group never got write. php-fpm could not write a single cache file.
    //
    // Nothing errored. getAnnotatedFeatureTypesInGeneSet() falls back to a live query when
    // its cache file is missing or older than the database, and file_put_contents() failing
    // afterwards is ignored, so the cache could never repair itself: 95 of 96 gene sets
    // re-ran that query on EVERY gene page load, costing 349ms cold / 111ms warm each time.
    // A regenerable cache that cannot be regenerated is invisible by construction — which
    // is exactly why the sweep has to look below the top directory.
    $cache_dir_issues = [];
    if ($cache_path !== '' && is_dir($cache_path)) {
        // Resolve the web user's numeric ids ONCE, then predict its view from the mode
        // bits. Testing `! -perm -g+w` alone is the owner-biased mistake this file warns
        // about elsewhere: two dirs here are apache-owned at 2755, so apache writes them
        // through the OWNER bit and a group-write test cries wolf. is_writable() is worse
        // — from CLI it answers for smr, not apache.
        [$web_uid, $web_gid] = moop_permission_web_ids($web_user, $web_group);

        $found = [];
        // -mindepth 1: the root itself is already covered by the rule above.
        @exec('find ' . escapeshellarg($cache_path) . ' -mindepth 1 -type d -print 2>/dev/null', $found);
        foreach ($found as $path) {
            $path = trim($path);
            if ($path === '') continue;

            $st = @stat($path);
            if ($st === false) continue;
            $m = $st['mode'];
            // Same predicate as setup-check.php::webCanWrite().
            $writable = ($web_uid !== null && $st['uid'] === $web_uid && ($m & 0200))
                     || ($web_gid !== null && $st['gid'] === $web_gid && ($m & 0020))
                     || ($m & 0002);
            // Ids unresolvable: do not guess, and do not cry wolf.
            if ($web_uid === null && $web_gid === null) continue;
            if ($writable) continue;
            $cache_dir_issues[] = [
                'name'           => 'Cache Directory',
                'path'           => $path,
                'type'           => 'directory',
                'check_mode'     => 'writable',
                'exists'         => true,
                'current_perms'  => substr(sprintf('%o', @fileperms($path)), -4),
                'current_owner'  => '',
                'current_group'  => '',
                'is_readable'    => true,
                'is_writable'    => false,
                // high: this is not "will bite later". The web server cannot write here
                // NOW, so every cache under it is recomputed on every request.
                'severity'       => 'high',
                'required_group' => $web_group,
                'required_perms' => '2775',
                'reason'         => 'Cache subdirectories must be group-writable or php-fpm silently recomputes every cached value.',
                'why_write'      => 'Caches under cache_path are written by the web server; a read-only subdirectory disables the cache without any error',
                'issues'         => ['Not writable by the web server group — cached values are recomputed on every page load'],
            ];
        }
    }

    $exec_file_issues = [];
    if (is_dir($organism_data)) {
        $found = [];
        @exec('find ' . escapeshellarg($organism_data) . ' -type f -perm /111 -print 2>/dev/null', $found);
        foreach ($found as $path) {
            $path = trim($path);
            if ($path === '') continue;
            $exec_file_issues[] = [
                'name'           => 'Executable Data Files',
                'path'           => $path,
                'type'           => 'file',
                'check_mode'     => 'data',
                'exists'         => true,
                'current_perms'  => substr(sprintf('%o', @fileperms($path)), -4),
                'current_owner'  => '',
                'current_group'  => '',
                'is_readable'    => true,
                'is_writable'    => false,
                'severity'       => 'medium',
                'required_group' => $web_group,
                'reason'         => 'Data files are read by BLAST and the app; nothing executes them.',
                'issues'         => ['Marked executable — data files should never carry the execute bit'
                                     . ' (commonly from a recursive chmod, or copied in with the bit already set)'],
            ];
        }
    }

    // Check assembly subdirectories and FASTA files
    $assembly_subdir_issues = [];
    $fasta_file_issues = [];
    if (is_dir($organism_data)) {
        foreach (moop_organism_dirs($organism_data) as $organism) {
            {
                $org_path = $organism_data . '/' . $organism;

                // Check organism subdirectory itself
                $check = performPermissionCheck($org_path, moop_permission_organism_dir_rule($web_group), $web_group);

                if (!empty($check['issues'])) {
                    $assembly_subdir_issues[] = $check;
                }

                // Check assembly subdirectories and FASTA files
                foreach (scandir($org_path) as $item) {
                    $item_path = $org_path . '/' . $item;

                    // Skip dots and files
                    if ($item === '.' || $item === '..') {
                        continue;
                    }

                    if (is_dir($item_path)) {
                        // Check assembly subdirectory
                        $check = performPermissionCheck($item_path, [
                            'name' => 'Assembly Subdirectory: ' . $organism . '/' . $item,
                            'type' => 'directory',
                            'required_perms' => '2775',
                            'required_group' => $web_group,
                            'reason' => 'Web server needs write access to rename gene set subdirectories within this assembly dir',
                            'why_write' => 'Gene set rename operations require group-write on the parent assembly directory',
                        ], $web_group);

                        if (!empty($check['issues'])) {
                            $assembly_subdir_issues[] = $check;
                        }

                        // Check gene_set subdirectories and their FASTA files
                        $sequence_types = $config->getSequenceTypes();
                        foreach (scandir($item_path) as $gs_item) {
                            $gs_path = $item_path . '/' . $gs_item;
                            if ($gs_item === '.' || $gs_item === '..') {
                                continue;
                            }

                            if (is_dir($gs_path)) {
                                // Check gene_set subdirectory
                                $check = performPermissionCheck($gs_path, [
                                    'name' => 'Gene Set Subdirectory: ' . $organism . '/' . $item . '/' . $gs_item,
                                    'type' => 'directory',
                                    'required_perms' => '2775',
                                    'required_group' => $web_group,
                                    'reason' => 'Web server needs to write BLAST index files into gene set directories',
                                    'why_write' => 'BLAST indexes (.nhr, .nin, .nsq, .phr, .pin, .psq) must be writable by web server',
                                ], $web_group);

                                if (!empty($check['issues'])) {
                                    $assembly_subdir_issues[] = $check;
                                }

                                // Check FASTA files in gene_set directory
                                foreach ($sequence_types as $seq_type => $seq_config) {
                                    $pattern = $seq_config['pattern'] ?? '';
                                    if (empty($pattern)) {
                                        continue;
                                    }
                                    $expected_file = basename($pattern);
                                    $fasta_path = $gs_path . '/' . $expected_file;
                                    if (file_exists($fasta_path)) {
                                        $check = performPermissionCheck($fasta_path, [
                                            'name' => 'FASTA File: ' . $organism . '/' . $item . '/' . $gs_item . '/' . $expected_file,
                                            'type' => 'file',
                                            'required_perms' => '644',
                                            'required_group' => $web_group,
                                            'reason' => ucfirst($seq_type) . ' file must be readable by web server for BLAST',
                                            'why_write' => 'Web server reads ' . $seq_type . ' files to run BLAST searches',
                                        ], $web_group);
                                        if (!empty($check['issues'])) {
                                            $fasta_file_issues[] = $check;
                                        }
                                    }
                                }
                            } else {
                                // Files at assembly level (genome.fa, genome.fa.fai) — check genome type only
                                foreach ($sequence_types as $seq_type => $seq_config) {
                                    $pattern = $seq_config['pattern'] ?? '';
                                    if (empty($pattern)) {
                                        continue;
                                    }
                                    $expected_file = basename($pattern);
                                    if ($gs_item === $expected_file && file_exists($gs_path)) {
                                        $check = performPermissionCheck($gs_path, [
                                            'name' => 'FASTA File: ' . $organism . '/' . $item . '/' . $gs_item,
                                            'type' => 'file',
                                            'required_perms' => '644',
                                            'required_group' => $web_group,
                                            'reason' => ucfirst($seq_type) . ' file must be readable by web server',
                                            'why_write' => 'Web server reads ' . $seq_type . ' files for JBrowse2 and sequence views',
                                        ], $web_group);
                                        if (!empty($check['issues'])) {
                                            $fasta_file_issues[] = $check;
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    // The organism-wide exec sweep and the per-FASTA check both flag an executable
    // genome.fa, so it was counted twice: the dashboard read "2 findings, 5 affected
    // files" for 3 files. Keep the FASTA row (it carries the file's own rule) and drop
    // the duplicate sweep row.
    $fasta_paths = array_column($fasta_file_issues, 'path');
    $exec_file_issues = array_values(array_filter($exec_file_issues,
        fn($e) => !in_array($e['path'], $fasta_paths, true)));

    return [
        'checks'                 => $checks,
        'assembly_subdir_issues' => $assembly_subdir_issues,
        'fasta_file_issues'      => $fasta_file_issues,
        'exec_file_issues'       => $exec_file_issues,
        'cache_dir_issues'       => $cache_dir_issues,
        'web_user'               => $web_user,
        'web_group'              => $web_group,
        'moop_owner'             => $moop_owner,
        'organism_data'          => $organism_data,
    ];
}

/**
 * Aggregate per-path checks into CATEGORY-level findings.
 *
 * A section with 233 drifted FASTA files is ONE finding ("Sequence files (FASTA) —
 * 233 affected"), not 233 — so the count reflects "how many things are wrong", not
 * "how many files exist". Each finding carries the worst severity in its category, how
 * many paths are affected, the distinct reasons, and one example path.
 *
 * @return list<array{category:string, severity:string, count:int, reasons:list<string>, example:?string}>
 *         sorted worst-severity first, then most-affected first.
 */
function moop_permission_findings($config, ?array $collected = null): array {
    if ($collected === null) {
        $collected = moop_collect_permission_checks($config);
    }
    $all = array_merge(
        $collected['checks'],
        $collected['assembly_subdir_issues'],
        $collected['fasta_file_issues'],
        $collected['exec_file_issues'] ?? [],
        $collected['cache_dir_issues'] ?? []
    );
    $rank = ['low' => 1, 'medium' => 2, 'high' => 3];
    $cats = [];
    foreach ($all as $c) {
        if (empty($c['issues'])) continue;
        $cat = $c['category'] ?? $c['name'];
        if (!isset($cats[$cat])) {
            $cats[$cat] = ['category' => $cat, 'severity' => 'low', 'count' => 0, 'reasons' => [], 'example' => null];
        }
        $cats[$cat]['count']++;
        $s = $c['severity'] ?? 'medium';
        if (!isset($rank[$s])) $s = 'medium';
        if ($rank[$s] > $rank[$cats[$cat]['severity']]) $cats[$cat]['severity'] = $s;
        foreach ($c['issues'] as $iss) $cats[$cat]['reasons'][$iss] = true;
        if ($cats[$cat]['example'] === null) $cats[$cat]['example'] = $c['path'] ?? null;
    }
    $findings = [];
    foreach ($cats as $d) {
        $d['reasons'] = array_keys($d['reasons']);
        $findings[] = $d;
    }
    usort($findings, fn($a, $b) => ($rank[$b['severity']] <=> $rank[$a['severity']]) ?: ($b['count'] <=> $a['count']));
    return $findings;
}

/**
 * Compact summary for the dashboard pointer card — built from CATEGORY findings, not
 * raw file counts. high/medium/low are how many *areas* (findings) sit at each severity;
 * affected_files is the underlying path total if it's ever wanted. See §N.
 *
 * @return array{findings:array, finding_count:int, high:int, medium:int, low:int, affected_files:int, worst:?string, checked_at:string}
 */
function moop_permission_issue_summary($config, ?array $collected = null): array {
    if ($collected === null) {
        $collected = moop_collect_permission_checks($config);
    }
    $findings = moop_permission_findings($config, $collected);
    $sev = ['high' => 0, 'medium' => 0, 'low' => 0];
    $affected = 0;
    foreach ($findings as $f) {
        $sev[$f['severity']]++;
        $affected += $f['count'];
    }
    $worst = $sev['high'] > 0 ? 'high' : ($sev['medium'] > 0 ? 'medium' : ($sev['low'] > 0 ? 'low' : null));
    return [
        'findings'       => $findings,
        'finding_count'  => count($findings),
        'high'           => $sev['high'],
        'medium'         => $sev['medium'],
        'low'            => $sev['low'],
        'affected_files' => $affected,
        'worst'          => $worst,
        'checked_at'     => date('Y-m-d H:i:s'),
    ];
}
