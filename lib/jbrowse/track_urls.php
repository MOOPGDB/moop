<?php
/**
 * Track file addresses for JBrowse: each file a track reads gets its own signed token.
 *
 * Moved here from api/jbrowse2/config.php on 2026-12-04, unchanged, so the gene-page picture
 * (lib/gene_track_picture_draw.php) signs track files with the SAME rules as the browser. One
 * option was added for it: $for_browser = false keeps the REAL tracks-server address -- the
 * picture service runs on the server, not in a visitor's browser, so the tracks proxy (a path
 * on this site, only meaningful to a browser) must not be applied.
 */

require_once __DIR__ . '/track_token.php';         // generateTrackToken()
require_once __DIR__ . '/../functions_access.php';  // normalize_access_level()
// Also needs ConfigManager + moop_url_base() (includes/config_init.php), loaded by every caller.

/**
 * An assembly's sequence block with its file URLs tokenised, like a track's. The genome FASTA
 * is fetched by URL from data/genomes/ exactly as a gene track is, but this block is built
 * apart from the tracks and until 2026-10-20 went out with no token at all.
 */
/**
 * The assembly's sequence-name aliases for JBrowse (refNameAliases), when it has an alias file:
 * organisms/{org}/{asm}/aliases.txt beside genome.fa, linked into data/genomes/{org}/{asm}/ like
 * reference.fasta (registration makes the link). Tab-separated, one line per sequence: the genome.fa
 * name first, then other names for it (RefSeq NC_/NW_, GenBank...); "#" lines are comments. It lets a
 * track whose file uses other names draw on this genome -- sea lamprey's MAKER evidence (NC_046069.1)
 * on its chr1... genome, 2026-12-17. The address is built beside the FASTA's own, so it takes the
 * same route (genome_file.php, token or session) as the sequence does.
 *
 * @return array|null  ['adapter' => RefNameAliasAdapter] or null (no alias file: send nothing)
 */
function moop_jbrowse_ref_name_aliases($sequence, string $organism, string $assembly): ?array {
    $fasta_uri = (string) ($sequence['adapter']['fastaLocation']['uri'] ?? '');
    if ($fasta_uri === '' || preg_match('#^[a-z]+://#i', $fasta_uri)) return null;
    $file = ConfigManager::getInstance()->getPath('site_path') . "/data/genomes/$organism/$assembly/aliases.txt";
    if (!is_file($file)) return null;
    return ['adapter' => [
        'type'     => 'RefNameAliasAdapter',
        'location' => ['uri' => dirname($fasta_uri) . '/aliases.txt', 'locationType' => 'UriLocation'],
    ]];
}

/** The same, with its address made fetchable for this viewer (token or session), as the sequence. */
function moop_jbrowse_ref_name_aliases_for_browser($sequence, string $organism, string $assembly): ?array {
    $aliases = moop_jbrowse_ref_name_aliases($sequence, $organism, $assembly);
    if ($aliases === null) return null;
    $aliases['adapter'] = addTokenToAdapterUrls($aliases['adapter'], $organism, $assembly, 'PUBLIC');
    return $aliases;
}

function moop_jbrowse_tokenize_sequence($sequence, $organism, $assembly) {
    if (!is_array($sequence) || !isset($sequence['adapter'])) return $sequence;
    $sequence['adapter'] = addTokenToAdapterUrls($sequence['adapter'], $organism, $assembly, 'PUBLIC');
    return $sequence;
}

/**
 * Add JWT tokens to track adapter configuration
 *
 * Trusted servers (configured in trusted_tracks_servers) always get tokens.
 * External servers (UCSC, Ensembl, etc.) never get tokens.
 * access_level controls who SEES the track; the URL whitelist controls which servers GET tokens.
 *
 * @param array $track_def - Track definition from metadata
 * @param string $organism - Organism name
 * @param string $assembly - Assembly ID
 * @return array|null - Track config with tokens, or null if token generation fails
 */
function addTokensToTrack($track_def, $organism, $assembly) {
    // Tokens are minted per-file inside addTokenToAdapterUrls (each bound to the exact
    // file it authorizes — audit #17), so nothing is pre-minted here.
    $track_access_level = (string)($track_def['metadata']['access_level'] ?? '');

    if (isset($track_def['adapter'])) {
        try {
            $track_def['adapter'] = addTokenToAdapterUrls($track_def['adapter'], $organism, $assembly, $track_access_level);
            // A text-search (trix) index is fetched by URL like the track's own files.
            if (isset($track_def['textSearching']['textSearchAdapter'])) {
                $track_def['textSearching']['textSearchAdapter'] = addTokenToAdapterUrls(
                    $track_def['textSearching']['textSearchAdapter'], $organism, $assembly, $track_access_level);
            }
        } catch (Exception $e) {
            error_log("Failed to generate token(s) for track {$track_def['trackId']}: " . $e->getMessage());
            return null;
        }
    }

    return $track_def;
}

/**
 * Recursively add token parameter to adapter URIs
 * 
 * TOKEN STRATEGY (Updated 2026-02-25 - URL Whitelist):
 * 
 * IMPORTANT: With .htaccess blocking direct file access, ALL requests to
 * our tracks servers MUST have JWT tokens, regardless of access_level.
 * 
 * Strategy:
 * 1. Trusted servers (in trusted_tracks_servers config)
 *    → ALWAYS add token (your servers that validate JWTs)
 *    → This includes PUBLIC tracks on your servers!
 * 
 * 2. External servers (not in whitelist, e.g., UCSC, Ensembl)
 *    → NEVER add token (they don't validate our JWTs)
 * 
 * 3. MOOP internal paths
 *    → ALWAYS add token (routed through tracks.php)
 * 
 * Key Point: access_level controls FILTERING (who sees track in config)
 *            URL whitelist controls TOKENS (which servers get tokens)
 * 
 * Examples:
 * - PUBLIC track on your server → Token added (for .htaccess bypass)
 * - PUBLIC track on UCSC → No token (external public server)
 * - COLLABORATOR track on your server → Token added (authenticated access)
 * - COLLABORATOR track on UCSC → No token + warning logged (misconfigured)
 * 
 * Each tracks.php-routed file gets its OWN token, bound to that exact file (audit #17),
 * so a token cannot be replayed against a different file on the same assembly.
 *
 * @param array $adapter - Adapter configuration (may contain nested arrays)
 * @param string $organism - Organism (token context)
 * @param string $assembly - Assembly (token context)
 * @param string $track_access_level - Track's access level (for validation warnings)
 * @param bool $for_browser - false: addresses for a server-side reader (the picture service): the
 *                            tracks proxy is NOT applied, so the real tracks-server URL is kept
 * @return array - Adapter config with per-file tokens added appropriately
 */
function addTokenToAdapterUrls($adapter, $organism, $assembly, $track_access_level = 'PUBLIC', bool $for_browser = true, ?array &$claims = null) {
    $config = ConfigManager::getInstance();
    $warn_on_external_private = $config->getBoolean('jbrowse2.warn_on_external_private_tracks', true);
    $site = $config->getString('site', 'moop');

    // Auto-include configured tracks server as trusted
    $tracks_server_cfg = $config->get('tracks_server', []);
    $tracks_server_enabled = !empty($tracks_server_cfg['enabled']);
    $tracks_server_url = isset($tracks_server_cfg['url']) ? rtrim($tracks_server_cfg['url'], '/') : '';
    // e.g. "tracks-proxy" -> "/tracks-proxy" (or "/moop/tracks-proxy" on a folder-served site); '' = off
    $tracks_proxy_path = trim((string)($tracks_server_cfg['proxy_path'] ?? ''), '/');
    $tracks_proxy_base = ($tracks_proxy_path === '' || !$for_browser) ? '' : moop_url_base() . '/' . $tracks_proxy_path;

    // Session mode (lib/jbrowse/track_allow.php): the browser gets addresses WITHOUT a token and the
    // file endpoint checks the live session. Only for the browser; the picture service keeps tokens.
    // $claims !== null = COLLECT mode: record each file as "<kind>:<path>" and mint nothing -- that
    // is how track_allow.php learns which files a viewer's setup lists, from this same code.
    $collect = ($claims !== null);
    $session_local = $for_browser && !$collect && function_exists('moop_jbrowse_session_urls_local') && moop_jbrowse_session_urls_local();
    $session_auth_url = ($for_browser && !$collect && function_exists('moop_jbrowse_session_auth_url')) ? moop_jbrowse_session_auth_url() : '';
    $session_query = function (string $file) use ($organism, $assembly): string {
        return http_build_query(['organism' => $organism, 'assembly' => $assembly, 'file' => $file], '', '&', PHP_QUERY_RFC3986);
    };

    foreach ($adapter as $key => &$value) {
        if (is_array($value)) {
            if (isset($value['uri']) && !empty($value['uri'])) {
                $uri = $value['uri'];

                // Detect external URLs (http://, https://, ftp://)
                $is_external = preg_match('#^(https?|ftp)://#i', $uri);

                if ($is_external) {
                    // Check if this is a trusted server (explicit list OR configured tracks server)
                    $is_trusted = $config->isTrustedTracksServer($uri) ||
                                  ($tracks_server_enabled && $tracks_server_url &&
                                   ($uri === $tracks_server_url || strpos($uri, $tracks_server_url . '/') === 0));

                    if ($is_trusted) {
                        // CASE 1: Trusted external server → ALWAYS add token and route through tracks.php
                        // If the URL contains /data/tracks/, extract the base and rewrite to tracks.php.
                        // This works even if tracks_server.url is not configured — the base is derived
                        // from the URL itself (e.g. https://tracks.example.com/moop/data/tracks/org/asm/f.bw
                        // becomes https://tracks.example.com/moop/api/jbrowse2/tracks.php?file=org/asm/f.bw).
                        $tracks_marker = '/data/tracks/';
                        $marker_pos = strpos($uri, $tracks_marker);
                        if ($marker_pos !== false) {
                            $remote_base = substr($uri, 0, $marker_pos);
                            $file_path   = substr($uri, $marker_pos + strlen($tracks_marker));
                            if (($q = strpos($file_path, '?')) !== false) {
                                $file_path = substr($file_path, 0, $q);
                            }
                            if ($collect) {
                                // Only the configured tracks server is reachable through track_auth.php.
                                if ($tracks_server_url !== '' && $remote_base === $tracks_server_url) $claims['remote:' . $file_path] = true;
                                continue;
                            }
                            if ($session_auth_url !== '' && $remote_base === $tracks_server_url) {
                                // nginx asks track_auth.php (session check), then fetches with a token
                                // minted for the server-to-server hop. The browser never sees one.
                                $value['uri'] = $session_auth_url . '?' . $session_query($file_path);
                                continue;
                            }
                            // Token bound to THIS file — it authorizes only $file_path.
                            $token = generateTrackToken($organism, $assembly, $file_path);
                            $value['uri'] = $remote_base . '/api/jbrowse2/tracks.php?file=' . urlencode($file_path) . '&token=' . urlencode($token);
                        } else {
                            if ($collect) continue;   // not a file the session endpoints serve
                            // Trusted external, non-tracks URL: token is decorative (no ?file to bind).
                            $token = generateTrackToken($organism, $assembly, $uri);
                            $separator = strpos($uri, '?') !== false ? '&' : '?';
                            $value['uri'] .= $separator . 'token=' . urlencode($token);
                        }

                        // Tracks proxy (docs/security/TRACK_FILE_ACCESS.md): the browser fetches the tracks
                        // server's files through THIS site (nginx forwards them over the inside
                        // network), so a visitor outside the institute never needs to reach the tracks
                        // server itself. Only the browser-facing start of the address changes; the
                        // trust check above ran against the real URL and the token is untouched.
                        if ($tracks_proxy_base !== '' && $tracks_server_url !== ''
                            && strpos($value['uri'], $tracks_server_url . '/') === 0) {
                            $value['uri'] = $tracks_proxy_base . substr($value['uri'], strlen($tracks_server_url));
                        }

                    } else {
                        // CASE 2: Untrusted external server → NEVER add token
                        // This is a public resource (UCSC, Ensembl, NCBI) that:
                        // - Doesn't validate our JWT tokens
                        // - Is truly public (open access)
                        // - Not protected by our .htaccess

                        // Validation: Warn if marked as private (can't enforce auth)
                        if ($warn_on_external_private && normalize_access_level($track_access_level) !== 'PUBLIC') {
                            error_log(
                                "WARNING: Track has external URL with access_level='{$track_access_level}' " .
                                "but server is not in trusted_tracks_servers list. " .
                                "Cannot enforce authentication. URL: $uri"
                            );
                        }

                        // Leave URL unchanged (no token leakage to external servers)
                        continue;
                    }

                } else {
                    // CASE 3: MOOP internal paths → Route through local tracks.php with token
                    //
                    // The STORED uri starts with "/<folder>/" (e.g. "/moop/data/genomes/…"): that is a
                    // marker meaning "this site", written at registration and kept that way on purpose
                    // (lib/jbrowse/gene_set_functions.php, admin/api/jbrowse_register_assembly.php) so
                    // the ~300 stored configs never need rewriting. So it is MATCHED by the folder name
                    // and EMITTED with the link prefix (moop_url_base()) -- "/moop" today, "" for a site
                    // served at its domain's root.
                    // Local filesystem paths always stay local — remote files are registered
                    // with their https:// URL directly and are handled by CASE 1.
                    if (preg_match("#^/{$site}/data/tracks/(.+)$#", $uri, $matches)) {
                        $file_path = $matches[1];
                        if (($q = strpos($file_path, '?')) !== false) {
                            $file_path = substr($file_path, 0, $q);
                        }
                        if ($collect) { $claims['tracks:' . $file_path] = true; continue; }
                        if ($session_local) {
                            $value['uri'] = moop_url_base() . '/api/jbrowse2/track_file.php?' . $session_query($file_path);
                            continue;
                        }
                        // Token bound to THIS file.
                        $token = generateTrackToken($organism, $assembly, $file_path);
                        $value['uri'] = moop_url_base() . "/api/jbrowse2/tracks.php?file=" . urlencode($file_path) . '&token=' . urlencode($token);

                    } elseif (preg_match("#^/{$site}/data/genomes/(.+)$#", $uri, $matches)) {
                        // CASE 3b: genome data (sequence, gene track, trix index) -> genome_file.php,
                        // which checks this token. nginx no longer serves data/genomes/ directly;
                        // until 2026-10-20 it did, and the token appended here was decorative.
                        $file_path = $matches[1];
                        if (($q = strpos($file_path, '?')) !== false) {
                            $file_path = substr($file_path, 0, $q);
                        }
                        if ($collect) { $claims['genomes:' . $file_path] = true; continue; }
                        if ($session_local) {
                            $value['uri'] = moop_url_base() . '/api/jbrowse2/genome_file.php?' . $session_query($file_path);
                            continue;
                        }
                        $token = generateTrackToken($organism, $assembly, 'genomes/' . $file_path);
                        $value['uri'] = moop_url_base() . "/api/jbrowse2/genome_file.php?file=" . urlencode($file_path) . '&token=' . urlencode($token);

                    } elseif (preg_match("#^/{$site}/#", $uri)) {
                        if ($collect) continue;
                        // CASE 4: Other MOOP paths served directly by MOOP.
                        // Token is decorative here (not routed through tracks.php); bind to the path.
                        $token = generateTrackToken($organism, $assembly, $uri);
                        $separator = strpos($uri, '?') !== false ? '&' : '?';
                        $value['uri'] = moop_url_base() . substr($value['uri'], strlen("/{$site}"));
                        $value['uri'] .= $separator . 'token=' . urlencode($token);
                    }
                    // CASE 5: Other paths (relative, absolute) → Leave unchanged
                }

            } else {
                // Recurse into nested adapter structures
                $value = addTokenToAdapterUrls($value, $organism, $assembly, $track_access_level, $for_browser, $claims);
            }
        }
    }
    return $adapter;
}

/**
 * Is this web address there? For track registration: which index (.tbi or .csi) sits beside a
 * track file on the tracks server. A tracks-server address is asked SIGNED, exactly as the
 * browser would fetch it (the server refuses an unsigned request); any other address as is.
 *
 * true  = it answered with the file (200/206)
 * false = it answered "no such file" (404; tracks.php answers 400 for a path that does not exist)
 * null  = no clear answer (unreachable, a timeout, refused) -- the caller must not read that as "missing"
 */
function moop_jbrowse_remote_file_status(string $uri, string $organism, string $assembly): ?bool {
    if (!preg_match('#^https?://#i', $uri) || !function_exists('curl_init')) return null;
    try {
        $signed = addTokenToAdapterUrls(['f' => ['uri' => $uri]], $organism, $assembly, 'PUBLIC', false)['f']['uri'];
    } catch (Throwable $e) {
        return null;   // no signing key: cannot ask the tracks server
    }
    $ch = curl_init($signed);
    // Never keep the body: a tracks.php older than 2026-12-16 answered bytes=0-0 with the WHOLE file
    // (a 325 MB bigWig ran this out of memory). Stop after 1 KB; the status code is all we need.
    $got = 0;
    curl_setopt_array($ch, [CURLOPT_RANGE => '0-0', CURLOPT_FOLLOWLOCATION => true,
                            CURLOPT_MAXREDIRS => 3, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15,
                            CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$got) {
                                $got += strlen($chunk);
                                return $got > 1024 ? 0 : strlen($chunk);   // 0 = stop the transfer
                            }]);
    curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($code === 200 || $code === 206) return true;
    if ($code === 404 || $code === 400) return false;
    return null;
}
