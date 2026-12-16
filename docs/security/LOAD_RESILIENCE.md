# Load resilience: memory, BLAST and timeouts

How MOOP keeps a few heavy requests from taking the whole site down, and what to install on a new
host. The design came out of a capacity test that replayed the real form submissions at rising
numbers of simultaneous users.

## What the capacity test found

- **Memory runs out before CPU.** Gene pages, searches, primer tools and protein BLAST stay
  cheap under load. Genome BLAST (tblastn/tblastx) is the exception: its working memory is a
  multiple of the database's sequence file, so a handful of searches against large genomes can
  exhaust RAM.
- **One out-of-memory BLAST stopped the whole site.** With systemd's defaults for php-fpm
  (`OOMPolicy=stop`, `Restart=no`) the kernel's OOM kill of one BLAST stopped every php-fpm
  worker, and nothing restarted it.
- **Nothing limited concurrent BLASTs.** Every request ran at once.
- **A very large result crashed the page.** A permissive search (low-complexity filter off, big
  genome) produced output PHP could not hold, after a long wait, for one user.
- **nginx gave up too early.** Its default 60 s `fastcgi_read_timeout` is shorter than a queued
  BLAST's wait plus run time, so the user got a 504 while the search went on for nobody.
- Under BLAST load nothing else slowed down: searches and gene pages were unaffected.
- CPU only matters once more genome BLASTs run at the same moment than cores / threads per
  search. Cold searches cost more than warm ones; RAM for the page cache helps there.

## php-fpm survives an out-of-memory request

`sudo scripts/install_php_fpm_resilience.sh` installs a systemd drop-in
(`php*-fpm.service.d/moop-resilience.conf`):

- `OOMPolicy=continue`: the killed BLAST fails (that user sees an error); php-fpm keeps serving.
- `Restart=always`: if php-fpm itself dies, systemd starts it again (a deliberate
  `systemctl stop` still stops it).

It does not prevent memory exhaustion (the BLAST queue does that); it turns "site down until
someone notices" into "one search fails". php-fpm's own unit file is left untouched, so OS
updates still apply. Undo: remove the drop-in and `systemctl daemon-reload`.

## BLAST queue

`lib/blast_queue.php`. At most a memory budget's worth of BLAST runs at once; the rest wait in
line, and the BLAST page shows their place ("Server busy: your search is 2nd in line"). Primer
BLAST and `api/v1/blast.php` use the same queue.

- **Memory units.** The budget is divided into 256 MB units. Each search is estimated from the
  database's sequence file size times a factor per program (tblastn/tblastx 3.5x, blastn 1.2x,
  blastp/blastx 1.5x), at least one unit, and holds that many unit locks while it runs.
- **Fair line.** Only the head of the line tries to start, so a big search cannot be starved by a
  stream of small ones.
- **Cannot get stuck.** There is no job table, worker process or "running" flag to go stale.
  Every piece of state is a `flock()` held by the PHP request that owns it, and the kernel
  releases it the moment that process dies, however it dies. Leftover files mean nothing; only
  held locks count.
- **Bounded both ways.** A waiter gives up after `blast_queue_max_wait` with "busy, try again";
  a running BLAST is killed after `blast_max_runtime` (`timeout`).
- **Fails open.** If the queue directory (`<cache_path>/blast_queue/`) cannot be used, the search
  runs unqueued and the reason goes to the error log. A broken queue never stops BLAST.

## Settings

In `config/site_config.php`; the queue, output and hits settings are editable on Admin -> Site
Configuration (BLAST Queue card, "Automatic" = 0):

| Setting | Default | Meaning |
|---|---|---|
| `blast_num_threads` | 2 | CPU threads per search |
| `blast_memory_budget_mb` | 0 = 60% of RAM | memory all running BLASTs may use together |
| `blast_max_concurrent` | 0 = cores / threads + 2 | searches running at once, whatever their size |
| `blast_queue_max_wait` | 120 s | wait for a turn before "busy, try again" |
| `blast_max_runtime` | 150 s | a running search is stopped after this |
| `blast_max_output_mb` | 5 | larger results are refused with the reason and what to change |
| `blast_max_hits` | 1000 | ceiling on Maximum Hits |
| `blast_max_query_seqs` / `blast_max_query_letters` | 10 / 100000 | size of one query |

The output limit is checked on the BLAST archive before formatting: the results page holds
several copies of the result, so the XML must stay well under PHP's memory limit. Bigger jobs
belong on BLAST+ locally with the downloadable FASTA.

**`blast_queue_max_wait + blast_max_runtime` must stay under nginx's `fastcgi_read_timeout`.**

## nginx timeouts

`sudo scripts/install_nginx_timeouts.sh` writes `default.d/moop-timeouts.conf` with
`fastcgi_read_timeout 300s` (both server blocks include `default.d`), runs `nginx -t` and reloads
only if that passes. It applies to every PHP page (it also covers large exports); it does not let
a page run longer, PHP's own limits still apply. The file is made world-readable so setup-check
can confirm the value. Raise it if you raise the queue settings.

## Sizing memory

Size RAM for your largest genome BLAST databases times the number of genome searches you expect
at once: a tblastn holds about 3.5 times the database's `.nsq` size. Leave the rest for php-fpm,
the OS and the page cache that search relies on. The queue budget follows RAM automatically.
Add cores only when the queue is regularly non-empty in normal use.

## setup-check

Section "Load Resilience":

- php-fpm resilience drop-in present (else a warning with the install command).
- nginx's `fastcgi_read_timeout` is longer than `blast_queue_max_wait + blast_max_runtime`, read
  from the site's own settings (warns if shorter, or if the file exists but only root can read it).

Both are root steps; a new machine needs them (README Quick Start step 8, `docs/INSTALL.md`).
