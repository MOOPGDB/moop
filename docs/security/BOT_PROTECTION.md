# Bot protection: crawlers, scrapers and rate limits

What is protected here is **capacity**, not secrecy. Restricted data is already protected by
access control (a restricted gene page answers "not found" however its address was found), and
public gene IDs are in the public downloads anyway. The threat is load: every gene page is several
SQLite queries, every export or download far more, and memory runs out before CPU under load
(see [LOAD_RESILIENCE.md](LOAD_RESILIENCE.md)).

The modern problem is the AI-training crawler: it requests every address it can find, often from
thousands of addresses at once, with browser-like User-Agents, and ignores robots.txt. Per-address
limits alone cannot stop that; a challenge that costs a real browser nothing and a mass crawler a
lot can. So the protection is layered, each layer catching what the one before lets through.

## Layers

| # | Layer | Stops | Where | Cost to real users |
|---|---|---|---|---|
| 1 | `robots.txt` | polite crawlers (search engines, honest AI bots) | repo file, served by nginx | none |
| 2 | Turnstile human check | mass crawlers spread over many addresses | MOOP (`lib/human_check.php`) | about a second, once per browser session; usually invisible |
| 3 | Per-address rate limits | any single client hammering the site | nginx | none at human speed |
| 4 | The "heavy" group | bulk exports, downloads, BLAST from one client | nginx, list kept in MOOP | someone fetching many files at once may be told to wait |
| 5 | System Monitor | knowing it is happening before the site is slow | root timer + admin page | none |

## robots.txt

`robots.txt` in the repo root. AI-training and AI-answer crawlers are disallowed entirely; search
engines may index the descriptive pages (home, organisms, groups) but not the generated ones (gene
pages, search, exporter, BLAST, downloads, `api/`). It points bulk users at the Downloads page and
the Data Exporter instead.

The repo copy is written with the `/moop/` link prefix and is the template for every site:
`scripts/build_robots.php` rewrites the prefix for a site served at another path (or at its
domain's root) and can combine several sites on one host. nginx serves it at `/robots.txt`
(the rate-limit server config installs that location).

## Human check (Cloudflare Turnstile)

Files: `lib/human_check.php` (the decision, the safe return address, Cloudflare's `siteverify`
v0 call), `verify-human.php` + `tools/pages/verify_human.php` + `js/verify-human.js` (the
challenge page), `lib/crawler_verify.php` (genuine search-engine crawlers).

- **Who is checked:** anonymous visitors only. Logged-in users are never checked, and addresses in
  `auto_login_ip_ranges` are auto-logged-in, so they are never checked either. The admin's
  "view as PUBLIC" preview is exempt.
- **Once per browser session.** A pass is kept in the session and in a signed browser-session
  cookie (per site, `moop_cookie_name('MOOPHUMAN')`), so an idle PHP session expiring does not
  ask again. It lasts `HUMAN_CHECK_PASS_TTL` (12 hours).
- **Page loads vs scripts:** a page load (GET, HTML wanted, not AJAX, not `api/`) is redirected
  to `verify-human.php`. Anything a script makes (AJAX, `api/`, a POST) gets a JSON **403** it can
  read, never a 302 to an HTML page it cannot follow.
- **Always open:** `verify-human.php`, `login.php`, `logout.php`, the Not found page (nginx serves
  it for every unknown address; a redirect cannot happen inside an error page) and `llms.php` (the
  assistants' guide).
- **The agent API (`api/v1/`)** is for scripts and assistants acting for one person; they name
  themselves in the User-Agent and are not checked. A caller that presents itself as a plain web
  browser *is* checked, because a scraper spread over many addresses with browser User-Agents is
  invisible to per-address limits. Its expensive endpoints are in the heavy group.
- **Search engines:** a request claiming to be Google's, Bing's or DuckDuckGo's crawler is
  verified (reverse + forward DNS for Google and Bing; DuckDuckGo's published address list,
  refreshed weekly by housekeeping), cached per address for a day. A verified crawler may fetch
  pages only, never API, AJAX or downloads.
- **Cloudflare unreachable:** only this server's own failed call counts as an outage (a visitor
  cannot claim one). The visitor is let in for `HUMAN_CHECK_FAILOPEN_TTL` (10 minutes) and asked
  again after; the nginx limits are the backstop for that window.
- **Return address:** only a same-site path (one leading `/`, no scheme, host, backslash or
  control characters); anything else goes to the site home. This closes an open redirect.
- **Known gap:** the check runs after the PHP session starts, so a cookie-less bot creates a
  session file per request before being turned away. The nginx limits bound how many.

**Turning it on:** put the keys in `config/secrets.php` (`$secrets['turnstile']['site_key']` and
`['secret_key']`), then Admin -> Site Configuration -> Cloudflare Turnstile -> enabled. The secret
is only ever read from `secrets.php`; Site Configuration never writes it to
`config_editable.json`. Cloudflare's published test keys work on any hostname, so the whole flow
can be tested before launch. The CSP must allow `https://challenges.cloudflare.com` in
`script-src` and `frame-src` (the shipped header config does).

## Per-address rate limits (nginx)

`docs/nginx/moop-ratelimit-http.conf` (http context: zones, request classes, exempt ranges) and
`docs/nginx/moop-ratelimit.conf` (server context: the limits and `/robots.txt`). Only PHP is
limited; static files never are. Requests are classed by address:

| Class | What | Rate / burst per address |
|---|---|---|
| page | gene, organism, search pages | 2/s, burst 30 |
| api | AJAX (cross-organism search fans out) | 10/s, burst 150 |
| jbrowse | genome browser config, sequence ranges, track files (`/api/jbrowse2/`) | 30/s, burst 300 |
| heavy | `rate_limit_heavy` scripts | 20/min, burst 10, 3 at once |
| any PHP | requests in flight from one address | 20 |

Bursts are served with `nodelay`, so a person's quick clicks never wait; over the limit is a
**429**. Addresses in `auto_login_ip_ranges` are never limited.

Every location in the server block inherits these limits because none sets its own; a location
that ever sets its own `limit_req`/`limit_conn` silently drops all of them for itself. When
testing, serve a real file (`try_files`): a test location that answers with `return` bypasses
`limit_req` entirely, because the rewrite phase runs first.

## The heavy group

`rate_limit_heavy` in `config/site_config.php`: exports, downloads, sequence retrieval, BLAST,
Primer BLAST, the costly `api/v1/` endpoints and the gene-page picture. Admins add or remove
entries on Admin -> System Monitor, which recommends candidates from what each page measurably
costs. **A new export or download endpoint belongs in this list**, or it only gets the page limit.
`moop_monitor_class()` mirrors nginx's class map order; change both together.

## Installing

1. `sudo scripts/install_monitor.sh` (README Quick Start step 7) installs the security headers +
   CSP, the rate limits + robots.txt, and the System Monitor's root collector. Safe to re-run.
   (`scripts/install_nginx_limits.sh` installs the limits alone; `--remove` undoes them.)
2. MOOP never edits nginx itself. It publishes what it wants (`<cache_path>/nginx_wanted.json`:
   the exempt ranges and the heavy list) on every Site Configuration save and from housekeeping;
   the root collector applies it to nginx within a minute (`nginx -t`, reload, or restore).
3. One collector serves every MOOP site on a host; the install scripts refuse to take over the
   nginx files from another site's collector unless given `--move-here`.

## setup-check

Section "Protection & System Monitor": collector installed and sampling, rate limits follow the
auto-login ranges, per-address limits installed, CSP present, http -> https redirect. Apache: the
equivalents are not written yet, and setup-check says so.
