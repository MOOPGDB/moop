# CLAUDE.md — AI Development Guide for MOOP

This file gives Claude (and other AI assistants) the context needed to work
effectively on this codebase without re-discovering its architecture each session.

---

## Who You Are on This Project

Work as an expert **bioinformatician** and an expert **web designer** at once. The users are
biologists. The data must be biologically right: gene vs transcript vs CDS, assembly and gene-set
versions, orthologs vs gene families, and what a curated ID really points to. The pages must be
clear to a first-time visitor. Flag anything that is biologically wrong or confusing to read, not
just code that is broken.

---

## What This Project Is

**MOOP** (Many Organisms One Platform) is a PHP web application for displaying
genome assemblies, genes, mRNAs, and functional annotations across multiple
organisms. It integrates with **JBrowse2** (genome browser) and **Galaxy**
(bioinformatics workflows). Access to data is controlled: not all organisms or
assemblies are public.

- Web root: the checkout itself (this server's paths: `CLAUDE_SITE.md`, imported at the end).
- Users file: `users.json` — bcrypt-hashed passwords, kept **OUTSIDE the served document root**
  (moved out 2026-07-17). php-fpm (`httpd_t`) both reads and writes it (Manage Users), so it
  needs SELinux `httpd_sys_rw_content_t` + a persistent `semanage` rule — see
  `scripts/fix_moop_selinux.sh`. A plain `chmod` will NOT make it writable; under SELinux the
  label decides — a read-only `httpd_sys_content_t` label (what a `mv` from the docroot leaves
  behind) is exactly what 500'd Manage Users on 2026-07-17. The path is config-driven:
  `site_config.php` default, overridable via the `users_file` key in `config_editable.json`.
  The old docroot deny rules in `docs/nginx|apache/moop-security.conf` are kept as
  defense-in-depth against a stray copy ever landing back in the docroot.
- Organism data: `organisms/{organism}/{assembly}/`
- SQLite databases: one per organism at `organisms/{organism}/organism.sqlite`
  (opened **read-only** — `PDO::SQLITE_OPEN_READONLY`; the web workload is queries only)

---

## Working economically — sessions run on a usage limit

Every step resends the whole conversation, so long sessions full of output burn the limit fast.
- **Checks short by default:** `curl` + `grep -c`/counts, `tail`/`head`, `wc`; never dump whole pages,
  files or logs. Screenshots/puppeteer only for genuinely visual changes (§12b), and say so first.
- **One topic per session.** When a topic is done (or before the limit runs out), write a handoff
  memory — state, decision pending, exact next step — then the user runs `/clear`.
- Broad searches: a helper agent, bring back only the conclusion.

---

## Directory Structure

```
moop/
├── admin/              Admin-only pages and controllers
│   ├── admin_init.php      Bootstrap for all admin pages (ONE include at top)
│   ├── admin_access_check.php  Verifies admin role, redirects otherwise
│   ├── api/            AJAX endpoints called from admin JS
│   └── pages/          HTML content files (no <html>/<body> tags)
├── api/                Public/authenticated API endpoints
│   └── jbrowse2/       JBrowse2 track serving + config endpoints
├── config/
│   ├── site_config.php     DEFAULT config values (do not edit directly)
│   ├── config_editable.json  Admin-editable overrides (managed via UI)
│   ├── tools_config.php    Tool registry (which tools appear on which pages)
│   └── secrets.php         API keys etc. — NOT in git
├── includes/
│   ├── access_control.php  Auth functions + CSRF functions (loaded everywhere)
│   ├── ConfigManager.php   Singleton config class
│   ├── config_init.php     Bootstraps ConfigManager
│   ├── layout.php          render_display_page() — main template function
│   ├── head-resources.php  CSS/JS <head> content (used by both template systems)
│   ├── navbar.php          Top navigation bar
├── lib/                Shared PHP function libraries
│   ├── moop_functions.php      Organism/assembly listing helpers
│   ├── blast_functions.php     BLAST execution and result parsing
│   ├── functions_access.php    Access helpers (getAccessibleGeneSets, etc.)
│   ├── functions_database.php  PDO/SQLite query helpers
│   ├── functions_validation.php Input validation helpers
│   ├── functions_login_protection.php  Brute-force login protection
│   ├── functions_system.php    handleAdminAjax(), getWebServerUser(), permission helpers
│   ├── permission_check.php    Impact-based filesystem/SELinux checks (dashboard + manager)
│   ├── cache_paths.php         Resolves cache_path (caches live outside organisms/)
│   ├── housekeeping.php        Maintenance tasks — see §10 (interval-throttled, not per-session)
│   └── jbrowse/            JBrowse track management classes (lowercase — case matters)
├── tools/              Public/authenticated user-facing pages (controllers)
│   ├── tool_init.php       Bootstrap for all tool pages (ONE include at top)
│   ├── display-template.php  Calls render_display_page() from layout.php
│   └── pages/          HTML content files for tools
├── js/
│   ├── modules/        Per-feature JavaScript modules
│   │   ├── csrf.js         CSRF token auto-attach for jQuery AJAX
│   │   └── ...
│   └── *.js            Page-specific scripts
├── organisms/          Organism data directories (NOT in git typically)
├── metadata/           JSON metadata (groups, annotation config, taxonomy tree)
├── logs/               Error log + login_attempts.json
├── docs/               Architecture documentation
└── docs/plans/         Design plans + decision records the code cites (working notes are private)
```

---

## Core Architecture Patterns

### 1. Bootstrap Files — Always Use These

**For admin pages:**
```php
<?php include_once __DIR__ . '/admin_init.php'; ?>
```
This single line handles: session start, config load, admin auth check (redirects
non-admins), CSRF verification on POST, and common lib includes.

**For tool pages (non-admin):**
```php
<?php include_once __DIR__ . '/../tools/tool_init.php'; ?>
```
Handles: session start, config load, access_control load. Does NOT require login
— access control is done per-page based on what data is being shown.

### 2. The Template System — Use `render_display_page()`

The preferred (newer) pattern separates controller logic from display:

```
Controller (tools/blast.php or admin/manage_users.php)
  → loads data, checks access, prepares $data array
  → calls render_display_page() or include display-template.php

layout.php: render_display_page($content_file, $data, $title)
  → outputs complete HTML page with all libraries loaded
  → includes the content file with $data extracted as variables

Content file (tools/pages/blast.php or admin/pages/manage_users.php)
  → pure HTML/PHP display, no <html>/<head>/<body> tags
  → uses variables that were extracted from $data
```

**Adding a new admin page:**
1. Create `admin/manage_foo.php` — include `admin_init.php`, load data, call `render_display_page()`
2. Create `admin/pages/manage_foo.php` — HTML content only
3. Add `csrf_input_field()` to every `<form method="post">` in the content file
4. CSRF is verified automatically in `admin_init.php` — no extra code needed

**Adding a new tool page:**
1. Create `tools/foo.php` — include `tool_init.php`, check access, load data
2. Create `tools/pages/foo.php` — HTML content only
3. Register in `config/tools_config.php` if it should appear in tool menus

### 3. ConfigManager — All Configuration Through This

```php
$config = ConfigManager::getInstance();
$path   = $config->getPath('organism_data');   // filesystem paths
$str    = $config->getString('siteTitle');      // strings
$arr    = $config->getArray('sequence_types');  // arrays
$bool   = $config->getBoolean('jbrowse2.enabled'); // dot-notation for nested
```

Never read `site_config.php` directly. Never use raw array access on config.
Editable settings go through `config/config_editable.json` (managed via Admin UI),
which is merged over `site_config.php` defaults at startup.

### 3b. Links — always moop_url_base() / moop_url(), never the folder name

Every link starts with `moop_url_base()` (`"/moop"`, or `""` for a site served at its domain's
root) — `moop_url('tools/blast.php')`, or `<?= moop_url_base() ?>/tools/…` in a template. The
`site` setting is the FOLDER name (cookies, caches, site-data dirs), NOT the start of a link;
`"/$site/…"` breaks the moment a site moves to its own address (an empty one gave `//tools/…`).
Folder paths still use `root_path`/`site_path`. Setting: `link_prefix` (2026-11-09).
A content page linking to ANOTHER site writes `{name}/…` (e.g. `href="{simrbase}/tools/blast.php"`);
the address comes from `linked_sites` (Site Configuration -> Linked sites), so that site moving is
one setting (`moop_linked_sites_expand()`, lib/content_pages.php, 2026-11-13). Moving a
site: `docs/plans/archive/MOVE_SITE_TO_OWN_ADDRESS.md` — all three sites moved by 2026-11-25; leftovers in the work list §0. A site at its own address needs `/robots.txt` and `/favicon.ico` rules in its server block (setup-check tests the favicon, 2026-11-30).

### 4. Access Control Model

Levels (in order of privilege):
- `PUBLIC` — no login required; only public assemblies visible
- `IP_IN_RANGE` — auto-logged in based on IP; full data access, no admin panel
- `COLLABORATOR` — logged in; access to specific organisms/assemblies in `users.json`
- `ADMIN` — logged in; full access + admin panel

Key functions (from `includes/access_control.php`):
```php
is_logged_in()                         // bool
get_access_level()                     // 'PUBLIC' | 'COLLABORATOR' | 'ADMIN' | 'IP_IN_RANGE'
has_access('COLLABORATOR')             // bool — checks level hierarchy
has_assembly_access($organism, $asm)   // bool — checks groups + user access list
require_access('COLLABORATOR')         // exits/redirects if not met
is_public_assembly($organism, $asm)    // bool — any of its gene sets public ("public": true or PUBLIC group)
```

Assembly visibility is controlled by `metadata/organism_assembly_groups.json`.
Each entry in that file is ONE GENE SET (`organism`, `assembly`, `gene_set`, `groups`, and an
optional `public`). An entry is public — visible to anyone, no login — when it has
`"public": true` (how entries are marked today; set with the public toggle on Admin → Manage
Groups, `admin/api/toggle_gene_set_public.php`) OR its `groups` include the legacy name `PUBLIC`
(`entry_is_public()`). Groups themselves (`Planaria`, ...) only decide which COLLABORATORS see
what; a group name does not make anything public. Roll-ups: `is_public_assembly()` /
`is_public_organism()` are true if ANY of their gene sets is public; `is_public_gene_set()` is the
exact one. Below the gene set, an analysis (expression experiment, image set) or content page can
only NARROW visibility, via `metadata/access_rules.json` (`moop_dataset_visible()`).

⚠️ Do not judge "is this public?" by grepping the file for `PUBLIC`: on 2026-11-24 that found 1
public entry where 62 of 95 are public (it nearly sent a tour back to the drawing board). Ask the
code (`is_public_assembly()` etc. from the CLI), or Admin → Manage Groups.

### 5. CSRF Protection

**Already centralized** — added in the security hardening sprint:
- Token is generated in `access_control.php` on every page load
- `admin_init.php` calls `csrf_protect()` on every POST automatically
- jQuery AJAX calls automatically include the token via `js/modules/csrf.js`
- The `<meta name="csrf-token">` tag is emitted by `head-resources.php`

**When adding new forms:**
- Add `<?= csrf_input_field() ?>` inside every `<form method="post">` tag
- That's it — verification is already handled centrally

**When adding new admin AJAX endpoints (`admin/api/*.php`):**
- Include `admin_init.php` — CSRF is verified automatically
- jQuery will send the token as `X-CSRF-Token` header automatically

### 6. Admin page styling — use the shared card classes

Admin section cards use **one** treatment, defined in `css/admin-cards.css` and loaded globally
from `includes/head-resources.php` (NOT per-page `page_styles` — a per-page opt-in is exactly how
this drifted before, because a new page simply forgets it).

```html
<div class="card adm-card mb-3">
  <div class="card-header adm-head"><h5 class="mb-0">Section title</h5></div>
```

- `.adm-head` — the default. Quiet teal wash, dark text, left accent rule.
- `.adm-head-warn` / `.adm-head-danger` — **only** when the card reports something that needs
  attention or is actually broken, and typically only when the card renders conditionally on that
  state. A card is not red because it is about tracks.

Do NOT reach for `bg-primary text-white`, `bg-info bg-opacity-10`, `bg-warning-subtle` or a new
page-local class. Those four idioms coexisted across the admin pages until 2026-07-21 (commit
b2a2474 unified 81 headers across 16 files); `manage_jbrowse.php` alone had eight cards in seven
colours, so colour signalled nothing and the one genuinely broken-state card was lost among them.
If a card needs something the shared classes lack, **add it to `css/admin-cards.css`** so every page
gets it — do not start a fifth idiom in a page-local stylesheet. That is how `cfg-head` happened.

**Colors go through the palette variables — never a hex literal for the main color.** Since
2026-11-05 a site can set its own colors (Site Configuration → Site Colors, `theme_colors`,
`lib/theme_colors.php`): one main color recomputes `--moop-tool-header`, `--moop-tool-hover`,
`--moop-organism-header`, `--moop-main-rgb` (use `rgba(var(--moop-main-rgb), 0.07)` for washes),
`--moop-main-dark`, `--moop-main-tint`, `--moop-main-lightest`, plus assembly/action colors. Every
teal on the site was moved onto these (simrbase proven identical: computed colors in a browser
on 30 pages, and every changed file equal once the variables resolve). A new `#0891b2` in a page
stays teal on a green site. DATA colors are deliberately not themed (expression scale, gene-type
chips, result-count badges) — they mean the same thing on every MOOP site.

**Amber = attention** (2026-11-25): `--moop-attention-*` (fill, hover, wash, borders, text) and
`.btn-attention`, for controls and notes to be seen first (genome browser New window, Expand column,
MOOPmart's prefill note, stale assignments). Its own setting (Site Colors → Attention), not derived from
the main color, so "look here" keeps its meaning on any theme. Never type an amber hex.

**`tools/` pages are deliberately different** — solid teal fill with white text, bolder than the
admin wash, because public pages announce while admin pages get out of the way. Do not "unify" the
two. Note the tools colours are still 24 inline hex literals rather than shared classes; the plan to
promote them is in `docs/plans/ADMIN_UI_FOLLOWUPS.md` §6.

### 7. JavaScript Conventions

- JS goes in `js/modules/` (per-feature) or `js/` (page-specific)
- Never embed JS logic in PHP files — use inline_scripts only for PHP→JS variable passing
- **No inline `on*=` handlers** (onclick, onsubmit, onerror...) in templates or JS-built HTML — they
  keep `'unsafe-inline'` in the CSP. Page logic: a listener in the page's JS file. The common cases
  are declarative and handled site-wide by `js/modules/utilities.js`: `data-confirm="Question?"`
  on a form/button/link (asked in the capture phase, before the page's own listeners),
  `data-action="reload"`, `data-click="#id"`, `<img data-fallback="next|#id">`.
- Pass PHP values to JS via `inline_scripts` in the `$data` array:
  ```php
  'inline_scripts' => [
      "const sitePath = '/moop';",
      "const organism = '" . addslashes($organism_name) . "';",
  ]
  ```
- Load page-specific JS via `page_script` in the `$data` array
- All pages get: jQuery, Bootstrap, DataTables, and `js/modules/csrf.js` automatically

### 7b. Visitor-facing text goes through t() — the rule for new code (2026-11-04)

Any text a VISITOR can see — page text, buttons, placeholders, `title`/`aria-label`, messages —
is written as `<?= t('Log In') ?>`, not typed bare into the template. That is what lets a site
with more than one language (cuttingclass) show it in Spanish; on simrbase (English only) `t()`
returns the same bytes, so nothing changes. Functions are in `includes/config_init.php`, the
catalog and spreadsheet in `lib/i18n.php`; plan in `docs/plans/CUTTINGCLASS_PLAN.md` §5b.

- `t()` escapes (ENT_COMPAT) — use it in HTML text and double-quoted attributes. `t_plain()` does
  not — for code that escapes for itself. `t_markup('across %s organisms', '<strong>85</strong>')`
  for a sentence with markup inside: the markup is an argument, never part of the English.
- **One whole sentence per call**, with sprintf placeholders for what varies
  (`t('Showing %d of %d hits', $n, $total)`) — never glue fragments ("Showing " . $n . " of"),
  which no translator can reorder. Plurals: two calls chosen by the count.
- **The English must be a literal** (`t('…')`, not `t($var)`), or the source scan cannot list it.
  Text from config (tool names, menu labels) goes through `t_plain()` where it is printed.
- **Not wrapped:** admin pages (always English), and DATA (gene names, annotations, organism
  descriptions) — that is never translated.
- **Already done for you:** `field_help()`, `help_modal()`, `help_modal_trigger()` and
  `page_purpose()` translate their own text. Pass plain English; don't wrap it again.
- **`?>` eats the newline after it.** A line ending in `<?= t('x') ?>` loses its line break —
  write `<?= t('x') . "\n" ?>` there, and run `scripts/render_compare.php` to prove simrbase
  is byte-identical.
- **CI checks it:** `php tests/i18n_unwrapped_check.php` lists visitor-template text not inside
  `t()` and fails on anything not in `tests/i18n_unwrapped_baseline.json` (the known leftovers
  of 2026-11-04, mostly the English-only sysadmin help). Wrap new text; if a piece truly must
  stay as is, `--update` accepts it. The baseline should only shrink. It reads template HTML, not
  strings inside PHP code or JavaScript.
- **JavaScript:** `moopT('No matches found')` (plain), `moopTh()` (escaped, for HTML strings),
  `moopTm('Looking up %s…', html)` (markup as an argument) — `js/modules/utilities.js`. Same
  rules: a literal, whole sentences. The translations reach the browser only on a page in another
  language (`window.MOOP_I18N`, `includes/layout.php`).
- **Organism summaries** are not catalog text: an admin writes them per language in the organism
  dialog (`summary_lang` in `organism.json`); with none, a visitor gets that language's Wikipedia
  article via the English article's language link, then English.

### 8. Shell Command Safety

All shell commands use `escapeshellarg()` on every argument. Examples:
```php
$cmd = $blast_path . ' -db ' . escapeshellarg($db) . ' -evalue ' . escapeshellarg($evalue);
exec($cmd, $output, $return_code);
```
Never interpolate user input directly into shell strings.

### 8b. Every command-line PHP file starts with the CLI-only line

`scripts/` and `tests/` sit inside the document root, and nginx runs any `.php` there for anyone
who asks for its address (probed with a real file on all 3 sites, 2026-11-24). So every PHP file
meant for the command line has, as its first statement after `<?php` (after a `declare()` if any):

```php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
```

Until 2026-11-24, 15 files lacked it, including `strip_auto_public_access.php` and
`adopt_archived_gene_sets.php` (they change access and move data). They were safe from the web only
because `$argv` does not exist there and they crashed before writing — safe by accident.
`tests/smoke_tests.php` fails CI if any PHP file in `scripts/` or `tests/` lacks the line. A
command-line script anywhere else needs it too (the test does not look there).

### 9. Database Queries — Always Use Prepared Statements

```php
$dbh  = new PDO('sqlite:' . $db_file);
$stmt = $dbh->prepare('SELECT * FROM feature WHERE feature_id = ?');
$stmt->execute([$feature_id]);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
```
Never use `$dbh->query()` with user-supplied values interpolated in.

**Keep the schema lean — this is a deliberate choice, not an unfinished one.**
MOOP's data model optimises for a specific goal: many small per-organism databases that load
quickly and can be rebuilt independently as gene sets are updated. That is a different design
point from a fully normalised, general-purpose genomic schema — which buys interoperability
and expressiveness at the cost of size and load time. Both are reasonable; MOOP has
deliberately chosen the small-and-rebuildable end, and the schema should be read in that
light. See also `decision_one_db_per_organism` — one SQLite DB per organism, confirmed, not
to be re-litigated.

The practical rule: **bulk, per-feature data that is regenerable from source files does not
belong in the database.** The worked example is feature coordinates, which live in
`{gene_set}/feature_coords.tsv`, not in SQLite (`lib/moopmart_functions.php:654` says so
outright). It is regenerated from the GFF at JBrowse registration, costs nothing when unused,
and keeps `organism.sqlite` small.

So do **not** propose "just add a column" for that class of data as a simplification — it
reads like one, and it works against the goal the schema is built around. Where a flat file
creates a staleness risk, the answer is regeneration discipline (proactive build + a rebuild
control), not schema growth.

**Before optimising SQL, measure cold AND warm** (and check you are not measuring the disk). The search's unfiltered fast path is worth 2–3× on cold cross-organism searches — never send a filter by default. Figures and history: `docs/CLAUDE_HISTORY.md` §Query timings; `docs/plans/QUERY_PERFORMANCE.md`, `docs/plans/SEARCH_COST_MODEL_2026-07-31.md`.

### 9b. Say so when the code is bad — the user wants to know

**Standing instruction from the user (2026-07-23): "if you ever come across poorly written
code like this, please let me know. I want good, stable, functioning code."**

So when you are working near code that is fragile, duplicated, or quietly wrong, **report it
even when it is not what you were asked to do**. Do not silently work around it, and do not
"fix" it invisibly inside an unrelated change. Say what is wrong, what it breaks, and what
fixing it would cost — then let the user decide. They have consistently chosen the real fix
over the patch when given the choice.

**Flag on sight:** identity expressed positionally (column indexes) and DOM reads done page-wide in a UI that renders the same component many times. Name things instead (registries keyed by `key`, reads scoped to their own DataTables instance). **A workaround comment is a lead, not a conclusion** — check whether its reason still holds. The 2026-07-23 results-table story: `docs/CLAUDE_HISTORY.md`.

### 10. Housekeeping — Automatic Maintenance Tasks

`lib/housekeeping.php` runs maintenance tasks from `admin_init.php`. No cron jobs or
external setup required.

**Throttled by INTERVAL, not by session.** `HOUSEKEEPING_MIN_INTERVAL` is **1 hour**; results
persist to `logs/.housekeeping_status.json` and are hydrated cheaply into `$_SESSION` on
every admin page load. A long-lived session would otherwise outlive the interval and never
re-run.

**A run that dies is loud:** `flock` lock, per-run record in the status file, `housekeeping_health()` turns the card + a dashboard banner red. Background output goes to `/dev/null` on purpose — the record is the only place a death shows. Detail: `docs/CLAUDE_HISTORY.md`.

**This means dashboard health cards can be up to an hour stale.** That is by design —
expensive sweeps (the permission scan, the organism-tree walk) must never run on every
dashboard load. (It was 4 hours while tasks ran inline in the admin request; the run is now
spawned into the background, so the interval could tighten purely on freshness.) The dashboard is a router ("N issues → go look"), and the linked manager
page re-checks live. Say when a cached figure was taken; the permission card does.

**Adding a new housekeeping task:**
1. Write a function in `lib/housekeeping.php` (keep it fast — no network calls)
2. Add it to the `$tasks` array in `run_housekeeping()`

Current tasks (`run_housekeeping()`):
- `clean_temp_files` — deletes stale BLAST/MAFFT temp files (>24h old)
- `ensure_cache_dir` — creates/repairs the `cache_path` directory
- `snapshot_site_data` — copies changed site data to the backup directory
- `environment_check` — PHP extensions, JWT keys, CLI tools, composer deps
- `permission_check` — filesystem/SELinux impact scan → the dashboard pointer
- `refresh_annotation_caches`
- `refresh_organism_cache` — only if stale
- `ncbi_taxonomy_update`
- `jbrowse_indexes` — counts gene sets whose JBrowse registration is out of step with their
  `genes.gff` — the bgzip/tabix gene track, `feature_coords.tsv`/`exon_coords.tsv`, and the
  search (trix) index — and **re-preps them in the background CLI run only** (never in a page
  request). One rule (`gene_set_jbrowse_problems()`, built on `gene_track_index_problem()`),
  one safe track builder (`gene_track_build_index()`: resolve tools, build to temp, verify
  BGZF, rename). Dashboard card + "Rebuild now"; Manage JBrowse badges each gene set live. Read
  `docs/JBrowse2/GENE_TRACK_INDEXES.md` before touching it — on 2026-10-13 a missing `bgzip`
  on sudo's PATH emptied six live tracks, and the age-only check called them fine. Until
  2026-10-21 only the track was checked, and **no gene set had a search index** with nothing
  saying so. The search index needs the JBrowse CLI where php-fpm may run it:
  `scripts/install_jbrowse_cli.sh` (§11).
- `jbrowse_version` — report-only; GitHub contacted at most weekly
- `security_updates` — pending OS security updates (dnf/apt), watched site packages first,
  reboot-pending, report-only. **The web server cannot query the package manager under
  SELinux** (httpd_t may not open the RPM db — tested 2026-10-22), so root writes a daily
  report into `cache_path` via a systemd timer (`sudo scripts/install_security_report.sh`)
  and the task only reads it. A failed query is an *error*, never "0 updates".
- `library_advisories` — third-party libraries vs OSV (osv.dev), weekly or when a version
  changes. Inventory = `scripts/vendor_assets.txt` (front-end files: url, sha256,
  `ecosystem:package@version` — the SAME table `fetch_vendor_assets.sh` downloads from) +
  Composer's `installed.json` (runtime packages only). A file off its pinned checksum is
  reported *unverified*. Upgrading a library = edit its line there; nothing else to maintain.
- `monitor_publish_wanted` — writes `{cache}/nginx_wanted.json` (the auto-login IP ranges) for
  the System Monitor's root collector, which applies it to the nginx rate-limit exemptions. Also
  written on every Site Configuration save. (`lib/system_monitor.php`, `scripts/moop_monitor.py`)
- `gene_track_pictures_prune` — drops gene-page genome-browser pictures older than 30 days
  (`{cache}/gene_track_pictures/`, `lib/gene_track_picture_draw.php`); redrawn when next asked for.
- `jbrowse_allowed_files_prune` — drops cached genome-browser access lists (session mode,
  `{cache}/jbrowse_allowed_files/`) older than a day; each is trusted 5 minutes anyway.
- `request_metrics_retention` — deletes `{cache}/metrics/requests-*.tsv` older than 30 days
  (the per-request log names users and addresses; `lib/request_metrics.php`).

Resolve command-line tools with `moop_find_executable()` (`lib/functions_system.php`), never a
bare name: php-fpm's PATH and sudo's `secure_path` both omit `/usr/local/bin`.

### 11. Filesystem, SELinux, and the No-Exec Guard — read before touching permissions

**MOOP writes into directories it also serves over HTTP** (caches, generated BLAST/`.fai`
indexes, uploaded images). That is safe only because the web server **refuses to execute
`.php` inside them** — `docs/nginx/moop-security.conf`, or `docs/apache/moop-security.conf`
for Apache. Without that guard, one file-write bug is a persistent webshell. Deploy it on
any new host; `setup-check.php` verifies it.

- **`organisms/` is writable by design.** The web builds indexes in place. Making it
  read-only was tried, broke that, and the `index/`-subdir plan to work around it was
  **evaluated and declined** — see `docs/plans/MOOP_INDEXES_PLAN.md` before re-litigating.
- **`jbrowse2/` must stay read-only.** It is the browser app's own JavaScript, which every
  user's browser runs — and the guard blocks `.php`, not `.js`. Update it from the CLI
  (`npx @jbrowse/cli upgrade`), never via the web server. This is the one tree where the
  filesystem is the real defense.
- **Under SELinux the label — not the Unix mode — decides.** A directory can look perfectly
  writable at `2775` and still be unwritable. `chmod` will not fix it; run
  `sudo scripts/fix_moop_selinux.sh` (RHEL family only; Debian/Ubuntu use AppArmor and do
  not need it).
- **Judge permissions by IMPACT, not an exact mode.** `640`/`660` pass. `644` is
  world-readable — never required, and wrong for restricted data. Never world-writable;
  files never executable (directories need the traverse bit). `lib/permission_check.php`
  implements this.
- **The writable allowlist is hand-maintained** (`moop_permission_check_mode()`), and the
  SELinux label check runs **only** for `writable` paths. A missing entry means no check,
  and the feature dies **silently** — that is exactly how banner upload and organism image
  upload stayed broken for three days in July 2026. If you add code that writes somewhere
  new, add the path to that allowlist and to `scripts/fix_moop_selinux.sh`.
- **A path that holds credentials needs `'sensitive' => true` on its rule** — a SEPARATE axis
  from `check_mode`, because a path can be web-written *and* secret (the site-data backup is
  both). `sensitive` is the single source of truth: it drives the world-access check, the fix
  commands on the permissions page, and the `chmod` the dashboard suggests
  (`moop_permission_sensitive_paths()` / `moop_permission_dir_mode()` — never hardcode 2775
  or 2770 at a call site). Added 2026-09-16, after the site-data backup's `users.json` sat at
  mode 664 in a world-traversable directory — every local user could read the bcrypt hashes —
  while the checker reported nothing, because no rule covered the file and the `writable`
  branch tests world-*write* (0002) and never world-*read*. The dashboard had meanwhile been
  telling the admin to `chmod 2775` that very directory, which is how it got that way.
- **Credential directories are `2770`, not `2775`.** `2775` is for trees that are served
  anyway (cache, `organisms/`). And never advise `chmod 640` on a *directory* — it strips the
  traverse bit and locks the web server out of the files it must read; `moop_permission_fix_commands()`
  used to print exactly that for `certs/`.

**Gotchas that will cost you an afternoon:**
- **Edited PHP files save as `640 smr:smr`, which php-fpm cannot read → site-wide 500.**
  `chmod 644` any web-served file you edit. The real error is in
  php-fpm's own error log (root-only) — it is not an opcache problem.
- **git does the same thing, and that IS handled — but only in a clone that opted in.**
  Any checkout/merge/rebase/cherry-pick/reset that writes a served `.php` leaves it 640 and
  500s the whole site (2026-09-16). `.githooks/` fixes it automatically, but **git will not
  run a tracked hook until the clone is pointed at it** — cloning a repo must never execute
  its code. So a fresh clone is silently unprotected until:

      git config core.hooksPath .githooks

  `setup-check.php` fails if that is not set, because "silently" is the whole problem. The
  hook is scoped to `git ls-files` on purpose, so it can never widen an untracked secret,
  and uses `o+r` not `644` so a legitimately-660 file keeps its group-write bit.
  ⚠️ **The suites cannot catch this class** — they run as the repo owner, who reads 640 fine.
  Verify with a real URL (a gene page, plus a `.css`, which fails 403 rather than 500).
- **jb2export cannot run in php-fpm — not with `--jitless`, not at all** (2026-12-04). JBrowse 4.3
  decodes bigWig/bgzip/BAM with WebAssembly (so does Node's `fetch`); `--jitless` switches
  WebAssembly off and every track draws "Error: fetch failed" — **with exit status 0**, so a
  timing test "passes" on blank pictures (the 12-03 measurement did). Pictures go through the
  `moop-jbimg` service (`lib/jbimg.php` → `scripts/jbimg_worker.mjs`), chosen over turning on
  `httpd_execmem` for the whole web server. A failed track's red error text holds its signed
  URL: the worker refuses such pictures. The CLI's text-index needs no WebAssembly; it stays
  `--jitless` in php-fpm.
- **Downloads are sent by nginx, not PHP, once proven** (2026-12-16, `lib/send_file.php`). A download
  handler checks access, then `moop_send_file()` hands nginx `X-Accel-Redirect: <prefix>/organisms/…`
  (the guard makes that location `internal`; a visitor still gets 404). Only while a live probe has
  passed within a day (`{cache}/nginx_sendfile.json`, written by setup-check and the hourly
  `nginx_sendfile` housekeeping task) and only for a file nginx can read (o+r, or the probed group);
  else PHP streams as before. nginx runs as user `nginx`, so it must be in the `apache` group
  (`usermod -aG`, then **restart**). A new download endpoint for organisms/ files: use `moop_send_file()`.
- **php-fpm has `PrivateTmp`.** Anything exec'd from a web request gets its own `/tmp`,
  invisible from your shell. "It works in my terminal" proves nothing; pass an explicit
  temp/cache dir.
- **The guard's FILE NAME decides whether it works.** nginx reads `default.d/*.conf` in name order
  and the first matching regex wins: a guard named after `php.conf` (e.g. `planosphere-security.conf`)
  never sees a `.php` request, and php.conf runs it -- while both checkers called it "deployed and
  current" (2026-11-11). Always name it with `scripts/nginx_site_guard.sh --deploy-name <site>`
  (`00-<site>-security.conf` when needed). setup-check now requests a real probe `.php` in
  `images/` over HTTP and FAILs if it runs -- and that probe must not be a dot-name (the dotfile
  rule 404s it first, so the first version of the test passed on the broken guard).
- **A 404 never proves a deny rule works.** Files unreadable to the web user 404/403 by
  accident. Test with a real `.php` that *would* execute, plus a control copy in a normal
  location.
- **`is_writable()` is owner-biased.** From a CLI shell it answers for *you*, not for
  `apache` — wrong in both directions. Predict the web user's view from mode bits + numeric
  ids (`setup-check.php::webCanWrite()`), or read the housekeeping-persisted result.

Full detail: `docs/SELINUX_AND_HARDENING.md`.

---

### 12. Tests — run all four before you commit

```bash
php  tests/smoke_tests.php      # access control, search-query building, cache invalidation
node tests/js_smoke_tests.js    # search-term rules + results-table highlighting
php  tests/primer_smoke_tests.php    # primer input, products, specificity (Primer BLAST / Maker)
php  tests/blast_alignment_tests.php # BLAST alignment coordinates
php  tests/i18n_unwrapped_check.php  # no new visitor text outside t() (CLAUDE.md 7b)
```

All are plain assertions with **no test framework** — same philosophy as the rest of the repo.
The one runtime dependency is `composer install` (the locked packages: the content-pages tests
check the real Markdown converter, erusev/parsedown; CI installs it first). All are hermetic (mocked `$_SESSION`, temp files, no site data), so
they pass on any checkout. Exit 0 = all pass. `.github/workflows/ci.yml` runs all of them on every
push (plus `tests/search_ranking_tests.php`), each preceded by a syntax sweep (`php -l` over all PHP, `node --check` over all
non-vendor JS).

**PHP 8.3 readiness has its own CI job (`php-next`).** Production runs RHEL's PHP 8.0 (upstream
end-of-life; fixes only as Red Hat backports). The job lints and runs the PHP tests under 8.3,
fails if they triggered any deprecation, and scans every file with PHPCompatibility (`phpcompat.xml`,
testVersion 8.0-8.3, installed in a temp dir — never a repo dependency). Deprecations are also
recorded on the LIVE site by `includes/deprecation_log.php` into `logs/deprecations/` (this host's
error_reporting hides them) and listed on the dashboard's PHP Version card.

**The build pipeline is not in this repo** (since 2026-12-16). The Perl pipeline, expression,
OMA, OrthoFinder and Rosetta Stone code moved to their own repos under
https://github.com/MOOPGDB (moop-pipeline, moop-expression, ...), and their tests (`perl -c`,
the file-scope trap check, gene naming end to end, the expression tests) run in THOSE repos'
CI. The one file the site still needs from the pipeline, `build_fts_index.sql`, has its own
copy here: `scripts/sql/build_fts_index.sql` -- the site owns it (`scripts/rebuild_fts_indexes.sh`
reads it) and moop-pipeline keeps an exact twin. **Compute's builds compare their twin with this
file and STOP when it differs** (since 2026-12-16), so a pushed change halts every build until they
copy it: write the moop-notes `to_compute/` note first. Raise its `PRAGMA user_version` stamp and
`FTS_VERSION` in `tests/search_ranking_tests.php` together when the index layout changes. That
test runs the REAL file and checks it against the search code (columns, `moop_fts_type_code()`,
the stamp); CI also warns on any push where the file differs from compute's copy.

**The rest of compute's schema: `scripts/sql/site_columns.tsv`** (2026-12-16) lists every table
column of their `create_schema_sqlite.sql` the site's code names (whole-word match over tracked
PHP/JS -- a deliberate superset). The list belongs to the SITE CODE: a line stays while the code
names it, even if the schema lost it (else a rename would just regenerate away); the schema only
suggests new lines and checks the list. GENERATED: `php scripts/sql/build_site_columns.php`, commit
the result. CI fails if it is stale (exit 1: rerun) or if the site reads a column the schema lacks
(exit 3: compute broke the contract and must restore it -- rerunning cannot clear it). **The site's
list is the contract; compute's schema must satisfy it.** Compute's CI fails on a listed column their
schema lacks, and `site-contract.yml` checks their live schema daily. A rename happens only if web
agrees: web changes the code first, compute renames after. A NEW column: compute adds it to the schema first, then
the site uses it and regenerates.

**The JS suite exists because search behaviour lives in JavaScript.** Which input is usable
and what gets highlighted in a results row are pure functions in `js/modules/search-terms.js`
and `js/modules/shared-results-table.js`, and no PHP test can see them. It loads the real
module files into a `vm` context, so a test cannot drift from the shipped source the way a
copied fixture would.

**Prove a new test can fail before you trust it.** `MOOP_JS_ROOT` points the suite at another
checkout of the modules:

```bash
git show <commit>:js/modules/search-terms.js > /tmp/old/js/modules/search-terms.js   # etc.
MOOP_JS_ROOT=/tmp/old node tests/js_smoke_tests.js     # must go RED
```

That is how the highlighting fix was verified — the same assertions are green on current
code and red on the revision before it. A test that has never failed is not evidence.

**Check the exit code, not the output.** `node tests/js_smoke_tests.js | tail` reports the
exit status of `tail`, so a suite that aborts mid-run reads as a pass. The JS suite installs
an `uncaughtException` handler that turns a mid-run throw into a reported failure and
`exit 1` — but the piping trap is yours to avoid.

### 12b. Verifying a VISUAL change — drive the page, and disable the cache

A CSS/markup change cannot be verified from a source diff. Moving `style="…"` into a class
changes the HTML by design, so the diff is guaranteed to be non-empty and tells you nothing
about whether anything *looks* different. **Capture `getComputedStyle()` for the affected
elements before and after; identical output is the proof.** That is what caught a live
regression on 2026-08-05 — a new class named `.btn-tool-teal` collided with an existing
definition in `css/display.css` and silently repainted BLAST's sample buttons.

⚠️ **`await page.setCacheEnabled(false)` — puppeteer caches, and a cached page compares
equal to itself.** Without it the "after" measurement came back byte-identical to the
"before" and the change read as *not applied*, while the file on disk and the served HTML
both plainly had it. A style check run against a cached copy will confirm any change you
like, including one that never happened. `waitUntil: 'networkidle2'` does NOT save you.
The same applies to a real browser: hard-reload (Ctrl/Cmd+Shift+R), never a plain reload.

⚠️ **`hover()` needs the element genuinely IN THE VIEWPORT.** `scrollIntoView()` then
`page.hover()` is not enough — if the element still sits outside the viewport the pointer
lands on nothing, no event fires, and the feature reads as broken. This produced THREE false
"glossary popovers do not work" findings in one session; the tell is
`document.elementFromPoint(centreX, centreY)` returning `null`. Assert the element's
`getBoundingClientRect()` is inside the viewport before hovering, and check that
`elementFromPoint` actually returns the element or a child of it — something else on top is
a different failure from something off-screen, and they need different fixes. Synthetic
`new Event('mouseenter')` does NOT work either: Bootstrap's handlers ignore it. Use a real
pointer.

⚠️ **Do not put the class name in the compared string.** An early version of that check
printed `TAG.classList "text" bg=… fg=…`, so 17 rows "differed" purely because the class
list was the thing that changed, while every computed value was identical. Compare values;
identify elements some other way.

⚠️ **A grep proves what a string does, not what a pattern means.** Three wrong conclusions
in one session, all from grepping: (a) the `btn-tool-*` family looked dead because the class
names come from `config/tools_config.php` via a `btn_class` key rendered in
`lib/tool_section.php` — no template contains the literal; (b) "eyebrow inline: 0" was false
because one copy was written without the space after the semicolon; (c) two numbered circles
looked like a one-off in `index.php` while the same component is used on six tool pages.
Check the config that feeds the renderer, allow for whitespace and attribute order, and ask
whether the pattern is site-wide before calling it unique.

---

## Security Notes (Recent Sprint — March 2026)

The following were added/fixed; keep these patterns:

| Item | Where | Notes |
|------|--------|-------|
| CSRF tokens | `access_control.php`, `admin_init.php`, `js/modules/csrf.js` | Central; just add `csrf_input_field()` to new forms |
| Session fixation fix | `login.php` | `session_regenerate_id(true)` after login |
| Brute-force protection | `lib/functions_login_protection.php` | 5 fails→delay, 10 fails→lockout; state in `logs/login_attempts.json` |
| Path traversal fix | `lib/fasta_download_handler.php` | `realpath()` + base-dir check |
| Admin API auth | `admin/api/generate_registry.php` | Must use `admin_init.php` |
| Trusted server URL fix | `includes/ConfigManager.php::isTrustedTracksServer()` | Prevents subdomain bypass |
| Proxy/IP warning | `includes/access_control.php` | Logs warning if X-Forwarded-For seen with IP ranges active |
| Bot protection (2026-10-28) | `robots.txt`, `docs/nginx/moop-ratelimit*.conf`, `lib/human_check.php` | nginx per-address limits by request class (page/api/jbrowse/heavy), internal ranges exempt. Both the exempt ranges (`auto_login_ip_ranges`) and the heavy group (`rate_limit_heavy`, managed on Admin → System Monitor, which recommends candidates from measured cost) live in MOOP config; the System Monitor's root collector applies them to nginx within a minute — nothing to re-run. **A new export/download endpoint belongs in `rate_limit_heavy`** (site_config.php default), or it gets the lighter page limit. `moop_monitor_class()` mirrors the nginx map order — change both together. Turnstile check built, off until launch. Plan: `docs/security/BOT_PROTECTION.md` |

---

## Common Admin Tasks

### Add a new organism
Use the Admin Dashboard → Manage Organisms, or place data in
`organisms/{OrganismName}/{AccessionID}/` following the structure in
`organisms/ORGANISM_DISPLAY_README.md` (it lives in the data tree, not the repo root).
For the JBrowse2 side, see `docs/JBrowse2/SETUP_NEW_ORGANISM.md`.

### Take an organism, assembly or gene set off the site
**Retire** — Manage Organisms (organism: the row's archive button; assembly / gene set: in the
assembly dialog). Moves the data to `organisms/.retired/` (rename, nothing deleted), saves and
removes its group entries and JBrowse settings; **Restore** in the Retired card undoes it. An
assembly or gene set stays in `organism.sqlite` until the pipeline rebuilds without it — it is
hidden meanwhile because every scope, search included, is built from groups + directories.
There is no web "delete" for data, by design. `lib/retire.php`, `docs/plans/archive/RETIRE_DATA_PLAN.md`.

### Add or refresh an ontology (PLANA, BSPO, ECO, GO)
Read `docs/ONTOLOGIES.md`. The reasoning runs in the planosphere/PAGE GitHub Action (a push does
NOT run it — run it by hand); MOOP only loads its TSVs into `<cache>/ontologies/*.sqlite`. Building
is opt-in per site: a new config row does nothing until **Rebuild now** /
`scripts/build_ontologies.php PREFIX`. GO genes propagate up is a + part of only (2026-11-17).

### Add a new tool to the tool menu
Edit `config/tools_config.php` — each entry defines which pages the tool
appears on, its URL path, and what context parameters it accepts.

### Regenerate BLAST indexes
Admin Dashboard → Organism Checklist → click "Build BLAST Index" per assembly.
Or call the API endpoint `admin/api/generate_blast_indexes.php` via POST.

### Change site title / logo / favicon
Admin Dashboard → Manage Site Configuration. Changes go to `config/config_editable.json`.

### Add a new user or change access
Admin Dashboard → Manage Users. User data is stored in `users.json`
(see the note at the top — it lives OUTSIDE the document root; the path is config-driven via
the `users_file` key, `site_config.php` default overridable in `config_editable.json`).
Locked out / forgotten password: `sudo -u apache php scripts/reset_password.php <user>`
(`--list`, `--unlock`); README §Troubleshooting.

### Update every site on this host after a push
`scripts/update_sites.sh` (as the repo owner, not sudo; `--check` = report only). It finds every MOOP
checkout under the web root (this host's list: `CLAUDE_SITE.md`), pulls
`--ff-only`, fixes permissions, runs setup-check, and must end "All N sites at the same
commit." Never hand-edit a site's checkout; it refuses to update one with local changes.

---

## Repo Structure: App vs. Site Data

The moop git repo contains only application code — everything needed to set up
a new MOOP site from scratch. Site-specific data is versioned separately.

**App repo** (the checkout):
- PHP source, JS, CSS, templates, docs
- `.example` template files for config and metadata
- `composer.json` (but not `vendor/` or `composer.phar` — run `composer install`)

**Site-data backup directory** (`site_data_path`; `site_config.php` ships
`<parent of root_path>/<site>-site-data` (the default; since 2026-11-06
Site Configuration stores only values that differ from the shipped default) — read it through ConfigManager,
never from `site_config.php`):
- `config/config_editable.json` — admin-edited settings
- `config/secrets.php` — API keys
- `metadata/*.json` — groups, annotations, taxonomy tree
- `users.json` — user accounts (bcrypt-hashed passwords)
- **Keep this directory private** — it contains credentials

**How snapshots work:**
- `lib/housekeeping.php` → `housekeeping_snapshot_site_data()` runs on the housekeeping
  interval (§10 — at most once an hour, not once per session)
- Auto-creates the backup directory if it doesn't exist (and writes a README into it)
- Copies changed files to the backup directory
- Git is NOT required, and **MOOP never commits**. If the directory is a git repo, MOOP
  only *reads* its state (`housekeeping_git_status()` — `status --porcelain`, ahead count)
  to render a badge on the dashboard. Committing and pushing are manual, by design; the
  README it writes into the backup directory says so.
- Status is stored in `$_SESSION['site_data_backup']` for the admin dashboard
- **Edited site data by hand (a site's `css/custom.css`)? Back it up NOW:**
  `php <site checkout>/scripts/backup_site_data.php` (as the repo owner) — the same copy, immediately,
  then commit in the backup repo. Copies are 660 in 2770 dirs so smr and apache can both write
  them (2026-11-13; before that they were apache-only and an edit waited for the hourly run).

**Setting up a new deployment:**
1. Clone the app repo
2. Copy `.example` files → remove `.example` suffix, edit values
3. Run `composer install`
4. Site-data backup directory is created automatically on the first housekeeping run (first admin page visit)
5. **Cache directory** — the `cache_path` setting (Admin → Site Configuration) names where
   the app writes regenerable caches. Left empty, they go in a hidden `organisms/.cache/`
   (works out of the box; until 2026-11-05 they went loose in `organisms/` itself, where
   `blast_queue/` showed up as an organism). Better: point it at a directory **outside the document root**
   (e.g. `/var/www/moop-cache`), so `organisms/` holds shipped-in data only — regenerable
   caches do not belong in the data tree. On a hardened (SELinux) host that directory needs
   `apache:apache`, mode `2775`, and an `httpd_sys_rw_content_t` rule;
   `scripts/fix_moop_selinux.sh` creates and labels it. See `docs/SELINUX_AND_HARDENING.md`.
   (This is about **separation**, not locking down `organisms/` — that tree is writable by
   design; see §11.)
6. **Web-server security config** — deploy `docs/nginx/moop-security.conf` or
   `docs/apache/moop-security.conf`. Not optional; see §11. On nginx, also `usermod -aG apache nginx` + restart
   (nginx sends downloads; §11).
7. **Protect and watch the server** — `sudo scripts/install_monitor.sh` (nginx; README Quick
   Start step 7). Security headers + enforced CSP (`docs/nginx/moop-headers.conf`, skipped if
   nginx already sets them), rate limits + robots.txt, and the System Monitor's root collector,
   which also keeps the rate-limit exemptions in step with `auto_login_ip_ranges`.
   `setup-check.php` reports each piece.
8. **Load resilience** — `sudo scripts/install_php_fpm_resilience.sh` (one out-of-memory BLAST
   no longer stops php-fpm) and `sudo scripts/install_nginx_timeouts.sh` (nginx waits for a
   queued BLAST). Both lived only on this host until 2026-11-03; setup-check's "Load
   Resilience" section now checks them. A new *machine* (not a second site on this one) has
   more: README "A New Site on Another Machine".
9. **HTTPS** — once the site's name answers over https with a valid certificate,
   `sudo scripts/install_https_redirect.sh <hostname>` (README Quick Start step 10).
10. **JBrowse tools** — `scripts/build_jbrowse_cli.sh ~/jbrowse-cli-build` then
   `sudo scripts/install_jbrowse_cli.sh ~/jbrowse-cli-build` (README step 9): one bundle with its
   own Node — the CLI (search index) + `jb2export` and the `moop-jbimg` picture service for EVERY
   site on the host (rerun after adding a site). Versions follow `jbrowse2/version.txt`; rebuild
   after upgrading JBrowse2. setup-check draws a test picture end to end.
   **Anything new that a fresh install needs must land in
   this list, the README Quick Start, `docs/INSTALL.md` and `setup-check.php` together** —
   the CSP lived only in this host's nginx.conf until 2026-10-28, so a new install would have
   had none.

---

## Known Issues / TODO

Design plans the code cites live in `docs/plans/`; working notes (work list, hand-offs to compute)
live in the private moop-notes repo. Verified against the tree on 2026-07-16 — several
long-standing entries here had already been fixed, and one contradicted §10 of this file.

**Open:**
- **Medium — FIXED on simrbase 2026-12-16 (both settings on; planosphere/cuttingclass off):** JWT tokens in JBrowse file addresses (logs,
  history, shared links). Session mode (`lib/jbrowse/track_allow.php`): token-free addresses, each
  file checked against the live login with ONE rule — the file must be in the setup config.php
  would build for that viewer (organism+assembly alone would leak collaborator tracks on public
  assemblies). Settings `jbrowse2.session_track_urls` (local files; switch on Manage JBrowse → Tracks Server) and
  `tracks_server.session_auth_path` (remote; needs `docs/nginx/moop-tracks-auth.conf.example`
  deployed FIRST; setup-check probes it, `scripts/tracks_auth_probe.php`). docs/security/TRACK_FILE_ACCESS.md, "Session mode (no token in the address)".
- **Medium:** `Content-Security-Policy` is **ENFORCED since 2026-10-28** (in `/etc/nginx/nginx.conf`,
  both server blocks) and still lists `'unsafe-inline'` -- but since 2026-11-25 every PHP response
  also sends a SECOND, strict `script-src` with a per-request nonce (`includes/csp.php`, sent from
  `config_init.php`). A browser enforces both, so inline scripts run only with the nonce: write
  `<script<?= moop_nonce_attr() ?>>` (layout.php's `inline_scripts` already do). No inline `on*=`
  handlers or `javascript:` links -- they can never carry a nonce (§7). A new outside script host
  goes in BOTH policies (nginx's and `moop_csp_send()`). Root may drop `'unsafe-inline'` from
  nginx's copy as a tidy-up; it changes nothing a browser runs. Anything that
  loads from another host must be added there by root — and **a CSP check must listen inside web
  workers**: JBrowse's worker fetches its WebAssembly decompressor from a `data:` URL, which the
  page console never shows; enforcing without `data:` in `connect-src` broke every JBrowse track
  until fixed the same day. Use Chrome's `Audits.issueAdded` (CDP), not page console messages.
  Same trap again 2026-12-16: without `blob:` in `connect-src`, JBrowse 4.3's stop-token check (a
  worker's synchronous XHR to a blob: URL) is refused and read as "cancelled" -- big tracks stick at
  "Rendering plot", small ones draw, no error in the track. `connect-src` must hold `data: blob:`.
  Allowed outside hosts: `challenges.cloudflare.com` (Turnstile, script + frame),
  `upload.wikimedia.org` (img fallback), the remote tracks server (connect; host in `CLAUDE_SITE.md`; NOT needed once `tracks_server.session_auth_path` is set -- browsers then fetch through this site, 2026-12-17),
  `www.youtube-nocookie.com` (frame: content-page video, the only iframe `lib/content_pages.php` keeps),
  `www.kegg.jp` (form-action: `api/kegg_map.php` POSTs a big pathway's KOs to KEGG's map, 2026-11-14 -- a GET
  link over ~2,000 characters is refused by KEGG).
- **Low:** The Apache no-exec guard (`docs/apache/moop-security.conf`) ships **unverified** —
  written against a working nginx deployment, never run on Apache. Its VERIFY block has the
  exec test; settle it on the first Apache host.
- **Done (2026-07-17):** `users.json` moved OUT of the document root
  — config-driven (`users_file`), SELinux `httpd_sys_rw_content_t`.
  See the top-of-file note. Docroot deny rules kept as defense-in-depth. Do not re-open.
- **Low:** Two sources of truth decide "does the web write here" — a rule's `why_write` and
  the allowlist in `moop_permission_check_mode()`. They drift, and drift fails silently
  (§11). Deriving `check_mode` from `why_write` would make that class impossible, but
  `why_write` is used inconsistently today (some read-only rules use it to explain *reads*),
  so it needs a cleanup pass first.

**Done — do not re-open:** HTTPS + redirect (2026-11-11; this machine's own addresses stay on http), security headers, session cookie attributes + per-site cookie names (`moop_session_start()`, `moop_cookie_name()`), admin API CSRF, BLAST temp cleanup, vendored libraries/SRI, users.json move. Details and reasons: `docs/CLAUDE_HISTORY.md` §Done.

⚠️ **This machine's own addresses stay on http** (127.0.0.1, ::1, the host's own IP): the System
Monitor's fpm-status and the page audit call `http://127.0.0.1/` — a 301 there breaks them
silently. (`render_compare.php` asks for a site with a `public_url` by NAME, connected to this
machine's IP, and its public viewer is the admin's "view as PUBLIC" preview, past Turnstile — 2026-11-24.) Only the site's hostname redirects to https.

---

## This server (private)

Where things are on the Stowers web server lives in the private moop-notes repo, not here. On a machine
that has it, it is loaded below; elsewhere this line adds nothing.

@~/moop-notes/CLAUDE_SITE.md
