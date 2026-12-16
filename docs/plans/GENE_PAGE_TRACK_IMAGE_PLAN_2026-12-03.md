# Gene page: a genome-browser picture of chosen tracks (ChIP, methylation, ATAC) — plan, 2026-12-03

**Asked by Sofia (12-03):** "when you expand the card you see the image", a config saying which tracks go in it,
fixed heights, a link to the genome browser with those tracks open, and the install handled like the JBrowse CLI.
**Status (2026-12-16):** built and live on gene pages (lib/gene_track_picture.php, the moop-jbimg service); step 5 is compute-side. Older status: plan agreed in outline; nothing built. Mockup was `tmp/epi/bra.png` (deleted after review).

## What was proven on 12-03

- `@jbrowse/img` 4.3.0 (`jb2export`) draws real NV2 tracks to SVG/PNG from the command line, reading the
  tracks server's bigWigs through signed `tracks.php?file=…&token=…` addresses (`generateTrackToken()`, 1 h).
- Mockup: Brachyury (NV2g010624000.1, chr2:156,949-171,411) with RNA, H3K4me3 x3 stages, Pol II, H3K27ac, p300,
  H3K4me1, H3K36me3, input, methylation. Biology read cleanly: promoter active at gastrula + planula, not adult;
  Pol II at the TSS; H3K36me3 over the body; two p300 peaks upstream (candidate enhancers).
- **Cost per render (12 tracks, 14.5 kb):** 3.3-3.7 s, 200-320 MB RAM.
- ⚠️ **CORRECTED 12-04: `--jitless` does NOT work.** It switches WebAssembly off, and JBrowse 4.3 decodes
  bigWig (@gmod/bbi), bgzip (@gmod/bgzf-filehandle) and Node's fetch (undici) with WebAssembly: every track
  draws "Error: fetch failed", exit status 0. The 12-03 "--jitless not slower" figure timed error pictures.
  Measured 12-04, one NV2 H3K4me3 bigWig at Brachyury: no flag = signal, 4.0 s, 370 MB; --jitless = error box.
  `--wasm-jitless` is not compiled into Node release builds. => drawing runs in the moop-jbimg service.
- ⚠️ A failed track is drawn as red "Error: ..." text CONTAINING ITS SIGNED URL (token included) -- "the SVG
  holds no URLs" is only true when every track succeeds. The worker refuses any picture with drawn errors.
  Output: SVG 300 KB (crisp, zoomable), PNG 167 KB.
- Config must be passed as `--config` + `--session` (the README's `--configtracks` does not exist in 4.3).

## Problems the mockup exposed (must be solved, not just drawn)

1. **Heights (Sofia: "we need to set the heights").** Each track autoscaled on its own: adult H3K4me3 (max 0.35)
   looked as tall as gastrula (max 4). Every track in the config gets a FIXED y-range (`minmax:0:N`), the same
   on every gene, so a tall bump means the same thing on every page. Tracks of one mark share one N.
   Admin helper later: suggest N from the bigWig (e.g. a high percentile via `bigWigSummary`, already installed).
2. **Replicates:** one replicate per mark drawn; H3K27ac rep 1 is sparse. Prefer the existing grouped (combo)
   tracks or one pooled bigWig from compute. Check jb2export draws MultiQuantitativeTrack before relying on it.
3. **Methylation:** 1 of 5 runs drawn; nearly empty. Without coverage, 0% and "no reads" look identical. Needs
   compute: pool the 5 runs (probably one adult sample -- check SRA), and a coverage track or a min-coverage mask.
   Also confirm whether the Bismark bigWigs hold % methylation (looks like it: one CpG at 100).
4. **Gaps:** all tracks blank ~167 kb (assembly gap / unmappable). Fine in a browser; the (i) should say blank
   across every track = no data, not "closed".

## Design

**Card:** "Chromatin and methylation" on the gene page, CLOSED by default (feedback: closed cards, no sidebar).
**Drawn only when a visitor asks (Sofia 12-03):** never generated for every gene ahead of time. If the image is
already cached it shows as soon as the card opens; if not, the card shows a **Show picture** button, and pressing
it draws it (spinner: "Drawing from the genome browser... a few seconds") and caches it for everyone after.
Under the image: **Open in genome browser** (`jbrowse2.php?organism=&assembly=&loc=&tracks=id1,id2,...` --
`&tracks=` already supported, js/modules/jbrowse2-browser.js:44), **Download SVG**, and an (i) explaining each
mark in plain words (active promoter, enhancer, transcribed body, methylation, input = control).
Region: the gene +/- 2 kb (setting), minimum ~5 kb so a short gene is readable.

**Config (site data, per assembly):** `metadata/gene_page_tracks.json`, edited on Admin -> Manage JBrowse (new
tab). Per assembly: ordered list of `{trackId, label, colour, height_px, max}`; flank; on/off. Only tracks that
exist in that assembly's JBrowse config. **v1: PUBLIC tracks only** -> one cached image serves everyone and no
per-user access logic in the renderer. (Later: per-access-tier images if collaborator-only tracks are wanted.)
Colours by MEANING, fixed site-wide (data colours, not themed): active marks green, enhancer marks amber/brown,
transcription blue, repressive red/purple, input grey, methylation purple.

**Renderer:** `api/gene_track_image.php?organism=&assembly=&gene=` (tool_init; access checked: gene set visible).
- Cache: `{cache_path}/gene_track_images/{org}/{asm}/{confighash}/{gene}.svg`. The hash covers the config AND
  the referenced track definitions, so a sheet edit (e.g. the H3K26me3 -> H3K36me3 typo fix) makes new images.
- Miss: build a temp config with signed URLs (never written into the cache or the SVG -- checked 12-03: the SVG
  holds no URLs), run `jb2export` with a timeout (20 s), verify output, rename into place.
- **Concurrency limit**: at most 2 renders at once (flock slots, the blast_queue.php design -- queues must never
  get stuck: bounded wait, then "busy, try again"). 200-320 MB each.
- Add the endpoint to `rate_limit_heavy` (site_config default) + `moop_monitor_class()` (CLAUDE.md security table).
- Temp dir explicit (php-fpm PrivateTmp). Housekeeping: prune the cache (age/size) like other caches.
- Optional CLI `scripts/prewarm_gene_track_images.php` for featured genes.

**Install — BUILT 12-04 (step 1):** one bundle (`scripts/build_jbrowse_cli.sh`: Node LTS + @jbrowse/cli +
@jbrowse/img, versions = jbrowse2/version.txt; TMPDIR + npm cache inside the build dir since /tmp is noexec;
canvas prebuilt binary via npm's normal install) + `sudo scripts/install_jbrowse_cli.sh` (CLI as before;
`/usr/local/bin/jb2export` for shells; worker `/usr/local/lib/jbrowse-cli/moop/jbimg_worker.mjs`;
`/etc/moop-jbimg.json` lists every site's queue + readable roots; `moop-jbimg.path` (PathExistsGlob
`{cache}/jbimg-queue/*.req`) starts `moop-jbimg.service` (oneshot, User=apache, sandboxed, MemoryMax 1.5G,
drains the queues one at a time). Chosen 12-04 over `httpd_execmem on` (Sofia). PHP side: `lib/jbimg.php`
`moop_jbimg_render($req, $wait)` -- queue limit 6, waits, withdraws on timeout. Concurrency is therefore 1 per
host (not 2 flock slots as planned). setup-check: release alignment + draws a bgzip GFF test picture end to end.
Docs: README step 9 + Updating, INSTALL.md, UPGRADING.md step 6, CLAUDE.md install list + §11.

**Config + admin card — BUILT 12-04 (step 2):** `lib/gene_track_picture.php` (load/validate/save, candidates),
`admin/api/gene_track_picture.php` (list/load/save), card "Gene page picture" on Manage JBrowse
(`js/gene-track-picture-admin.js`). File `metadata/gene_page_tracks.json` (in the site-data backup list):
`assemblies.{org}.{asm} = {enabled, flank_bp, tracks:[{trackId, label, height_px, max}]}`. Choosable = PUBLIC
bigWig + grouped (MultiQuantitativeTrack) tracks of that assembly (NV2: 1,229). Max 12 tracks, height 20-200,
max REQUIRED; a newly added track copies the max of an already-chosen track of the same mark (name's first word).
No per-track colour in v1: grouped tracks keep their own colours. Lock file in the cache root.

**Tested 12-04 through the service (NV2, chr1:9548055-9565043, 3.5 s each):**
- jb2export DRAWS a grouped track: one row per file, and the Technau groups include the matching INPUT rows
  (4 files = 2 reps + 2 inputs) -- good for reading the picture (peak counts only if input is flat).
- Fixed scale: grouped -> `minScore`/`maxScore` on the TRACK CONFIG display (`displays:[{type:
  'MultiLinearWiggleDisplay', displayId, minScore, maxScore}]`); single bigWig -> session display
  `constraints:{min,max}`. Session `minScore/maxScore` is IGNORED (autoscaled to 0-9). Clipped signal gets a red cap.
- ⚠️ Grouped rows' NAME LABELS ARE DRAWN OVER THE DATA (left ~150 px): a real H3K4me3 peak at ~9,549 kb was hidden.
  Step 3 must turn those labels off (or move them) -- check the MultiLinearWiggleDisplay options.
- Gene model: annotations.gff3.gz lives in `data/genomes/...` (real files), which is NOT in the worker's roots
  (/etc/moop-jbimg.json lists only organisms/) -> SOLVED by the region cut below (no installer change). The FASTA is fine (symlink into organisms/).
- Signing: the token code is inside the endpoint `api/jbrowse2/config.php` (addTokensToTrack/addTokenToAdapterUrls);
  step 3 should move it to lib/ and sign with the REAL tracks-server URL (never the proxy path -- the worker is not
  a browser).

**DESIGN CHOSEN by Sofia 12-04 (demo "6", Brachyury):** gene model (boxes) on top; then ONE ROW PER MARK = a grouped
track with its REPLICATES OVERLAID, filled (`MultiLinearWiggleDisplay`, `defaultRendering`/`rendererTypeNameState`
'xyplot'; replicate 1 dark, 2 light of the mark's colour); INPUT files left out (`moop_gtp_sample_parts()`, by file
name) EXCEPT ONE: **revised same day to demo "7a"** -- the group's first input file is drawn LAST in the same
row, colour `rgba(40,40,40,0.45)` (see-through dark band over the replicates; `moop_gtp_input_part()`); label
"· 2 replicates + input · scale 0–10". A true line is impossible in a filled row (one rendering per row). Fixed scale on the track-config display (`minScore/maxScore`) and written in the label
("· 2 replicates · scale 0–10", since jb2export draws no tick numbers with a fixed scale); colours by meaning set
per replicate on the subadapter (`color`). Gene row: LinearBasicDisplay height 70. This also removes the
"labels over data" problem (that came from multi-ROW mode). Single bigWigs: `color` on the display config +
session `constraints`. Groups with no single stage (time series, all-stage) are warned about in the picker.
Typical maxima measured (rep 1, 40 random genes, ~90th pct): H3K4me3 10, Pol II 10, H3K27ac 8, p300 4,
H3K36me3 4, H3K4me1 3, input 3, RNA-seq 15, methylation 100 %.

**Region (12-04, Sofia):** two settings by the gene's STRAND -- `upstream_bp` (default 5000) and `downstream_bp`
(default 2000) -- replacing the symmetric `flank_bp`: regulatory DNA is mostly upstream and in introns. The renderer
must flip them for minus-strand genes. (Brachyury looked as if it had no upstream: the 5 kb upstream is filled by
NV2g010623000.1, whose model ends 3 bp before Brachyury starts and is one short CDS inside ~11 kb of UTR -- looks
like a run-on/merged model; worth telling compute.)

### The card's (i) text -- Sofia asked for ALL of it (12-04). Plain words; one line per mark, then how to read it.
Labels in the picture: "p300 (active enhancers and promoters)" -- NOT "(active enhancer)", which invited reading
every peak as an enhancer of this gene.

**What the picture shows.** Signals from experiments that map where proteins and chemical marks sit on the DNA
(ChIP-seq), around this gene. Each row is one mark at one stage; the gene's exons are the boxes at the top.

**How to read a row.**
- The two replicates (repeat experiments) are drawn on top of each other, dark and light. Where they agree, the
  signal is reproducible; a peak in only one replicate is doubtful.
- The see-through dark band is the **input** (control): DNA processed the same way without the antibody. Only
  colour rising clearly ABOVE the band means enrichment; signal at the band's level is background.
- Every row has a **fixed scale**, the same on every gene (written in its label), so a tall peak means the same
  thing on every page. A red line at the top means the signal goes higher than the scale.
- Blank in every row at once = no data there (a gap in the assembly or DNA reads cannot be placed), not "no mark".

**The marks.**
- **H3K4me3** -- active promoter: where transcription starts on a gene that is switched on (or ready to be).
- **H3K27ac** -- active promoters and active enhancers.
- **H3K4me1** -- enhancers, active or waiting ("primed"); also flanks active promoters.
- **H3K36me3** -- the body of a gene that is being transcribed; it builds up toward the gene's end.
- **Pol II** -- RNA polymerase II, the enzyme that makes the RNA; a peak at the start, spread over the body when transcribed.
- **p300** -- a coactivator that transcription factors recruit to DNA they are using: active enhancers and also
  active promoters.
- **Input** -- the control described above.
- **DNA methylation** (bisulfite) -- percent of reads methylated at each CpG (0-100 %). Reads 0 both where the DNA
  is unmethylated and where there are no reads.
- **RNA-seq** -- how much RNA is made, by strand.

**What it cannot tell you.**
- A peak is a *candidate* regulatory element, not a proven one; proof needs an experiment (a reporter assay or a deletion).
- Enhancers can sit upstream, inside introns, downstream, or inside a NEIGHBOURING gene, and act through DNA
  looping -- so the nearest gene is not necessarily the one it controls.
- Antibodies against p300 and Pol II enrich weakly: trust peaks seen in both replicates and clearly above the input.

**More:** Open in genome browser (all replicates and inputs, any region). Source per row: the track's study; for the
Technau Nematostella tracks, Schwaiger et al. 2014, Genome Research 24:639-650, https://doi.org/10.1101/gr.162529.113

**Gene of interest coloured, neighbours grey (12-04, Sofia, demo "8") -- and it SOLVES the gene-model roots problem.**
The renderer cuts the region out of `annotations.gff3.gz` with tabix into its own queue work dir, tags the gene and
all its descendants (gene -> transcripts -> exons/CDS, by ID/Parent) with `focus=1`, bgzips + indexes it, and the
gene track's display uses `renderer: {type:'SvgFeatureRenderer', color1:"jexl:get(feature,'focus')=='1'?'goldenrod':'#d4d4d4'",
color3:"jexl:get(feature,'focus')=='1'?'#357089':'#e6e6e6'"}`. jexl works in jb2export. Because the cut lives in the
queue (a path the worker already may read), **data/genomes need NOT be added to the worker's roots -- no installer
change, no extra sudo.** (Neighbour LABELS are still black/blue; grey them too if a label colour slot exists.)

**Endpoint + cache — BUILT 12-04 (step 3):**
- `lib/gene_track_picture_draw.php`: region (`moop_gtp_region`, strand-aware, min 5 kb, clamped to the .fai
  length), gene-model cut + focus tag, request builder (demo 8 design: replicates overlaid, first input as a
  see-through band, fixed scale in the label; single bigWig = session constraints), colours by meaning
  (`MOOP_GTP_PALETTE`, keyed by the track name's first word, then technique), cache, per-gene lock, clear, prune.
- Cache: `{cache}/gene_track_pictures/{org}/{asm}/{gene_set}/{fingerprint}/{gene}.svg.gz` (gzipped, ~190 KB).
  Fingerprint = settings + md5 of each chosen track's definition file + gene track size/mtime +
  `MOOP_GTP_RENDER_VERSION` (bump it when the drawing changes). Older fingerprint folders of a gene set are
  deleted on the next drawing. Housekeeping `gene_track_pictures_prune`: older than 30 days.
- Settings now record each track's `file` (filled in by the server from the candidate list): track files are
  NOT always named after their trackId (Congeria's are hashed ids).
- `api/gene_track_picture.php`: GET = the cached SVG (404 JSON `state: not_drawn|off` otherwise; `&download=1`
  = attachment), POST (+CSRF) = draw. Drawing is POST-only so crawlers never start one. Access =
  `moop_gene_lookup()` (the gene page's rule). SVG served with `default-src 'none'` CSP, gzip passed through.
  In `rate_limit_heavy` (site_config default).
- Admin card: "Draw test picture" (saved settings, works before the picture is switched on) + "Redraw all
  pictures" (admin/api actions `preview`, `clear`).
- Token signing moved to `lib/jbrowse/track_urls.php` (unchanged; new `$for_browser=false` = no tracks proxy).
- Measured through the web: draw 3.4 s, cached reply 11 ms; two requests for the same gene at once = one drawing.
- ⚠️ nginx (`fastcgi_intercept_errors` + `error_page 500 502 503 504`) replaces a PHP 5xx body with its own
  page -- so failures answer 200/422 + `ok:false`, never 5xx, or the visitor never sees the reason.
- ⚠️ A folder made from the shell (smr umask 027) was 2750 and php-fpm could not write into it: every
  `mkdir` in the draw path runs under `umask(0007)`.

**Human check — BUILT 12-04:** a NEW drawing by an anonymous visitor needs a fresh Turnstile token (widget action
`gene_picture`; POST field `cf-turnstile-response`; else 403 `{human_required, sitekey}` -> the step-4 card shows the
widget) + max 20 new drawings/hour/session. Already-drawn pictures: no check. Signed-in + institute visitors exempt
(tools/feedback.php rule). 'unreachable' Cloudflare lets it through (page-check rule). Tested: no token / forged token
403, signed-in draws, cached served.

**NV2 tracks chosen by Sofia 12-04 ("stage story", 12 rows, 45 px, saved OFF until step 4):** H3K4me3 x3 stages (max 10),
H3K27ac x3 (8), p300 gastrula+planula (4), H3K4me1 gastrula+planula (3), H3K36me3 gastrula (4), Pol II gastrula (10).
Labels "MARK · meaning · stage" (gastrula 24 hpf / planula 96 hpf / adult female); the picture appends replicates + scale.
Left out: H3K4me2 (redundant), all-stage "Vienna" groups (mixed), methylation (until compute pools + coverage).
Scales re-measured (60 genes, rep 1, per-gene max over gene +/- 2 kb): H3K4me3 median 6.3 / p90 9.8; H3K27ac planula
3.6 / 7.6; Pol II 3.7 / 10.9; H3K4me1 1.8 / 2.6; p300 1.3 / 3.1. Brachyury looks modest (H3K4me3 4.0) because it is on in
few cells of a whole-embryo sample -- kept the scales (lowering would clip the median gene).
Drawing tweaks: legend per row OFF (`showSidebar: false` -- 4.3's name; `showLegend` is ignored), gene row 95 px
(the first label covered the gene's description). Order changed same day: histone marks first (H3K4me3, H3K27ac,
H3K4me1, H3K36me3), then the bound proteins (p300, Pol II).
⚠️ Labels sat FLUSH on the row above's baseline -> read as the wrong row (I read H3K27ac planula as adult female).
jb2export's own fixes do not fit (`--trackLabels left` needs a worker reinstall and eats half the width; a spacer row
cannot be under 20 px). Fix: `moop_gtp_space_rows()` adds 10 px above each row in the finished SVG; if the 4.3 row
pattern does not match exactly, the picture is left unchanged (smoke-tested). RENDER_VERSION 3.

**Gene page card — BUILT 12-04 (step 4, uncommitted at writing):** closed card after Expression
(`tools/pages/parent.php`, `#pnav-trackpicture`), data from `moop_gtp_card()` (lib/gene_track_picture_draw.php;
only asks the cache, never draws). Title per assembly (`title`, default "Chromatin around this gene", max 60,
editable on the admin card; not part of the picture fingerprint, so renaming redraws nothing). Cached picture
shows when the card opens; otherwise **Show picture** POSTs; Turnstile widget rendered on `human_required`
and the drawing retried with its token (`js/modules/gene-track-picture.js`). Opening is watched with a
MutationObserver: collapse-handler.js fires no `shown.bs.collapse`. Picture in an `<img>` (no script can run).
**Open in genome browser** = jbrowse2.php `loc` = the drawn region + `sessionTrackId` = the chosen track ids.
**Download SVG** after it is shown. "Data:" line built from each track's sheet metadata (source · experiment,
PMID -> PubMed link), so no extra setting. (i) = the text above, all of it.
Tested: CLI render with an enabled temp copy of the settings (card, link, sources right); live page with the
setting OFF unchanged (no card); suites green. NOT yet clicked in a browser (needs the setting ON).

## Build order

1. Install scripts + setup-check (nothing visible yet). 2. Config file + admin tab (track picker, heights).
3. Endpoint + cache + concurrency (BUILT 12-04). 4. Gene page card + (i) + link out + download (BUILT 12-04). 5. Ask compute: pooled
replicates/methylation + coverage, bigWig units; ATAC alignments into the track pipeline.
