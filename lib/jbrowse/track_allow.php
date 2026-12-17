<?php
/**
 * Genome-browser files by SESSION instead of a token in the address (docs/security/TRACK_FILE_ACCESS.md,
 * "Phase 2 -- revised 2026-12-16").
 *
 * WHY: every file JBrowse reads used to carry ?token=<JWT> in its address, so tokens sat in
 * access logs, browser history and any shared JBrowse link, valid for an hour. With this mode on,
 * the browser asks by path only and the file endpoint checks the visitor's live session.
 *
 * THE RULE -- one, not a second copy: a viewer may fetch a file exactly when the browser setup
 * api/jbrowse2/config.php would build for them right now lists it (sequence, tracks, indexes,
 * text-search files). It is computed by the SAME code that builds that setup
 * (moop_jbrowse_track_visible() for the tracks, addTokenToAdapterUrls() for the file names), so
 * it cannot drift from what the browser shows. Checking only organism + assembly would NOT do:
 * collaborator-only tracks sit on public assemblies (171 on simrbase, 2026-12-16).
 *
 * The file's path does not name its assembly reliably (663 of 4,788 registered files sit under
 * another accession's folder), so the address carries organism + assembly and the file must be
 * in THAT assembly's list.
 *
 * Tokens stay where there is no session: the tracks server itself checks the per-file token
 * minted for the server-to-server hop (api/jbrowse2/track_auth.php), and the gene-page picture
 * service still gets signed addresses ($for_browser = false).
 */

require_once __DIR__ . '/track_urls.php';          // addTokenToAdapterUrls()
require_once __DIR__ . '/config_functions.php';    // moop_jbrowse_track_visible(), viewer gene sets
require_once __DIR__ . '/../functions_json.php';   // loadJsonFile()
require_once __DIR__ . '/../cache_paths.php';      // moop_cache_root()

/** How long a computed list is trusted. Access changes reach open browsers within this. */
const MOOP_TRACK_ALLOW_TTL = 300;
/** A file missing from a list older than this triggers one recompute (a track just registered). */
const MOOP_TRACK_ALLOW_RECHECK_AFTER = 15;

/** Local files (data/tracks, data/genomes) by session? Site Configuration: jbrowse2.session_track_urls. */
function moop_jbrowse_session_urls_local(): bool {
    return ConfigManager::getInstance()->getBoolean('jbrowse2.session_track_urls', false);
}

/**
 * The nginx address that fetches a tracks-server file after asking track_auth.php, e.g.
 * "/api/jbrowse2/tracks-auth", or '' when remote files keep their tokens. Needs the local mode
 * on AND tracks_server.session_auth_path set -- set that ONLY once the nginx location is live
 * (docs/nginx/moop-tracks-auth.conf.example), or every remote track fails.
 */
function moop_jbrowse_session_auth_url(): string {
    if (!moop_jbrowse_session_urls_local()) return '';
    $cfg  = ConfigManager::getInstance()->get('tracks_server', []);
    $path = trim((string) ($cfg['session_auth_path'] ?? ''), '/');
    if ($path === '' || empty($cfg['enabled']) || trim((string) ($cfg['url'] ?? '')) === '') return '';
    return moop_url_base() . '/' . $path;
}

/**
 * Every file this viewer's browser setup for $organism/$assembly lists, as claim => true.
 * Claims: "tracks:<path under data/tracks>", "genomes:<path under data/genomes>",
 * "remote:<path under the tracks server's data/tracks>". Uncached; see moop_jbrowse_allowed_files().
 */
function moop_jbrowse_allowed_files_compute(string $organism, string $assembly): array {
    $claims = [];
    if (!moop_jbrowse_can_open_assembly($organism, $assembly)) return $claims;
    $meta = rtrim(ConfigManager::getInstance()->getPath('metadata_path'), '/') . '/jbrowse2-configs';

    // The sequence -- as generateAssemblyConfig() sends it.
    $asm_def = loadJsonFile("$meta/assemblies/{$organism}_{$assembly}.json", []);
    if (isset($asm_def['sequence']['adapter']) && is_array($asm_def['sequence']['adapter'])) {
        addTokenToAdapterUrls($asm_def['sequence']['adapter'], $organism, $assembly, 'PUBLIC', true, $claims);
        // ...and its sequence-name alias file, when it has one (moop_jbrowse_ref_name_aliases()).
        $ref_aliases = moop_jbrowse_ref_name_aliases($asm_def['sequence'], $organism, $assembly);
        if ($ref_aliases !== null) addTokenToAdapterUrls($ref_aliases['adapter'], $organism, $assembly, 'PUBLIC', true, $claims);
    }
    // The tracks -- the same files, the same visibility rule as loadFilteredTracks().
    $level = get_access_level();
    foreach (glob("$meta/tracks/$organism/$assembly/*/*.json") ?: [] as $track_file) {
        $track_def = loadJsonFile($track_file, []);
        if (!$track_def || !moop_jbrowse_track_visible($organism, $assembly, $track_def, $level)) continue;
        $track_level = (string) ($track_def['metadata']['access_level'] ?? '');
        if (isset($track_def['adapter']) && is_array($track_def['adapter'])) {
            addTokenToAdapterUrls($track_def['adapter'], $organism, $assembly, $track_level, true, $claims);
        }
        if (isset($track_def['textSearching']['textSearchAdapter']) && is_array($track_def['textSearching']['textSearchAdapter'])) {
            addTokenToAdapterUrls($track_def['textSearching']['textSearchAdapter'], $organism, $assembly, $track_level, true, $claims);
        }
    }
    return $claims;
}

/**
 * What decides the list besides the assembly: who is asking (level, their own access list, "view
 * as public") and the access files (a gene set made public or private). Two visitors with the
 * same answer share one cached list -- every public visitor shares one.
 */
function moop_jbrowse_allowed_files_key(string $organism, string $assembly): string {
    $meta = rtrim(ConfigManager::getInstance()->getPath('metadata_path'), '/');
    clearstatcache();
    $user_access = get_user_access();
    return hash('sha256', json_encode([
        $organism, $assembly, get_access_level(),
        $user_access[$organism] ?? null,     // only this organism's part matters
        @filemtime("$meta/organism_assembly_groups.json"), @filemtime("$meta/access_rules.json"),
    ]));
}

/** The cached list (claim => true), recomputed when older than MOOP_TRACK_ALLOW_TTL or $fresh. */
function moop_jbrowse_allowed_files(string $organism, string $assembly, bool $fresh = false, ?int &$age = null): array {
    $dir  = moop_cache_root() . '/jbrowse_allowed_files';
    $file = $dir . '/' . moop_jbrowse_allowed_files_key($organism, $assembly) . '.json';
    if (!$fresh) {
        $mtime = @filemtime($file);
        if ($mtime !== false && time() - $mtime < MOOP_TRACK_ALLOW_TTL) {
            $set = json_decode((string) @file_get_contents($file), true);
            if (is_array($set)) { $age = time() - $mtime; return $set; }
        }
    }
    $set = moop_jbrowse_allowed_files_compute($organism, $assembly);
    $age = 0;
    // Write to a temp name, then rename: a reader never sees half a list. A failed write only
    // costs a recompute next time (never a wrong answer), so it is not fatal.
    if (is_dir($dir) || @mkdir($dir, 02770, true)) {
        $tmp = $file . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, json_encode($set ?: new stdClass())) !== false) {
            @chmod($tmp, 0660);
            @rename($tmp, $file) || @unlink($tmp);
        }
    }
    return $set;
}

/** Delete cached lists older than $max_age seconds (housekeeping). Returns how many. */
function moop_jbrowse_allowed_files_prune(int $max_age): int {
    $removed = 0;
    foreach (glob(moop_cache_root() . '/jbrowse_allowed_files/*.json') ?: [] as $f) {
        $m = @filemtime($f);
        if ($m !== false && time() - $m > $max_age && @unlink($f)) $removed++;
    }
    return $removed;
}

/**
 * May the viewer of THIS request fetch $claim ("tracks:…", "genomes:…", "remote:…") as part of
 * $organism/$assembly? Fails closed on anything malformed.
 */
function moop_jbrowse_session_file_allowed(string $organism, string $assembly, string $claim): bool {
    // Names only: they reach a cache key and a glob() pattern.
    $name = '/^[A-Za-z0-9][A-Za-z0-9._-]*$/';
    if (!preg_match($name, $organism) || !preg_match($name, $assembly)) return false;
    if ($claim === '' || strpos($claim, '..') !== false) return false;
    $age = null;
    $set = moop_jbrowse_allowed_files($organism, $assembly, false, $age);
    if (isset($set[$claim])) return true;
    // Not listed. If the list is more than a few seconds old, a track may have been registered
    // since: look once more, fresh. (Removals still take up to MOOP_TRACK_ALLOW_TTL to bite --
    // today's tokens last an hour.)
    if ($age !== null && $age > MOOP_TRACK_ALLOW_RECHECK_AFTER) {
        $set = moop_jbrowse_allowed_files($organism, $assembly, true);
        return isset($set[$claim]);
    }
    return false;
}

/**
 * The address nginx asked track_auth.php about -> [organism, assembly, file], or null to refuse.
 * It must hold exactly organism, assembly and file, once each, and a file path tracks.php would
 * accept (no "..", "//" or control characters): two parsers -- this one and nginx's or PHP's --
 * must never be able to disagree about which file was approved.
 */
function moop_track_auth_parse(string $original_uri): ?array {
    $query = (string) parse_url($original_uri, PHP_URL_QUERY);
    $params = [];
    foreach ($query === '' ? [] : explode('&', $query) as $pair) {
        $kv  = explode('=', $pair, 2);
        $key = rawurldecode($kv[0]);
        if (!in_array($key, ['organism', 'assembly', 'file'], true) || isset($params[$key])) return null;
        $params[$key] = rawurldecode(str_replace('+', ' ', $kv[1] ?? ''));
    }
    if (count($params) !== 3) return null;
    $file = $params['file'];
    if ($file === '' || strpos($file, '..') !== false || strpos($file, '//') !== false
        || preg_match('/[\x00-\x1f\x7f]/', $file)) return null;
    return [$params['organism'], $params['assembly'], $file];
}

/**
 * Start the visitor's session READ-ONLY and load access control: JBrowse fires hundreds of range
 * requests at once, and a normal session would make them queue behind each other's lock.
 */
function moop_jbrowse_session_readonly(): void {
    require_once __DIR__ . '/../../includes/session_init.php';
    moop_session_start(true);
    require_once __DIR__ . '/../../includes/access_control.php';
    require_once __DIR__ . '/../functions_access.php';
}

/**
 * setup-check: is nginx's tracks-auth location really there and checking? (2026-12-16)
 * Once tracks_server.session_auth_path is set, every remote track goes through that location; if
 * it is missing (a new host, a reverted nginx file) every remote track fails, with nothing saying
 * why. Two real requests with no login, the way a public visitor's browser makes them:
 *   1. a remote file a PUBLIC visitor's browser setup lists -> must answer 206 (or 200);
 *   2. the same name plus a suffix no setup lists          -> must be refused (403).
 * Call from the CLI only: the file is picked as the caller's viewer, which must be PUBLIC.
 * Returns ['ok' => true|false|null, 'detail' => text]; null = not in use or nothing to test.
 */
function moop_tracks_auth_probe_run(string $public_host, string $base_path): array {
    $url = moop_jbrowse_session_auth_url();
    if ($url === '') {
        return ['ok' => null, 'detail' => 'not in use: remote track files keep a token in their address'];
    }
    if (!function_exists('curl_init')) return ['ok' => false, 'detail' => 'PHP curl extension missing; cannot test'];
    if (get_access_level() !== 'PUBLIC') return ['ok' => null, 'detail' => 'not tested: must run as a public viewer (CLI)'];

    // The first public assembly whose setup lists a remote file.
    $pick = null;
    foreach (glob(rtrim(ConfigManager::getInstance()->getPath('metadata_path'), '/') . '/jbrowse2-configs/assemblies/*.json') ?: [] as $f) {
        $def = loadJsonFile($f, []);
        $org = (string) ($def['organism'] ?? ''); $asm = (string) ($def['assemblyId'] ?? '');
        if ($org === '' || $asm === '') continue;
        foreach (array_keys(moop_jbrowse_allowed_files_compute($org, $asm)) as $claim) {
            if (strncmp($claim, 'remote:', 7) === 0) { $pick = [$org, $asm, substr($claim, 7)]; break 2; }
        }
    }
    if ($pick === null) return ['ok' => null, 'detail' => 'not tested: no public assembly lists a tracks-server file'];
    [$org, $asm, $file] = $pick;

    $ask = function (string $file) use ($public_host, $base_path, $org, $asm): array {
        $path = $base_path . '/api/jbrowse2/tracks-auth?organism=' . rawurlencode($org)
              . '&assembly=' . rawurlencode($asm) . '&file=' . rawurlencode($file);
        $ch = curl_init($public_host !== '' ? "https://$public_host$path" : "http://127.0.0.1$path");
        $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_FOLLOWLOCATION => false,
                 CURLOPT_RANGE => '0-0', CURLOPT_USERAGENT => 'MOOP-tracks-auth-probe'];
        if ($public_host !== '') $opts[CURLOPT_RESOLVE] = ["$public_host:443:127.0.0.1"];
        curl_setopt_array($ch, $opts);
        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        return [$code, $err];
    };

    [$code, $err] = $ask($file);
    $what = "$org/$asm $file";
    if ($code === 0) return ['ok' => false, 'detail' => "no answer from the site ($err)"];
    if ($code === 404) {
        return ['ok' => false, 'detail' => "HTTP 404 for a public tracks-server file ($what): nginx has no tracks-auth location, so EVERY remote track fails"];
    }
    if ($code !== 206 && $code !== 200) {
        return ['ok' => false, 'detail' => "HTTP $code for a public tracks-server file ($what) -- 403: the check refused it; 401: the tracks server refused the token; 502/504: nginx cannot reach the tracks server"];
    }
    [$code2] = $ask($file . '.moop-probe-not-listed');
    if ($code2 !== 403) {
        return ['ok' => false, 'detail' => "a file no browser setup lists answered HTTP $code2, not 403: the location does not ask track_auth.php first"];
    }
    return ['ok' => true, 'detail' => "a public file answered $code, an unlisted one 403 ($org/$asm)"];
}
