# Installing MOOP's prerequisites

Everything MOOP needs from the operating system, per distribution. You need this page
**once**, before running the installer.

**You probably do not need to read it end to end.** Run the preflight first — it names
exactly what is missing and prints the fix command for each:

```bash
php setup-check.php
```

Then come back for whichever sections it flagged. Return to the
[Quick Start](../README.md#quick-start) when it passes.

**Only PHP and a web server are required to reach the installer.** Everything else can be
added afterwards; MOOP degrades feature-by-feature rather than failing to start.

| Tool | Needed for | Skippable? |
|---|---|---|
| PHP 8.0+ (`pdo_sqlite` `sqlite3` `mbstring` `json` `openssl` `curl` `posix`) | everything | no |
| Apache or nginx | everything | no |
| Composer | JWT library for JBrowse2 track auth | no |
| SQLite 3 CLI | database maintenance and debugging | yes, until you need it |
| BLAST+ | the BLAST tool | yes — that tool is unavailable |
| samtools, bgzip, tabix | genome/GFF indexing for JBrowse2 | yes — no genome browser |
| JBrowse bundle (Node + `@jbrowse/cli` + `@jbrowse/img`, built by a script) | `jbrowse text-index` feature search; gene-page track pictures | yes — no feature-name search, no track pictures |
| bigWigSummary | RNA-seq Expression Explorer | yes — that feature is unavailable |
| primer3 | the primer designer | yes — that tool is unavailable |
| jq | convenience for editing JSON by hand | yes |

---

## Contents

- [PHP and extensions](#php-and-extensions)
- [Web server](#web-server)
- [Composer](#composer)
- [SQLite 3](#sqlite-3)
- [BLAST+](#blast)
- [samtools, bgzip, tabix](#samtools-bgzip-and-tabix)
- [Node.js and the JBrowse CLI (and jb2export)](#nodejs-and-the-jbrowse-cli)
- [bigWigSummary](#bigwigsummary)
- [primer3](#primer3)
- [jq](#jq)
- [Identifying your web server user](#identifying-your-web-server-user)
- [Manual setup, without the installer](#manual-setup-without-the-installer)
- [Cache on the big disk](#cache-on-the-big-disk)

---

## PHP and extensions

```bash
# Ubuntu/Debian
sudo apt-get update
sudo apt-get install -y php php-cli php-sqlite3 php-mbstring php-json php-curl php-xml php-gd

# RHEL/CentOS/Rocky
sudo dnf install -y php php-cli php-pdo php-mbstring php-json php-curl php-xml php-gd

php --version                                                       # 8.0 or higher
php -m | grep -E "pdo_sqlite|sqlite3|mbstring|json|posix|openssl|curl"  # all seven should appear
```

- `pdo_sqlite`, `sqlite3` — the organism databases.
- `mbstring` — search-term handling.
- `openssl` — JWT track authentication for JBrowse2. Usually bundled with PHP.
- `curl` — Galaxy integration; on by default, disable in config if unused.
- `posix` — file-permission reporting; scripts degrade gracefully without it.
- `gd` (optional) — thumbnails of gene images (in situ images, plots). Without it, pages send the
  full-size images: slower, not broken. Only matters on a site with images.

See [SETUP/PHP_VERSION_SAFETY.md](SETUP/PHP_VERSION_SAFETY.md) before changing PHP versions
on a running site.

## Web server

```bash
# Ubuntu/Debian — Apache
sudo apt-get install -y apache2 libapache2-mod-php
sudo a2enmod rewrite headers
sudo systemctl restart apache2

# Ubuntu/Debian — nginx
sudo apt-get install -y nginx php-fpm
sudo systemctl enable --now php-fpm nginx

# RHEL/CentOS/Rocky — Apache
sudo dnf install -y httpd php
sudo systemctl enable --now httpd

# RHEL/CentOS/Rocky — nginx
sudo dnf install -y nginx php-fpm
sudo systemctl enable --now nginx php-fpm
```

**nginx: let it read the data, so it can send downloads.** The download handlers check access
in PHP, then hand the file to nginx (`X-Accel-Redirect` to the guard's `internal` organisms/
location; `lib/send_file.php`): no php-fpm worker is held for a slow download — on 2026-12-08 one
visitor's downloads held 11 of 50 for hours — and downloads can resume. Data files are
group-only (660, group = the web group), and nginx runs as its own user, so add it to that group
once per machine, and **restart** (a reload keeps the old workers' groups):

```bash
sudo usermod -aG apache nginx        # Debian/Ubuntu: www-data, and check nginx.conf's `user`
sudo systemctl restart nginx
```

Nothing breaks without it: the handlers use nginx only after a live test has passed (setup-check
runs it and saves the result; housekeeping repeats it hourly), and only for a file nginx can
read; otherwise PHP sends the file as before. setup-check says which is in force and why.

Apache needs `mod_rewrite` and `mod_headers`. `mod_rewrite` in particular is required by
the JBrowse2 auth gateway, and **if it is missing the rewrite silently does nothing** —
no error anywhere, and the gateway is bypassed. Confirm with `apachectl -M | grep rewrite`.

## Composer

```bash
curl -sS https://getcomposer.org/installer | php
sudo mv composer.phar /usr/local/bin/composer
```

Installs `firebase/php-jwt`, used to sign JBrowse2 track tokens. The installer runs
`composer install` for you; run it yourself if you are setting up by hand.

## SQLite 3

```bash
sudo apt-get install -y sqlite3      # Ubuntu/Debian
sudo dnf install -y sqlite           # RHEL/CentOS/Rocky
sqlite3 --version
```

The `php-sqlite3` **extension** and the `sqlite3` **command-line tool** are different
things. PHP needs the extension to serve pages; you need the CLI to inspect and repair
databases.

## BLAST+

```bash
# Ubuntu/Debian
sudo apt-get install -y ncbi-blast+

# RHEL/CentOS/Rocky — not in EPEL, install from NCBI
# Check https://ftp.ncbi.nlm.nih.gov/blast/executables/blast+/LATEST/ for the current version
curl -O https://ftp.ncbi.nlm.nih.gov/blast/executables/blast+/LATEST/ncbi-blast-2.17.0+-x64-linux.tar.gz
tar xzf ncbi-blast-2.17.0+-x64-linux.tar.gz
sudo cp ncbi-blast-2.17.0+/bin/* /usr/local/bin/

blastn -version
```

## samtools, bgzip and tabix

```bash
# Ubuntu/Debian
sudo apt-get install -y samtools tabix

# RHEL/CentOS/Rocky — not in EPEL, build from source
sudo dnf install -y gcc make zlib-devel bzip2-devel xz-devel curl-devel openssl-devel ncurses-devel

curl -LO https://github.com/samtools/htslib/releases/download/1.21/htslib-1.21.tar.bz2
tar xjf htslib-1.21.tar.bz2 && cd htslib-1.21 && ./configure && make && sudo make install && cd ..

curl -LO https://github.com/samtools/samtools/releases/download/1.21/samtools-1.21.tar.bz2
tar xjf samtools-1.21.tar.bz2 && cd samtools-1.21 && ./configure && make && sudo make install && cd ..

samtools --version
bgzip --version
tabix --version
```

## Node.js and the JBrowse CLI

(The anchor keeps its old name; this section covers both JBrowse tools.)

MOOP uses two JBrowse command-line tools, installed together as one **bundle that carries its
own Node** — so you do **not** need Node on the system (RHEL 9's `nodejs` is v20, out of
security support since April 2026, and `jb2export` will not run on it at all: it needs Node 23+).

| Tool | Used for | Runs as |
|---|---|---|
| `@jbrowse/cli` (`jbrowse`) | the gene search index (`jbrowse text-index`), GFF sorting | php-fpm, from admin pages, with `node --jitless` |
| `@jbrowse/img` (`jb2export`) | the gene page's genome-browser picture (ChIP, methylation, ...) | the `moop-jbimg` systemd service — never php-fpm |

Build the bundle as yourself (needs network and ~1.3 GB free; Node comes from nodejs.org,
checked against its SHASUMS256), then install it:

```bash
# from the MOOP root
scripts/build_jbrowse_cli.sh ~/jbrowse-cli-build
sudo scripts/install_jbrowse_cli.sh ~/jbrowse-cli-build
jbrowse --version
php setup-check.php | grep -A3 -i "jbrowse\|picture"
```

**Small `/home`?** The build needs ~1.3 GB while it runs and leaves ~500 MB. Give it a
directory on a bigger disk instead of `~/jbrowse-cli-build`. If that disk is the web root
(as on the simrbase host: `/var/www/html`), use a **dot-directory at mode 700** — the nginx
guard refuses dot-names, and nginx cannot read it anyway:

```bash
sudo install -d -o $USER -g $USER -m 700 /var/www/html/.smr-build
scripts/build_jbrowse_cli.sh /var/www/html/.smr-build/jbrowse-cli-build
sudo scripts/install_jbrowse_cli.sh /var/www/html/.smr-build/jbrowse-cli-build
npm config set cache /var/www/html/.smr-build/npm-cache     # npm's own download cache too
```

The build takes the current Node LTS and the JBrowse release of the browser app
(`jbrowse2/version.txt`) — override with `NODE_VERSION=`, `CLI_VERSION=`, `IMG_VERSION=`. Keep
all three on one release: after [upgrading JBrowse2](JBrowse2/UPGRADING.md), rebuild and
reinstall. `setup-check.php` warns while they differ.

**Where it goes, and why.**

- `/usr/local/bin` (`jbrowse`, `jbrowse-node`, `jb2export`) and `/usr/local/lib/jbrowse-cli/`.
  Anything inside the document root carries a label the web server may read but never
  *execute* under SELinux, so a CLI installed there works from your shell and fails from every
  admin page. (Until 2026-10-21 this page said to install it in `tools/jbrowse-cli/` — exactly
  that failure: no gene set got a search index. `setup-check.php` flags an old bundle there.)
- **Why the picture needs a service.** JBrowse 4.3 reads bigWig, bgzip and BAM files through
  WebAssembly, and so does Node's own `fetch`. That needs executable memory, which SELinux
  denies the web server (`httpd_execmem` off). The CLI's workaround, `node --jitless`, turns
  WebAssembly *off* — every track then draws "Error: fetch failed". Rather than give the whole
  web server executable memory, the installer adds a small service that does only this:
  - PHP drops a request into its site's queue, `{cache_path}/jbimg-queue/` (`lib/jbimg.php`);
  - `moop-jbimg.path` starts `moop-jbimg.service` when one lands;
  - the worker (`scripts/jbimg_worker.mjs`) draws one picture at a time (3–5 s, ~350 MB) as the
    web user, sandboxed: reads only the system and each site's `organisms/`, writes only the
    queues, cannot see users, keys or secrets; memory capped at 1.5 GB.
  - It refuses any picture in which a track failed: `jb2export` draws a failed track as red
    error text (with its signed URL) and still exits 0, so such a picture is never cached.
- **Several sites on one host** share the service. The installer lists every MOOP checkout
  under `/var/www/html` in `/etc/moop-jbimg.json`; after adding a site, **rerun the install**
  (setup-check on the new site says so).
- Logs: `journalctl -u moop-jbimg`. Status: `systemctl status moop-jbimg.path`.

## bigWigSummary

A UCSC kent tool that reads mean signal over an interval from a BigWig, local **or
remote** — which is how MOOP queries a tracks server without downloading anything.

```bash
sudo wget -q https://hgdownload.soe.ucsc.edu/admin/exe/linux.x86_64/bigWigSummary \
    -O /usr/local/bin/bigWigSummary
sudo chmod +x /usr/local/bin/bigWigSummary

bigWigSummary 2>&1 | head -1
# bigWigSummary - Extract summary information from a bigWig file.
```

> Anything MOOP executes from a web request runs under php-fpm's `PrivateTmp`, so it gets
> its own `/tmp` that you cannot see from a shell. Pass kent tools an explicit cache
> directory (`-udcDir=…`) — "it works in my terminal" proves nothing here.

## primer3

Used by the primer designer. The script asks your package manager first and only builds when
it has to:

```bash
sudo bash scripts/install_primer3.sh      # add --from-source to force a build
```

| | primer3 | binary | thermodynamic tables |
|---|---|---|---|
| **Debian / Ubuntu** | packaged (`apt install primer3`) | `/usr/bin/primer3_core` | `/etc/primer3_config/` |
| **RHEL / Rocky / Alma** | not in BaseOS, AppStream or EPEL — source build | `/usr/local/bin/primer3_core` | `/usr/local/share/primer3_config/` |

Prefer the package where there is one: it needs no compiler, installs in seconds instead of a
32 MB download and a six-minute build, and updates with the rest of the system. Debian ships
2.6.1, which **is** the current upstream release, so building gains nothing there.

Note the tables land in **different places** on the two routes. MOOP auto-detects both, so
`primer3_config_path` only needs setting for an unusual install.

> ⚠️ **If you install it by hand, do not stop at `make install`.** primer3's own install
> target copies the EXECUTABLES ONLY — it does not copy `src/primer3_config/`, the
> thermodynamic parameter tables. `primer3_core` then builds, installs, appears on the
> PATH, and fails on every query. Copy that directory too:
>
> ```bash
> sudo dnf install -y gcc gcc-c++ make        # apt: build-essential
> curl -fLO https://codeload.github.com/primer3-org/primer3/tar.gz/refs/tags/v2.6.1
> tar xzf v2.6.1 && cd primer3-2.6.1/src && make
> sudo install -m 755 primer3_core /usr/local/bin/
> sudo mkdir -p /usr/local/share/primer3_config
> sudo cp -r primer3_config/. /usr/local/share/primer3_config/
> ```
>
> The archive is ~32 MB because it bundles the test suite. Only `libprimer3.cc` needs a
> C++ compiler, so a box with `gcc` but no `gcc-c++` gets all the way to the last object
> file before failing.

MOOP looks for the binary on the PATH and the tables at
`/usr/local/share/primer3_config/`. Both are config-driven (`primer3_tools`,
`primer3_config_path`) if you install elsewhere. `php setup-check.php` reports the
half-installed state separately from the missing one, because that is the state that looks
fine from the outside.

## jq

```bash
sudo apt-get install -y jq     # Ubuntu/Debian
sudo dnf install -y jq         # RHEL/CentOS/Rocky
```

Convenience only, for hand-editing JSON config.

---

## Identifying your web server user

You need this for file ownership.

```bash
dpkg -l | grep -E 'apache2|nginx'      # Ubuntu/Debian
rpm -q httpd nginx                     # RHEL/CentOS/Rocky

# if it is already running, ask it directly
ps aux | grep -E 'httpd|nginx|apache2|php-fpm' | head -5
```

| Platform | Apache | nginx |
|---|---|---|
| Ubuntu/Debian | `www-data:www-data` | `www-data:www-data` |
| RHEL/CentOS/Rocky | `apache:apache` | `nginx:nginx` |

The model is: **your login account owns the files, the web server reads them via group.**
That way you can run git and CLI scripts normally.

```bash
WEB_GROUP=apache                                  # <-- yours, from above
sudo usermod -aG $WEB_GROUP $(whoami)             # log out and back in to take effect
sudo chown -R $(whoami):$WEB_GROUP /path/to/moop
chmod -R g+rX /path/to/moop
```

> **Files you edit later save as mode 640 owned by you, which php-fpm cannot read — and the
> result is a site-wide 500.** `chmod 644` any web-served file after editing it. The real
> error is in the php-fpm error log, which is usually root-only; it is not an opcache
> problem. This catches everyone at least once.

---

## Manual setup, without the installer

`setup.php` does all of this for you and is the recommended path. Use this section if you
are automating a deployment, or if the installer cannot run.

```bash
composer install

# config and metadata from the shipped templates
cp config/config_editable.json.example        config/config_editable.json
cp config/secrets.php.example                 config/secrets.php          # optional
cp metadata/annotation_config.json.example    metadata/annotation_config.json
cp metadata/group_descriptions.json.example   metadata/group_descriptions.json
cp metadata/organism_assembly_groups.json.example metadata/organism_assembly_groups.json
cp metadata/taxonomy_tree_config.json.example metadata/taxonomy_tree_config.json

# directories the app writes to
mkdir -p logs data/genomes data/tracks images metadata/change_log

# JWT keys — without these JBrowse2 cannot load any track
mkdir -p certs
openssl genrsa -out certs/jwt_private_key.pem 2048
openssl rsa -in certs/jwt_private_key.pem -pubout -out certs/jwt_public_key.pem
chmod 640 certs/*.pem

# admin account
sudo php setup-admin.php
```

`setup-admin.php` prompts for a username and password, bcrypt-hashes the password, and
writes the users file with restrictive permissions. The plaintext is never stored and
never committed.

Creating `config/config_editable.json` is what **disables `setup.php`** — the installer
refuses to run once it exists. That is deliberate: it is how the installer stops being a
live entry point on a configured site.

Finally, block direct access to track files so every request goes through the JWT-checking
API endpoint. `data/tracks/.htaccess`:

```apache
# Apache 2.4+
<RequireAll>
    Require all denied
</RequireAll>
ErrorDocument 403 "Access denied. Track files must be accessed through the API endpoint with valid JWT token."
```

On nginx this file does nothing — use the [shipped guard](nginx/moop-security.conf) instead.

Then the daily OS security-update report the admin dashboard reads (README, Quick Start
step 6 — the same step on both paths):

```bash
sudo scripts/install_security_report.sh
```

Then, on nginx, the protect-and-watch layer (README, Quick Start step 7): security headers and
the enforced CSP, per-address rate limits and robots.txt, and the System Monitor's root
collector. Safe to re-run; `setup-check.php` reports it if missing.

```bash
sudo scripts/install_monitor.sh
```

Last, load resilience (README, Quick Start step 8): php-fpm keeps running when one request runs
out of memory, and nginx waits long enough for a queued BLAST. `setup-check.php` checks both.

```bash
sudo scripts/install_php_fpm_resilience.sh
sudo scripts/install_nginx_timeouts.sh       # nginx only
```

Then HTTPS (README, Quick Start step 10). Once the site's name answers over https with a valid
certificate, send http:// visitors there. Without the redirect, logins and session cookies can
cross the network in cleartext: the cookie is only marked Secure on an https request. The
script adds a `return 301` to nginx's port-80 block. Requests from this machine stay on http,
for the System Monitor. It backs up nginx.conf and restores it if `nginx -t` fails.
`setup-check.php` checks it.

```bash
sudo scripts/install_https_redirect.sh your-name     # nginx only; safe to re-run
```

A site served at its own address (`link_prefix` `/`) has its own server block. Next to its
`location = /robots.txt`, add `location = /favicon.ico { rewrite ^ /images/<icon> last; }` with
the icon file from Site Configuration, or every request for `/favicon.ico` runs the PHP Not
found page (about 3,700 a day across three sites here, 2026-11-30). `setup-check.php` warns when
`/favicon.ico` at the site's `public_url` is not an image. Full list:
`docs/plans/archive/MOVE_SITE_TO_OWN_ADDRESS.md`.

---

## Cache on the big disk

The cache folder (`cache_path`, default `/var/www/<site>-cache`) grows with use: gene image
thumbnails, the BLAST queue, ontology files, request metrics. It belongs on the server's **big**
disk. On most machines the default place is fine. On a machine whose big disk is mounted at the
web root (`/var/www/html`) while `/var/www` sits on a small system disk, it is not.
`setup-check.php` and the admin dashboard warn when the cache disk has under 5 GB free, or under a
tenth of the free space of the disk holding `organisms/`.

Fix it without changing any setting: move the files to the big disk and bind-mount them back at
the same path. MOOP's `cache_path`, the System Monitor and the security-report timer keep working
unchanged.

```bash
sudo scripts/move_cache_to_data_disk.sh /var/www/moop-cache /var/www/html/.site-caches
df -h /var/www/moop-cache            # should now show the big disk
sudo rm -rf /var/www/moop-cache.old-on-var    # once the site looks fine
```

Inside the web root the target folder **must start with a dot** (`.site-caches`): nginx refuses
dot-paths, and the cache holds the per-request log with user names, so it must never be served.
The script refuses a target that is not. It records the mount in `/etc/fstab`, adds the SELinux
rule for the new place, and checks the web user can write there. Done on simrbase-dev for all
three sites on 2026-11-12.

---

## Related

- [Quick Start](../README.md#quick-start) — the normal path
- [SELinux and hardening](SELINUX_AND_HARDENING.md) — required reading on Enforcing hosts
- [PHP version safety](SETUP/PHP_VERSION_SAFETY.md)
- [Hardware sizing](../tools/pages/help/system-requirements.php) — capacity planning
