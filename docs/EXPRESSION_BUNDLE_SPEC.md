# Expression bundle — the contract between the compute box and MOOP

**Status:** agreed 2026-10-09 (user). This is the format MOOP reads. Single-cell data adds to it:
`EXPRESSION_SINGLE_CELL_SPEC.md`. Anything that produces it —
today's htseq-count output, a future read-count system, salmon — is the compute box's business.
Background and history: `EXPRESSION_COUNT_TABLES_PLAN.md`.

## The model in one paragraph

Expression data is **built on the compute box and copied to the web server**, the same way the
organism databases are. Each experiment is a folder of plain, greppable text files. A reload is a
clean replace (`rsync --delete`), never an in-place update. **The web server only ever reads these
files** — there is no load step, no database to rebuild, nothing to keep in sync. A read-only checker
on the web server confirms a copy is sound.

## Three levels — do not confuse them

```
experiment    "Embryonic development time course (Dunn Lab)"    one folder; experiment.json "label"
 └ group        "gastrula (24 hpf)"                               one bar on the gene page (a condition)
    └ sample      PRJNA189768.78 (replicate 1)                    one column in counts.tsv / tpm.tsv
                  PRJNA189768.84 (replicate 2)
```

`group` is a condition WITHIN the experiment, not the experiment. Replicates of a group are averaged
for display.

## Layout

```
{organism}/{assembly}/{gene_set}/expression/{experiment}/
    experiment.json        required
    samples.tsv            required
    counts.tsv             required (raw)
    tpm.tsv                required (what the pages read)
    tpm_transcripts.tsv    optional — only from a transcript-level quantifier (salmon etc.)
    qc.tsv                 recommended
    provenance.json        recommended
```

**No exceptions: every bundle has counts.tsv.** Where a study deposited only normalised values, re-quantify
the SRA reads (Davies 2017, GEO GSE82280 RPKM: replaced 2026-12-03 by salmon counts + TPM, https://github.com/MOOPGDB/moop-expression/blob/main/METHODS.md).
Never invent counts from normalised values.

- Names are exactly MOOP's: `Nematostella_vectensis/GCA_033964005.1/NV2/expression/…`.
- `{experiment}` is a short, stable slug: letters, digits, `_ . -` only
  (`Dunn_development_timecourse`). It is an identifier — once published, never rename it.
- On the web server this lives at `organisms/{organism}/{assembly}/{gene_set}/expression/`.
  Copy a whole gene set's `expression/` at once: `rsync -a --delete …/NV2/expression/ host:…/NV2/expression/`.

## General file rules

- Tab-separated, UTF-8, Unix line endings, exactly one header row, no quoting.
- Missing numeric value: `NA`. Missing descriptive value: empty cell.
- Ids are the gene set's exact feature uniquenames **including the version**: `NV2g010624000.1`.

## `counts.tsv` — raw read counts (required)

```
gene_id	PRJNA189768.75	PRJNA189768.81	…
NV2g000001000.1	0	0	…
NV2g010624000.1	3	3	…
```

- One row per gene, one column per sample. Whole numbers only.
- Column headers after `gene_id` are the `sample_id`s, and must match `samples.tsv` exactly.
- **Sorted by `gene_id` in byte order** (`LC_ALL=C sort`). One row per gene, no duplicates.
- Genes only. Do NOT include htseq's `__no_feature`, `__ambiguous`, … lines — they go to `qc.tsv`.

## `tpm.tsv` — what the pages show (required)

Same shape, same samples in the same column order, same sorted gene rows as `counts.tsv`, values in the
experiment's `unit`: TPM (the default) or CPM. The file is called `tpm.tsv` whatever the unit.

**How TPM is computed (gene level, from counts):**

```
length(gene) = total bases in the UNION of all its isoforms' exons
               (overlapping exons counted once — the same model htseq-count -m union counts over)
rate         = count / length
TPM          = rate / (sum of rate over all genes in that sample) × 1,000,000
```

- Only genes of this gene set enter the sum — no `__` counters, no spike-ins.
- Round to 3 decimals. A gene with no exon length cannot have a TPM: write `NA` and report it.
- **If the quantifier gives TPM itself (salmon, kallisto, RSEM), use its values** — they handle
  length better. Gene TPM = sum of its transcripts' TPM.

**CPM instead of TPM — 3'-end libraries (2026-12-03).** TPM divides by gene length because a full-length
library breaks each molecule into fragments along its whole length, so a long gene yields more reads per
molecule. A **3'-end library** (3' Tag-Seq, Lexogen QuantSeq, 10x single-cell) yields **one read per
molecule, from its poly-A end, whatever the gene's length**. Dividing by length would then rank a 10 kb
gene ten times below a 1 kb gene with the same number of molecules. For these, set `"unit": "CPM"` in
`experiment.json` and:

```
CPM = count / (sum of counts over all genes in that sample) × 1,000,000
```

- Same rules otherwise: genes of this gene set only, 3 decimals, columns sum to 1,000,000. No length is
  needed, so a gene with no exon length is a number (0 when uncounted), never `NA`.
- `count_expression.pl` reads `unit` from the bundle's `experiment.json` and computes TPM or CPM to match;
  any other unit stops it. The checker applies the sum and zero-agreement checks (rule 22) to both.
- How to tell a 3'-end library: the reads, not the run table (SRA says `cDNA` either way). 3' Tag-Seq reads
  mostly start with a short leader + `GGG` (template switch) and many end in poly-A; check a few thousand
  reads before counting. First case: the Reitzel Lab Nematostella sets (https://github.com/MOOPGDB/moop-expression/blob/main/METHODS.md).

## Genes with isoforms

- **Gene-level counters** (htseq-count, featureCounts) count a read once for the gene even when it
  lands on an exon shared by several isoforms. No isoform numbers exist; that is fine — the gene page
  is gene-level.
- **Transcript-level quantifiers** (salmon, kallisto, RSEM) apportion shared reads statistically.
  Then ALSO write `tpm_transcripts.tsv` (header `transcript_id`, same samples, transcript
  uniquenames like `NV2t010624001.1`, sorted), and build `tpm.tsv` by summing to genes.

## `samples.tsv` — which sample is which (required)

| Column | Required | Meaning |
|---|---|---|
| `sample_id` | **yes** | Exactly a column header of `counts.tsv`. Unique in the experiment; never reused. |
| `group` | **yes** | The label under the bar — a condition within the experiment, written for a human: `gastrula (24 hpf)`. Replicates share the exact same text. |
| `replicate` | recommended | `1`, `2`, `3`… within the group. |
| `time` | for time courses | When the sample was taken, as **a number and a unit** (`24hpf`, `80min`, `5dpf`). The site draws the experiment as a line through real time when every sample has one (below). |
| `stage` `tissue` `condition` `genotype` `sex` `treatment` `sample_type` | optional | Descriptive. Use these names; empty if not applicable. Several series at the same time points (drawn as one line each) differ in exactly one column: `treatment` (`none (wild type)` / `alpha-amanitin`), `condition` (`wild type` / `foxA mutant`) or `sample_type` (`single animal` / `pooled`, not a treatment). Keep the values short (they label the lines) and consistent. |
| `run_accession` | optional | `SRR765897` |
| `biosample` | optional | `SAMN…` |
| `track_keys` | optional | JBrowse track file name(s), `;`-separated: `PRJNA200689.452.pos.bw;PRJNA200689.452.neg.bw` |
| anything else | optional | Kept, shown nowhere yet, never interpreted. |

Rules:
1. **Row order is display order.** Bars appear in the order groups first appear — zygote before
   gastrula, control before treatments.
2. Every sample in `counts.tsv` is listed exactly once, and nothing else.

```
sample_id	group	replicate	stage	run_accession	track_keys
PRJNA189768.75	zygote (2 hpf)	1	embryo, 2hpf zygote	SRR765897	PRJNA189768.75.bw
PRJNA189768.81	zygote (2 hpf)	2	embryo, 2hpf zygote	SRR765904	PRJNA189768.81.bw
PRJNA189768.76	early blastula (7 hpf)	1	embryo, 7hpf early blastula	SRR765898	PRJNA189768.76.bw
```

### The `time` column — time courses drawn as lines (2026-12-03)

The gene page draws an experiment as **a line through its time points, spaced by real time**, when every sample has a
`time` the site can read, there are at least 3 groups, and no two groups share a time (one group per time point; a group's
time is the mean of its samples'). Otherwise bars. (Web: `moop_expression_hours()` in lib/expression_functions.php;
moop-notes to_compute/EXPRESSION_TIME_COLUMN_FROM_WEB_2026-12-03.md (private).)

| Unit written | Read as | Examples |
|---|---|---|
| `hpf`, `h`, `hr`, `hrs`, `hour(s)` | hours | `12hpf`, `12 hpf`, `2 h`, `1.5 hpf` |
| `min`, `mins`, `minute(s)` | hours ÷ 60 | `80min`, `-20min` (before fertilisation) |
| `dpf`, `d`, `day(s)` | hours × 24 | `5dpf`, `4 d` |

- A space between number and unit is optional (our bundles write none: `24hpf`); case does not matter; a minus sign is allowed.
- **Not read** (the experiment stays bars): a bare number (`12`), a stage word (`gastrula`), a range (`2–3 d`), an empty cell.
- Put the time in **`time`**, not only in the group name or `stage` — the site never parses group names.
- Leave `time` **empty** for a group that is not a time point (an adult): the experiment then stays bars, which is right.
- Do not guess a time from typical staging; a time point needs a source (paper, GEO/BioSample, the lab).
- Checker rule 24 (WARNING): a group or stage mentions a time (`24hpf`, `5 dpf`, `80 min`) but `time` is missing or
  unreadable for some sample.

## `experiment.json` (required)

```json
{
  "label": "Embryonic development time course (Dunn Lab)",
  "summary": "Characterization of differential transcript abundance through time during Nematostella vectensis development",
  "lab": "Dunn Lab",
  "citation": "PMID:23601508",
  "project_accession": "PRJNA189768",
  "assay": "bulk_rna",
  "unit": "TPM",
  "access_level": "PUBLIC",
  "detect_threshold": 1,
  "contact": ""
}
```

- `label` (required) — the experiment's name on the page.
- `access_level` (recommended; missing or misspelled = ADMIN only) — `PUBLIC`, `COLLABORATOR`, `IP_IN_RANGE` or `ADMIN`. Only ever narrows
  who sees it; the reader must already have access to the gene set. A misspelling fails closed (ADMIN only).
  This is the experiment's DEFAULT: an admin's setting in `metadata/access_rules.json` (key
  `expression:{organism}/{assembly}/{gene_set}/{experiment}`, `docs/security/DATA_ACCESS_RULES.md`) replaces it.
- `assay` — `bulk_rna`, or `scrna` (single-cell: cell types as groups; its extra files and rules
  are in `EXPRESSION_SINGLE_CELL_SPEC.md`).
- `unit` — what the values in `tpm.tsv` are: `TPM` for bulk RNA-seq, `CPM` for 3'-end libraries
  (3' Tag-Seq, QuantSeq) and single-cell pseudobulk (see "CPM instead of TPM" above). MOOP shows it beside every value and in the TSV downloads (it never changes a number).
  Absent = `TPM`. Can be corrected by an override.
- `detect_threshold` — the value (in `unit`) a condition must reach for "detected". Default 1.
- `citation` — `PMID:nnnn` becomes a PubMed link.

## `qc.tsv` (recommended)

One row per sample: `sample_id`, `assigned_to_genes`, then one column per counter the quantifier
reported (`__no_feature`, `__ambiguous`, `__alignment_not_unique`, …). It is how a wrong strand
setting gets caught: 2026-10-09, every "stranded" Nvec library had 3–7% assigned vs ~40% for the rest.

## `provenance.json` (recommended)

How it was made — free-form, but at least:
`genome`, `annotation_gff`, `annotation_gff_md5`, `aligner` + `aligner_version`,
`quantifier` + `quantifier_version` + `quantifier_params` (e.g. `htseq-count -s reverse -m union -t exon`),
`strandedness`, `run_by`, `run_date`.

## Large files — tabix, later, only if needed

Today a `tpm.tsv` is ~1 MB and a gene's row is found by reading it (≈1 ms). If one ever gets large
(transcript-level, hundreds of samples), the compute box may ship it bgzipped and indexed instead:

```
#gene_id	pos	S1	S2	…          (gene id as tabix "sequence name", constant pos 1)
bgzip tpm.tsv && tabix -s1 -b2 -e2 -c'#' tpm.tsv.gz
```

MOOP uses `tpm.tsv.gz` + `.tbi` whenever present. `zgrep` still works. Measured 2026-10-09: ~20 ms
per query (mostly process start), flat regardless of file size — slower than plain reading at today's
sizes, faster once files are big.

## Changing things on the web server — overrides, never edits

The bundle is a pure copy of what the compute box made: a web-side edit to `experiment.json` would be
silently undone by the next `rsync --delete` — and for `access_level` that means data quietly going
public again. So web-side decisions live in MOOP's own metadata (site data, backed up by the snapshot,
like `organism_assembly_groups.json`):

```json
// metadata/expression_overrides.json
{
  "Nematostella_vectensis/GCA_033964005.1/NV2/Lotan_heavy_metals": { "label": "Heavy metals (Lotan 2024)" }
}
```

- Key = `{organism}/{assembly}/{gene_set}/{experiment}`. Values replace the bundle's `experiment.json`
  fields of the same name (`label`, `detect_threshold`, `summary`, `citation`, `unit`).
- **Not `access_level`** (since 2026-11-13): who may see an experiment is set in
  `metadata/access_rules.json`, the one place for every analysis's access (`lib/access_rules.php`). An
  override that still carries `access_level` makes that experiment admins-only until it is moved there.
- The bundle's value is the default; the override wins. The bundle is never modified on the web server.
- Future (user, 2026-10-09): an admin helper page edits this file, like the other admin JSON editors.
- An override whose experiment no longer exists should be reported on the web side (the compute checker cannot see
  this file).

## What the web server does

- **Reads** the files on each gene page (and in the tool). Writes nothing.
- **Skips and logs** any experiment it cannot read — a half-copied folder never breaks a gene page.
- **Checked before shipping, on the compute side** (decided 2026-12-02): `config/expression/check_expression_bundle.pl`
  applies the rules the site's code enforces (`moop-notes to_compute/EXPRESSION_CHECKER_FROM_WEB_2026-12-02.md (private)`): gene ids against
  the gene set, samples ↔ columns, header, values, duplicates, access_level, TPM sums. `make_bundle.sh` runs it after
  counting; `copy2moop_v2.sh` runs it on each bundle and does not send one with errors. (`check_expression.php`
  was planned for the web server and never built.)
