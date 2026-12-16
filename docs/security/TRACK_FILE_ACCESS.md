# Genome-browser track files: access, proxy, token-free addresses

How JBrowse 2 in MOOP fetches its files (genome sequence, tracks, indexes, text-search files)
from this site and from an optional separate tracks server, and how access is checked on each.

## Token mode (the default)

Every file address `api/jbrowse2/config.php` gives the browser carries `?token=<JWT>`
(`addTokenToAdapterUrls()`, `lib/jbrowse/track_urls.php`). The token is RS256-signed
(`lib/jbrowse/track_token.php`, keys in `certs/`), scoped to one organism + assembly, valid
`jbrowse2.token_expiration` seconds (default 3600). MOOP only mints one for an assembly the viewer
may open. `api/jbrowse2/tracks.php` (here and on the tracks server) checks the token's scope
against the file's path, refuses `..` / `//` traversal and enforces a realpath base-dir check.

The drawback: tokens sit in access logs, browser history and any shared JBrowse link, valid for
the whole expiry. Session mode removes them.

## Same-origin proxy to the tracks server

Setting: `tracks_server.proxy_path` (default `''` = off), e.g. `api/jbrowse2/tracks-proxy`.

Without it, the browser fetches remote tracks directly from the tracks server: a different
origin, so CORS applies (the tracks server's allowed origin must exactly match the page's scheme +
host + port), every visitor must be able to resolve and reach that server, and it must be exposed
to the internet for outside visitors. With it, the browser fetches from MOOP's own origin and
nginx forwards server-to-server: no CORS, no preflight, no allow-list to keep in step, and the
tracks server can stay on the internal network. Tokens are still minted and checked exactly as
before; only the browser-facing base of each address changes.

The nginx location (in the site's server block; placeholders in angle brackets):

```nginx
location ^~ /<prefix>/api/jbrowse2/tracks-proxy/ {   # ^~ beats the .php regex location
    proxy_pass            https://<tracks-server>/<path>/;
    proxy_set_header      Host <tracks-server-name>;
    proxy_ssl_server_name on;
    proxy_ssl_name        <tracks-server-name>;
    proxy_http_version    1.1;
    proxy_buffering       off;                      # stream byte-range responses
}
```

Put it under `/api/jbrowse2/` so the rate-limit map classes it "jbrowse"; elsewhere it is a
"page", and one genome view would exceed that limit (see [BOT_PROTECTION.md](BOT_PROTECTION.md)).
Order: add the location, reload, confirm a token address answers 206 through it, and **only
then** set `proxy_path`. Setting it first 404s every remote track. All track bytes then flow
through the MOOP host; with `proxy_ssl_verify off` the inside hop is not certificate-checked.

## Session mode (no token in the address)

The browser asks by path only; the file endpoint checks the visitor's live session. The address
names organism + assembly + file, because a file's path does not reliably name its assembly
(files can sit under another accession's folder).

**The rule, one copy** (`lib/jbrowse/track_allow.php`): a viewer may fetch a file exactly when
the browser setup `config.php` would build for them right now lists it: sequence, tracks,
indexes, text-search files. It is computed by the same code that builds that setup
(`moop_jbrowse_track_visible()` + `addTokenToAdapterUrls()` in collect mode), so it cannot drift
from what the browser shows. Checking only organism + assembly would leak: collaborator-only
tracks can sit on a public assembly.

- **Cache:** each list is cached in `<cache_path>/jbrowse_allowed_files/`, keyed by assembly,
  access level, this organism's part of the viewer's access list, and the modification times of
  `organism_assembly_groups.json` and `access_rules.json`. Visitors with the same answer share one
  list (every public visitor shares one). Trusted `MOOP_TRACK_ALLOW_TTL` (5 minutes), so access
  changes reach open browsers within that (tokens: an hour). A file missing from a list older than
  15 s triggers one fresh look (a track just registered). Housekeeping prunes lists older than a day.
- **Read-only session** (`moop_jbrowse_session_readonly()`): hundreds of parallel range requests
  must not queue on the PHP session lock.
- **Fails closed** on anything malformed.

## Local files

Setting: `jbrowse2.session_track_urls` (default `false`; Admin -> Manage JBrowse -> Tracks Server).
No nginx change needed. Local addresses become `api/jbrowse2/genome_file.php` /
`api/jbrowse2/track_file.php` `?organism=&assembly=&file=`. With no token they set the
`$SESSION_CHECK` hook and hand over to `tracks.php` for path checks, serving and Range (one copy).
`tracks.php` alone, and on the tracks server, still demands a token: only a MOOP-side wrapper sets
the hook. A request that still carries a token is checked as before. Off = byte-identical config.

## Remote tracks server: nginx auth_request

Setting: `tracks_server.session_auth_path` (default `''`), e.g. `api/jbrowse2/tracks-auth`.
Needs `jbrowse2.session_track_urls` on and `tracks_server.enabled` + `url` set.

Flow: the browser asks `<prefix>/api/jbrowse2/tracks-auth?organism=&assembly=&file=` with its
session cookie. nginx first makes an internal subrequest to `api/jbrowse2/track_auth.php`:

- 403 -> the visitor gets 403.
- 200 -> the script has checked the file against the viewer's list (`remote:` claims), minted a
  per-file token for the server-to-server hop, and returned `X-Track-File` and `X-Track-Token`.
  nginx fetches `tracks.php?file=$X-Track-File&token=$X-Track-Token` from the tracks server.

The browser never sees the token, and it is not in this server's access log. nginx uses the file
name the script approved, never its own parse of the address, so the two cannot disagree. The
script refuses any address that is not exactly organism, assembly and file, once each, and refuses
a direct request (no `MOOP_ORIGINAL_URI` from nginx). The `Cookie` header is not forwarded.

Template: `docs/nginx/moop-tracks-auth.conf.example` (two locations; replace the tracks server
address and name, the site folder and the php-fpm upstream). Keep the proxy location too: genome
browsers opened before the switch keep their token addresses until they reload.

## Turning it on

1. `jbrowse2.session_track_urls = true`: this site's own files, at once.
2. For a tracks server: deploy the auth locations as root (`nginx -t`, reload), then set
   `tracks_server.session_auth_path`. **Never the other way round:** the setting first breaks
   every remote track.
3. Run setup-check (`setup-check.php`) to confirm.

Not changed by session mode: the gene-page picture service (`$for_browser = false`) and the
tracks server, which still checks a per-file token, now minted per request.

## setup-check

Once `session_auth_path` is set, every remote track depends on the nginx location, so setup-check
runs `scripts/tracks_auth_probe.php`: two real requests with no login, as a public visitor's
browser makes them. A remote file a public setup lists must answer 206/200; the same name with a
suffix no setup lists must be refused (403). Failure tells you to deploy the example or clear the
setting. Not in use = no test.

## CSP

A remote tracks server's origin is in `connect-src` only while browsers contact it directly. With
the proxy or session mode, browsers connect only to `'self'`, and it can be dropped.
`connect-src` must keep `data: blob:` for JBrowse's workers either way.
