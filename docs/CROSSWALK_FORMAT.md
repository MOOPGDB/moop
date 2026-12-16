# crosswalk.sqlite — the format MOOP expects

`organisms/<Organism>/crosswalk.sqlite` maps IDs from many sources (transcriptomes, microarrays,
ESTs, gene symbols) to **reference genes**. MOOP uses it for gene links in PAGE results, "Also
known as" on gene pages, and the Rosetta Stone tool (`lib/crosswalk.php`). Pages open it
read-only.

**Who builds it:** normally the compute pipeline (a script in [moop-pipeline](https://github.com/MOOPGDB/moop-pipeline)), and
`copy2moop` ships it next to `organism.sqlite` — the raw mapping files never need to be on the
web server. `scripts/build_crosswalk.php` builds the same file from a local folder (tests, or a
site without a compute pipeline). Both must produce exactly this format.

## Input (what the mapping step produces)

One tab-separated file per **hub** (a reference gene set every accession maps to):

    seq_id <TAB> ref_id <TAB> seq_id_source        (header line exactly this)
    dd_Smed_v4_12_0_1	SMED30005911	dd_Smed_v4

Rows whose `ref_id` is `"NA"` are left out.

## Output

```sql
CREATE TABLE map (
  accession    TEXT NOT NULL,   -- seq_id, as written
  accession_lc TEXT NOT NULL,   -- lower(seq_id): lookups are case-insensitive
  source       TEXT NOT NULL,   -- seq_id_source, e.g. dd_Smed_v4, GPL14150, smed_ncbi_20240424
  ref_id       TEXT NOT NULL,   -- the reference gene / transcript id
  hub          TEXT NOT NULL    -- which hub file the row came from, e.g. schMedS3h1_WBPS19
);
CREATE INDEX m_acc ON map (accession_lc);
CREATE INDEX m_ref ON map (ref_id, hub);
CREATE TABLE meta (key TEXT PRIMARY KEY, value TEXT);
```

`meta` must hold:

| key | value |
|---|---|
| `format` | `crosswalk/1` (or `crosswalk/2`, below) — MOOP refuses a file without it (a wrong file gives a clear error, not odd results) |
| `organism` | the MOOP organism folder name, e.g. `Schmidtea_mediterranea` |
| `built_at` | ISO 8601 time |
| `hubs` | JSON object, hub -> rows loaded, e.g. `{"schMedS3h1_WBPS19":1203019}` |
| `rows`, `accessions`, `genes`, `source_count` | counts (informational; `source_count` was `sources` before 2026-12-08) (informational) |

### `meta.sources` — the file describes itself (2026-12-08)

Since 2026-12-08 every shipped file also carries `sources`: a JSON object, one entry per source in `map`
(and `alias`). With it, the site needs **no** `site_config.php` entry for the organism: the hubs, each
source's MOOP gene set and its default name all come from the file (`moop_crosswalk_file_entry()` in
`lib/crosswalk.php`). Written by the compute side's builder from each organism's `rosettastone.conf` plus a
`sources.tsv` of labels (`moop-notes to_compute/CROSSWALK_SELF_DESCRIBING_FROM_WEB_2026-12-08.md (private)`).

| field | when | meaning |
|---|---|---|
| `hub` | hubs | `true`; hubs are listed in `meta.hubs` order |
| `ids` | always | what the ids ARE: `genes`, `transcripts`, `proteins`, `probes` or `other` |
| `assembly`, `gene_set` | set is on MOOP | MOOP folder names: ids link to gene pages, and a private gene set's ids are hidden |
| `transcripts` | hubs with one | the source holding that hub's transcript ids |
| `label` | recommended | default name for people (else the source name) |

Optional `meta.ambiguous_ids`: ids that mean different sequences in different sources (Smed `Contig…`),
the same structure the site_config entry used (`pattern`, `assemblies`, `papers`).

What visitors see — title, groups, names, outside links, the every-gene column — is set on
Admin → Rosetta Stone and saved in site data (`crosswalk_display`), laid over the file per source: a
source keeps what the file says unless the admin changed it, and the file's gene set is never dropped.
A `site_config.php` `'crosswalk'` entry is now used only for a file without `meta.sources`, or to build
one on the server (`scripts/build_crosswalk.php`).

## crosswalk/2 — main spellings in `map`, other names in `alias` (agreed 2026-12-08)

`moop-notes to_web/CROSSWALK_RELATION_REPLY_FROM_COMPUTE_2026-12-08.md (private)`. MOOP reads `/1` and `/2` (by `meta.format`) until
every organism is rebuilt. Differences from `/1`:

- `map` holds each source's **primary** ids only (the id as in the source's own FASTA).
- Every other name is a row of `alias`, one row per (alias, primary id it names):

```sql
CREATE TABLE alias (
  alias     TEXT NOT NULL,   -- the other name, as written (dd_3_0_1, isotig05429, EG403681, dd_19032)
  alias_lc  TEXT NOT NULL,   -- lower(alias)
  accession TEXT NOT NULL,   -- the primary id it names, exactly as in map.accession
  source    TEXT NOT NULL,   -- that id's source (same as its map rows)
  kind      TEXT NOT NULL,   -- 'synonym' = names ONE id; 'group' = names several (a locus, a contig over its probes)
  rule      TEXT             -- the alias rule that made it (informational)
);
CREATE INDEX a_alias ON alias (alias_lc);
CREATE INDEX a_acc   ON alias (accession, source);
```

- `meta.format` = `crosswalk/2`. MOOP refuses a `/2` file without the `alias` columns above or either index.
- A **group is not one gene** (a dd_Smed_v4 locus can hold paralogs on separate genes): MOOP shows its members
  as separate rows and says how many genes they reach.

What MOOP does with it (`lib/crosswalk.php`): a typed id is looked up in `map` and in `alias`
(`moop_crosswalk_alias_lookup`); the ID Translator's "to" side lists primary ids only; a gene's id list
for records, images and anatomy data includes the other names (`moop_crosswalk_members`), because papers
cite them; downloads gain `typed_id` + `typed_id_kind` after `from_id`.

Hub names must match the organism's `crosswalk` entry in MOOP's configuration, which says which
hubs link to MOOP gene pages (`gene_set`, `assembly`) and which link out. Schmidtea mediterranea:
`schMedS3h1_WBPS19` (S3 h1 genes), `schMedS3h2_WBPS19` (S3 h2 genes), `smed_20140614` (SMED3
transcripts). Since 2026-11-11 compute names every hub and source after its MOOP gene set.

Build to a temporary name and move it into place only when complete (`PRAGMA integrity_check`
= `ok`), so MOOP never opens a half-written file.
