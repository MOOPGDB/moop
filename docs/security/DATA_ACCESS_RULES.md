# Data access rules: data sets, analyses, content pages

Who may see what on a MOOP site, beyond the access levels themselves (PUBLIC, IP_IN_RANGE,
COLLABORATOR, ADMIN; see `CLAUDE.md` §4 and `includes/access_control.php`).

## The rule

**If any parent is private to you, so is the item.** Organism -> assembly -> gene set -> analysis.
A content page is either open or tied to a data set, and follows the same rule.

- **Private and missing look the same: 404.** A private page, gene set or analysis never says
  "you may not see this"; that would confirm it exists (retired data behaves the same way).
- **A child can only narrow access, never widen it.** An analysis can be more private than its
  gene set, never more public. One direction keeps the rule checkable at a glance.
- **No call site decides access by itself.** New code calls one of the two checks below.
- **Fails closed.** An unknown setting, a dataset rule without a usable data set, or an
  `access_rules.json` that exists but cannot be read means "admins only", never "everyone".

## The two checks

- `moop_dataset_visible($organism, $assembly, $gene_set, $analysis = '')`
  (`includes/access_control.php`): the data set must exist on this site and the visitor must have
  the gene set (`has_gene_set_access()`: public flag or PUBLIC group, collaborator list, admin,
  IP range). With an analysis key, the analysis rule must pass too. Used by every side file of a
  data set: gene images, ortholog and gene-family cards, expression, curations, ID mappings,
  KEGG maps (`docs/ORGANISM_SIDE_FILES.md`).
- `moop_page_visible($slug)` (`lib/access_rules.php`): content pages; a "dataset" page calls
  `moop_dataset_visible()`.

Data sets themselves keep their own home: `metadata/organism_assembly_groups.json` (which gene
sets are public; groups decide which collaborators see what) and the users file (each
collaborator's access list). Groups do not grant access to people; only "public" (or the legacy
`PUBLIC` group) does.

## Settings (who sees it)

| Setting | Who sees it |
|---|---|
| `dataset` | whoever may see that organism / assembly / gene set (default for an analysis) |
| `everyone` | public (default for a content page; never offered for an analysis) |
| `logged_in` | collaborators, internal network, admins |
| `internal` | internal network (IP_IN_RANGE) + admins, not outside collaborators |
| `admins` | admins only: drafts, things not ready |

Named collaborators per page or analysis are deliberately not supported.

## access_rules.json

`{metadata_path}/access_rules.json`: site data, written by the web, included in the site-data
backup snapshot. Only items that differ from their default are stored, so it stays short:

```json
{ "pages":    { "unpublished-atlas": {"visible_to": "dataset", "organism": "Org", "assembly": "asm", "gene_set": "gs"},
                "draft-faq":         {"visible_to": "admins"} },
  "analyses": { "expression:Org/asm/gs/Some_experiment": {"visible_to": "internal"} } }
```

Choosing the default clears a rule; a save that changes nothing does not write.

## Content pages

`moop_page_for_visitor()` (`lib/content_pages.php`) is used everywhere a page is read for a
visitor: `page.php`, the home page (falls back to MOOP's own home), `{include:}`, the menu
(`ConfigManager::menuLink`) and the ontology term pages. A page the visitor may not see is a 404
and is dropped from menus and includes. Deleting a page drops its rule. Not covered: a link to a
private page typed by hand inside another page's HTML stays a link and 404s.

## Analyses

Keyed `kind:name` (`MOOP_ANALYSIS_KINDS`):

| Kind | Name |
|---|---|
| `expression` | `{organism}/{assembly}/{gene_set}/{experiment folder}` |
| `images` | `{organism}/{analysis}` (`gene_images.sqlite`'s analysis column) |
| `clade` | `{clade}` (an OrthoFinder run; each row it shows still needs its own data set) |
| `atlas` | `{organism}/{assembly}/{gene_set}/{name}` (a spatial atlas, `lib/spatial_atlas.php`) |

`moop_dataset_visible($org, $asm, $gs, $key)` = the data set AND `moop_analysis_allows($key)`.
An expression bundle's own `access_level` (`experiment.json`) is that analysis's *default*; a
rule replaces it. `everyone` is refused on save and read as admins-only if found stored. A
malformed key fails closed. Image analysis names that cannot form a key are rejected at build.

## Crosswalk rows

Everything read from `crosswalk.sqlite` (ID Translator, the gene page's "same gene" card, the
anatomy expression search) goes through one rule in `lib/crosswalk.php`:
`moop_crosswalk_entry_visible()` / `moop_crosswalk_row_visible()`. A row is shown only when both
its **hub** (the reference gene's gene set) and its **source** (where the ID comes from) are
visible:

- A hub or source that is a gene set loaded on this site follows that gene set. A private gene
  set's IDs, and every mapping *through* a private reference gene, are left out, not merely
  unlinked: even an ID says the data set exists.
- Anything else (ESTs, arrays, old transcriptomes, a gene set not loaded here) follows the
  organism: visible when the organism has no genome data on this site (a standalone crosswalk),
  else when the viewer may see some of the organism.

Published curations themselves stay shown; only their gene links are filtered.

## BLAST-only genomes

A genome offered for BLAST with no gene set loaded. It is an `organism_assembly_groups.json`
entry whose `gene_set` is the word `blast_only` (`MOOP_BLAST_ONLY`; a word rather than `''`
because an empty string is falsy in JavaScript). `moop_blast_only_genome()` accepts it only when
the organism is already on the site (has `organism.sqlite`), the assembly directory holds the
genome FASTA or its BLAST index, it has no gene-set subdirectory (then it is that gene set's
genome), and its `genome.json` declares `"blast_only": true` (so an assembly mid-setup is not
offered). Access is the ordinary gene-set rule with gene set `blast_only`: the entry's groups or
public flag, a collaborator's `{assembly: true}`, `*`, or an explicit `blast_only` in their list.

## Access overview page

Admin -> Access Overview (`admin/access_overview.php`, rows from `lib/access_overview.php`):
"who can see what", every item on one list.

- **Read-only logic:** it decides nothing. Every answer comes from the same functions the site
  uses, so it cannot disagree with the site.
- **One provider per kind** (`moop_access_overview_providers()`): gene sets, expression, image
  analyses, clades, atlases, JBrowse tracks (read-only; their level lives in the track sheet),
  ID Translator and anatomy curations (follow each gene set), content pages. A new kind is one
  provider function plus one line.
- **Columns:** kind, item, who sees it in plain words, why ("set here", "follows gene set x"),
  Edit. Filters: text, kind, organism, "only restricted".
- **Editing:** pages and analyses through one shared dialog (`admin/pages/_access_rule_dialog.php`
  + `js/modules/access-rule-dialog.js`), also used by Manage Pages ("Visible to" column + filter)
  and the page editor. Data-set rows link to Manage Groups / Manage Users. An analysis is saved
  only for a key the overview lists.
- An unreadable `access_rules.json` or users file is reported on the page, and every rule then
  reads "Admins only", as the site itself behaves.

## Tests

`tests/smoke_tests.php` covers each layer for PUBLIC, COLLABORATOR with and without the data
set, IP_IN_RANGE and ADMIN; private pages through each reader; narrowest-wins for analyses;
crosswalk filtering; BLAST-only genomes; and 404 identical for private and missing.
