<?php
/**
 * Gene page picture: genome-browser tracks around one gene, drawn by the moop-jbimg service.
 *
 *   GET  api/gene_track_picture.php?organism=O&gene=G[&assembly=A&gene_set=S][&download=1]
 *        -> the picture (SVG) if it has been drawn; otherwise 404 JSON {state: "not_drawn" | "off"}
 *   POST the same fields (+ CSRF token; jQuery sends it) -> draws it if needed, then JSON
 *        {ok: true, url} | {ok: false, busy, error}
 *        Anonymous visitors (Turnstile on) also send cf-turnstile-response from a widget rendered with
 *        action 'gene_picture'; without a valid one: 403 {human_required: true, sitekey} -- show the widget.
 *
 * Drawing is POST-only on purpose: a crawler following links never starts a drawing (3-5 s and
 * ~300 MB each, one at a time per host). Which gene, and whether this visitor may see it, is
 * decided by moop_gene_lookup() -- the gene page's own rule. The tracks are PUBLIC-only (the settings
 * allow nothing else), so one cached picture serves everyone who may see the gene.
 *
 * Settings: Admin -> Manage JBrowse -> "Gene page picture". Drawing + cache:
 * lib/gene_track_picture_draw.php. In rate_limit_heavy (config/site_config.php).
 */
include_once __DIR__ . '/../tools/tool_init.php';
require_once __DIR__ . '/../lib/gene_lookup.php';
require_once __DIR__ . '/../lib/gene_track_picture_draw.php';
require_once __DIR__ . '/../lib/human_check.php';   // moop_human_check_config(), moop_human_check_siteverify()

function gtp_json(array $body, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_SLASHES);
    exit;
}

$is_post  = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$in       = $is_post ? $_POST : $_GET;
$organism = (string)($in['organism'] ?? '');
$gene_in  = (string)($in['gene'] ?? '');
if ($is_post) csrf_protect(true);
header('X-Robots-Tag: noindex');

$lookup = moop_gene_lookup($organism, $gene_in, (string)($in['assembly'] ?? ''), (string)($in['gene_set'] ?? ''));
// Not found, not allowed, ambiguous: one answer, so a restricted gene cannot be shown to exist.
if (($lookup['status'] ?? '') !== 'ok') gtp_json(['ok' => false, 'state' => 'off', 'error' => 'No such gene.'], 404);
$row      = $lookup['row'];
$assembly = (string)$row['genome_accession'];
$gene_set = (string)($row['gene_set_name'] ?? '');
$gene     = (string)$row['feature_uniquename'];

/** Anonymous visitors: at most this many NEW drawings per hour (a person reads a few genes, not hundreds). */
const GTP_ANON_DRAWS_PER_HOUR = 20;

// A drawing costs 3-5 s of the host's one picture service, so it needs a person -- not just a browser
// that passed the once-a-visit check (12 h). Anonymous visitors solve a FRESH Turnstile check for each
// drawing, tagged action 'gene_picture' so a token from another page cannot stand in (Cloudflare tokens
// are single-use, so one cannot be replayed either), plus an hourly cap. Signed-in and institute
// (auto-login) visitors are never checked -- the message form's rule (tools/feedback.php).
// A picture that is already drawn costs nothing: it is answered before any check.
if ($is_post) {
    $cached = moop_gtp_picture($organism, $assembly, $gene_set, $gene, false);
    if (!empty($cached['off'])) gtp_json(['ok' => false, 'error' => $cached['error']], 404);
    $ts = moop_human_check_config();
    if (!$cached['ok'] && $ts !== null && !is_logged_in()) {
        $hour = (int)floor(time() / 3600);
        $n = ($_SESSION['gtp_draws']['h'] ?? 0) === $hour ? (int)$_SESSION['gtp_draws']['n'] : 0;
        if ($n >= GTP_ANON_DRAWS_PER_HOUR) {
            gtp_json(['ok' => false, 'error' => 'You have drawn many pictures this hour; please try again later, or sign in.'], 429);
        }
        $token = (string)($_POST['cf-turnstile-response'] ?? '');
        // 'unreachable' (this server could not ask Cloudflare) lets it through, as the page check does;
        // the hourly cap and the nginx heavy limit still apply.
        if ($token === '' || moop_human_check_siteverify($ts['secret_key'], $token, $_SERVER['REMOTE_ADDR'] ?? '', 'gene_picture') === 'fail') {
            gtp_json(['ok' => false, 'human_required' => true, 'sitekey' => $ts['site_key'],
                      'error' => 'Please confirm you are a person to draw this picture.'], 403);
        }
        $_SESSION['gtp_draws'] = ['h' => $hour, 'n' => $n + 1];   // counted when the check passes
    }
}

// Access is decided; drawing can wait up to ~40 s and must not hold this visitor's session lock.
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

$url = moop_url('api/gene_track_picture.php') . '?' . http_build_query(
    ['organism' => $organism, 'assembly' => $assembly, 'gene_set' => $gene_set, 'gene' => $gene]);

if ($is_post) {
    $r = moop_gtp_picture($organism, $assembly, $gene_set, $gene, true);
    if (!$r['ok']) {
        // 200 + ok:false, never 5xx: nginx replaces a 5xx body with its own error page, and the visitor
        // must see the reason ("busy, try again" / what is missing).
        gtp_json(['ok' => false, 'busy' => !empty($r['busy']), 'error' => $r['error'] ?? 'Not drawn.'],
                 !empty($r['off']) ? 404 : 200);
    }
    gtp_json(['ok' => true, 'url' => $url, 'drawn' => !empty($r['drawn'])]);
}

$r = moop_gtp_picture($organism, $assembly, $gene_set, $gene, false);
if (!$r['ok']) gtp_json(['ok' => false, 'state' => !empty($r['off']) ? 'off' : 'not_drawn', 'error' => $r['error'] ?? ''], 404);

$file  = $r['file'];
$mtime = filemtime($file);
$etag  = '"' . dechex($mtime) . '-' . dechex(filesize($file)) . '"';
header('Content-Type: image/svg+xml');
header('X-Content-Type-Options: nosniff');
// Opened on its own, an SVG is a document: allow it nothing but its own inline styles.
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:");
header('Cache-Control: private, max-age=3600');
header('ETag: ' . $etag);
header('Vary: Accept-Encoding');
if (!empty($in['download'])) {
    $name = preg_replace('/[^A-Za-z0-9._-]/', '_', "{$gene}_genome_tracks") . '.svg';
    header('Content-Disposition: attachment; filename="' . $name . '"');
}
if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) { http_response_code(304); exit; }

// Stored gzipped (~10x smaller): sent as is to a browser that accepts gzip, unpacked otherwise.
if (stripos((string)($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''), 'gzip') !== false) {
    header('Content-Encoding: gzip');
    header('Content-Length: ' . filesize($file));
    readfile($file);
} else {
    readgzfile($file);
}
