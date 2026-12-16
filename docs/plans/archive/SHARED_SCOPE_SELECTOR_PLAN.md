# Extract ONE shared organism/gene-set scope selector

## ✅ PHASE 1 DONE 2026-11-16 — Search + Data Exporter share one selector

- `lib/scope_selector.php` — `moop_scope_selector_data()` (tree, names, groups) and
  `moop_scope_context_from_request()` (?organism= [&assembly= &gene_set=], ?group=,
  ?organisms[]= / ?organisms=A,B — names the visitor cannot see are dropped).
- `includes/scope_selector.php` — the card, its help window and the select-all warning.
  Page passes `$scope_opts` (step, title, help intro, "pick at least one" text).
- `js/modules/scope-selector.js` (was scope-selected-panel.js) — `initScopeSelector({context,
  onChange})`. Every selection path ends in one changed() → onChange; pages only react.
- One vocabulary: `#scope-org-list`, `.scope-row`, `.scope-gs-cb`, `#scope-*`. CSS in display.css.

Verified by a behaviour probe run before and after on both pages (row clicks, collapse,
panel ×, four filters + highlight, Details, select-all modal, context URLs): identical, except
the fixes below. Fixed on the way: the Data Exporter ignored ?organism/assembly/gene_set/group
(the gene-set page's MOOPmart link opened empty); Search's "Deselect all" was never translated;
Search's warning read "select all 77 gene sets organisms"; the counts line was glued English.
Dropped: the Data Exporter's organism-names line under the counts (the Selected panel shows them).

(The pop-up "narrow scope" tree, `js/modules/scope-filter.js`, was a fourth selector; replaced
and removed in Phase 4, below.)

## ✅ PHASES 2 + 3 DONE 2026-11-16 — Retrieve Sequences, BLAST, Primer BLAST on single mode

- `$scope_opts['mode'] = 'single'`: the partial renders filter + list + "Selected:" line for the
  page's own card/form; rows are radios named `selected_source` = "org|asm|gs" (what the pages
  already submitted). Options: selected, filter, has_genome (Retrieve flanks), availability
  (Primer BLAST "!" + constraints), help_id.
- JS `initScopeSelector({mode:'single', onChange})`: a click MOVES the one selection; a collapsed
  organism with several gene sets turns on Details instead; organism row stays highlighted in
  simple view.
- `moop_scope_single_state($scope, $fallback, $auto_first)`: submitted choice kept after a run;
  group / organisms list = filter, nothing selected; organism context = filter by its name;
  otherwise the page's choice, else the first gene set in GROUP order (old default kept).
  Primer BLAST passes auto_first=false (it always started empty).
- `moop_scope_selector_data(true)` adds BLAST-only genomes ("genome only") — BLAST only.
- Deleted: includes/source-list.php, js/modules/source-list-manager.js.
- Verified with before/after probes per page (arrivals, picks, constraints, Reset, a real run each):
  identical except fewer rows (no per-group duplicates).

## ✅ PHASE 4 DONE 2026-11-16 — group, multi-organism and organism pages

"Refine selection" (multi mode, `collapsible` + `start_all`) under the search box, closed by
default, summary "Searching all N organisms" (organism page: `summary_unit => gene_set`, opens in
Details, only when the organism has more than one gene set). `moop_scope_restrict()` limits it to
the page's organisms (group: the assemblies the group holds). Its `scope()` / `organisms()` feed
AnnotationSearch (`selectedScope`, `organismsVar`) and the toolbox. Organism cards are browse-only.
Removed: js/modules/scope-filter.js (the pop-up tree), tools/get_organism_hierarchy.php,
js/modules/organism-utils.js, the pop-up code in annotation-search.js.

**One organism selector site-wide now. Nothing left over:** the endpoint is out of the nginx
rate-limit map and moop_monitor_class() (live config re-installed 2026-11-16), and groups.css
lost the "In search" strip rules (cards' computed styles identical).

Deliberately NOT part of this: the Downloads page's file tree (organism → assembly → gene set →
file checkboxes) — a different job, kept as its own component (see "The actual landscape" below).

## ✅ PLAN COMPLETE 2026-11-16 (155ed173, a67b2a2e, e8d3e83f, 57274e7e)
Everything under this line is history.

---

⚠️⚠️ **RE-VERIFIED AGAINST THE LIVE PAGES 2026-08-05, AND THE "WHICH PAGE IS AHEAD"
SECTIONS BELOW ARE STALE. Do not act on them without re-checking.**

They were true on 2026-07-23 and are not now. Measured today by rendering both pages:

| feature | search.php | MOOPmart |
|---|---|---|
| one-row-per-organism collapse | ✅ | ✅ |
| simple/detail toggle | ✅ | ✅ |
| filter force-reveal | ✅ | ✅ |
| gene-set count chip | ✅ | ✅ |
| group colour chips | ✅ | ✅ |
| **Selected panel + × deselect** | ✅ | ✅ **as of `0c758f4`** |
| **`mark.scope-hl` match highlighting** | ✅ | ✅ **as of `14c664c`** |

**As of 2026-08-05 the two selectors are behaviourally IDENTICAL.** What remains is
structural only: two class vocabularies and two copies of the row markup (see below).

So the doc's claim that "MOOPmart now has both behaviours and search.php has neither" and
that the extraction "should take MOOPmart's versions as the reference" is **backwards
today** — search.php caught up on the collapse and the force-reveal, and was the only page
with a Selected panel. The extraction took **search.php** as the reference.

**The generalisable lesson, and it is the same one PAGE_BY_PAGE_AUDIT_PLAN.md keeps
learning: a doc that records which of two copies is ahead goes stale the moment either is
touched, and nothing here notices.** This is the third stale claim found in a notes file in
a single session. Prefer recording WHAT DIFFERS AND HOW TO MEASURE IT over recording which
side currently wins.

## Progress

- [x] **Selected panel — DONE 2026-08-05 (`0c758f4`).** `js/modules/scope-selected-panel.js`
      is the single implementation, used by both pages. Reads everything from the checkboxes
      (never sibling DOM). ⚠️ The trap worth remembering: both pages tick checkboxes
      PROGRAMMATICALLY (row clicks, select-all, the panel's own ×), and assigning `.checked`
      fires no `change` event — so the module exposes `render()` and each page calls it from
      its existing scope-change function. A module relying on its listener alone silently
      fails on the most common interaction.
      Verified by rendering search.php before and after: the HTML diff is EXACTLY the one new
      `<script>` tag.
- [x] **`mark.scope-hl` highlighting → MOOPmart — DONE 2026-08-05 (`14c664c`).**
      `highlightScopeDetail()` now sits beside the panel in the shared module and both pages
      call it; search-display.js's copy is deleted and the CSS moved to `css/display.css`.
      Two things worth remembering: the original-HTML capture had to become LAZY and
      per-element (capturing after a previous highlight snapshots the `<mark>` tags and
      compounds them every keystroke), and MOOPmart's filter has four early-return branches
      where the highlight must be CLEARED, not just set on the match — a stale mark otherwise
      highlights text the current query never matched.
      **The two selectors are now behaviourally identical.** Verified in a browser on both:
      "GCA_0339" → 1 row / 1 mark, "NV2" → 1 row / 1 mark, cleared → 85 rows / 0 marks.
- [x] **Class + markup unification — DONE in Phase 1 (155ed173).** The panel is shared; everything around it is not, so
      the drift can continue. Eight paired names for the same things
      (`.mm-scope-row`/`.scope-gs-full-row`, `.mm-gs-cb`/`.scope-gs-cb`, …), and the row
      markup is duplicated INLINE — 65 lines in moopmart.php, 68 in search.php, neither an
      include. Unify the names, move the rows into one partial (the pattern
      `includes/source-list.php` already proves), and the shared JS needs no
      `checkbox:`/`row:` parameters at all. ~59 `mm-*` + ~43 `scope-*` occurrences; mechanical,
      with a rendered-HTML diff on both pages as the check — that diff is what proved the
      panel extraction safe.

---

Status (2026-07-23, history): recommended, not built. Raised by the user 2026-07-23: "should we break out
the code and use it in both places?" Yes — and the evidence is that a fix just had to be
made twice and one copy was missed.

---

## The duplication, concretely

The same organism → assembly → gene-set selector is implemented **twice**, from the same
`$scope_tree`, with different class prefixes and separate JS:

| | MOOPmart | Annotation Search |
|---|---|---|
| Markup | `tools/pages/moopmart.php` `#mm-scope-list` | `tools/pages/search.php` `#scope-org-list` |
| Row / checkbox | `.mm-scope-row` / `.mm-gs-cb` | `.scope-gs-full-row` / `.scope-gs-cb` |
| Simple/detail | `.mm-scope-detail-hidden` / `.mm-scope-row-detail` | `.scope-detail-hidden` / `.scope-row-detail` |
| JS | `js/modules/moopmart.js` | `js/search-display.js` |
| Select-all warning | `#mm-select-all-modal` | `#select-all-orgs-...` |

The PHP loops are line-for-line siblings. There may be a THIRD variant in
`js/scope-filter.js` (a nested `scope-asm-group` tree) — reconcile or retire it as part
of this.

## Why it must be unified — the proof is already here

They have **drifted**, which is what copies do:

- Search has a **filter force-reveal** (`.scope-detail-forced` + `mark.scope-hl`
  highlight) that shows and highlights a row's hidden detail when the filter matches an
  assembly/gene-set name. MOOPmart has no such thing.
- MOOPmart now has the **one-row-per-organism** simple view (commit 8436956); search
  does not, so search still shows Nematostella twice and still selects only one gene set
  on click — the exact bug just fixed on the other page.

So every scope fix or feature is two edits, and the second is easy to forget (it was).
These are the two most important data-access pages (search + export); inconsistency here
is felt directly.

**Update 2026-07-23:** the drift went BOTH ways and both were patched only on MOOPmart,
which is now the de-facto superset:
- MOOPmart's filter used to search only the simple fields in simple view, so filtering by
  assembly or gene set returned nothing despite the placeholder promising it — search.php
  already searched the full text and force-revealed the matched detail. Brought that to
  MOOPmart (commit after 8436956): full-text match + `.mm-scope-detail-forced`.
- MOOPmart got the one-row-per-organism collapse; search.php still lacks it.
So MOOPmart now has both behaviours and search.php has neither of the two fixes — the
extraction should take MOOPmart's versions as the reference and retire search.php's copy.

## The actual landscape — THREE selector systems, not one (measured 2026-07-23)

Before building anything, the real state of play:

1. **Flat multi-select** — MOOPmart + Annotation Search. Leaf = gene set. These are
   COPIES of each other (`mm-scope-*` vs `scope-*`), and have drifted (§ above).
2. **Flat single-select** — BLAST + Retrieve Sequences. Leaf = gene set (BLAST's is a
   database). This one is ALREADY a shared, parameterised component:
   `includes/source-list.php` + `includes/source-selector-helpers.php` +
   `js/modules/source-list-manager.js` (radios named `selected_source`,
   `.fasta-source-line`, filter, auto-select-first, scroll-into-view, restore-selection).
3. **Nested cascade tree** — Downloads. org-block → asm-block → gene-set block → FILE
   checkboxes, with a checkbox at every level that cascades. Leaf = individual FILE.
   A genuinely different UI paradigm (expandable tree, 4 levels), not a flat list.

**Systems 1 and 2 are the same org→asm→gs hierarchy differing only in selection mode.**
That is the real unification: one flat selector with `mode: single|multi` replaces the
duplicated multi pair AND merges with the mature single component — 4 pages.

**Downloads (3) is a different problem.** A flat list has one row per gene set; Downloads
needs to expand a gene set into its files and select those. That is a tree with cascade,
not a filterable flat list. The user's own question — "how would we subselect other
files?" — is exactly why it does not fit the flat model. Recommendation: leave Downloads'
tree as its own component (it can still share row rendering / the org→asm→gs data), and do
not try to make one widget be flat-single, flat-multi AND nested-file-tree — that is a
component that does three things poorly. Revisit a "file layer" as a deliberate, separate
extension if ever wanted.

## Expanded scope (user, 2026-07-23): one selector for FOUR pages, single OR multi

The user wants the same component everywhere a user picks organisms/gene sets, with a
`mode: 'single' | 'multi'` argument:

| Page | Leaf | Mode | Notes |
|---|---|---|---|
| MOOPmart | gene set | **multi** | reference for collapse + filter |
| Annotation Search | gene set | **multi** | reference for force-reveal + highlight |
| Retrieve Sequences | gene set | **single** | `selected_source` radio; same org→asm→gs tree — clean fit |
| BLAST | **database** | **single** | different leaf (nucl/prot DB, and it depends on the chosen program) — the odd one |

`single` mode is not just "cap at one" — it removes behaviours: no All/None (nothing to
select-all to), no organism-row-selects-all-gene-sets collapse (you must land on one leaf),
and picking one clears the previous (radio semantics). So the component takes `mode` and
branches; the multi path is what MOOPmart/search need, the single path is radio-like.

**BLAST is the hard one** and may not fit v1: its leaf is a BLAST database, not a gene set,
and which databases exist depends on the selected BLAST *program* (blastn/blastp/…), so the
list changes reactively from another control. Treat BLAST as a later evaluation, not part of
the first cut.

### ⚠️ HARD REQUIREMENT to preserve — context pre-filtering (source-list's "special stuff")

The single-select system (BLAST, Retrieve) does context-aware pre-filtering based on where
the user arrived from — `includes/source-selector-helpers.php::prepareSourceSelection()`:

- **?assembly=** → pre-filter to that assembly, auto-select it.
- **?organism=** → pre-filter to that organism, auto-select its first assembly.
- **?group=** (e.g. a bat group) → pre-filter to the group, but do NOT auto-select — let
  the user choose within it (`should_auto_select = false`).
- **?organisms[]=** (multi list) → preserved.

Plus the JS keeps the chosen line selected even after the user clears the filter that
scoped it ("don't lose a selected line if I remove filters"). The multi system (MOOPmart,
Search) does not have this today.

The unified component MUST carry this — arriving from an organism/assembly/group page and
landing pre-filtered + sensibly pre-selected is a real feature, not incidental. It applies
to the multi pages too (Search already receives context params), so folding it in is an
improvement there, not just parity. Build the context → {filter, auto-select} decision into
the shared component from the start.

### Phasing — so the site is never half-converted

1. **Phase 1 — multi.** Build the component with the `mode` arg, implement the multi path,
   convert MOOPmart then Annotation Search, verify each, delete their copies. This is the
   clear duplication and the biggest win. Commit per page.
2. **Phase 2 — single.** Implement the single path, convert Retrieve Sequences (same tree,
   just single-select). Commit.
3. **Phase 3 — evaluate BLAST.** Decide whether the database-leaf + program-dependency fit
   the component or stay bespoke. Do not force it.

Design the API for `single|multi` from the start (Phase 1) so Phases 2–3 don't re-cut it.

## What the shared component looks like

**PHP:** one partial, e.g. `includes/scope_selector.php`, that renders the list from
`$scope_tree` + `$organism_info` + `$assembly_names` + `$organism_groups`. Parameterise
the id prefix (or fix one prefix and namespace both pages to it). It already carries the
representative-row / "N gene sets" logic added on the MOOPmart side — that becomes the
one implementation.

**JS:** one module, e.g. `js/modules/scope-selector.js`, exposing an init that takes the
list element (or prefix) and an onChange callback. Fold in BOTH pages' behaviour:
- simple-view one-row-per-organism selection (from MOOPmart),
- filter with detail force-reveal + highlight (from search),
- the select-all confirmation warning (both have one; unify the copy),
- the "Details" toggle, the filter, the selected-count summary.

**CSS:** one block (move to a real stylesheet, not the per-page `<style>`).

Callers (moopmart.php, search.php) then include the partial and call the init with their
own onChange — MOOPmart updates its Step 2-4 state, search updates its selected panel.

## Sequencing / risk

This is a real refactor across two of the busiest pages, reconciling features that have
diverged, so it wants its own focused pass with browser verification on **both** pages
(simple + detail, filter, select-all warning, the org-level click, the count) — not a
squeeze at the end of a session. Recommend:

1. Build the PHP partial + JS module, superset of both behaviours.
2. Switch MOOPmart to it; verify everything still works (it is the reference for the
   collapse behaviour).
3. Switch search to it; verify the force-reveal/highlight and its selected panel.
4. Delete the two old copies and any dead `js/scope-filter.js` tree.

## Interim taken 2026-07-23 — search.php brought to parity BEFORE the extraction

The user chose to fix search.php now and extract next session, so the two selectors are
deliberately in sync at the point extraction starts. **They are now behaviourally
identical**, which makes the extraction a de-duplication rather than a reconciliation —
the reconciliation is already done, and that was the risky half.

Applied to `tools/pages/search.php` + `js/search-display.js`:

- one-row-per-organism collapse (`.scope-row-secondary`, `.scope-gs-count`), matching
  `.mm-scope-row-secondary` / `.mm-scope-gs-count`;
- simple-view row click selects **all** of that organism's gene sets;
- filter no longer re-exposes the collapsed secondary rows (the bug the collapse creates
  if the filter just calls `.show()`);
- All/None pair → one `.scope-toggle-all` whose label states its next action, keeping the
  select-all confirmation;
- `#scope-counts` — "N organisms, M assemblies, K gene sets selected", same readout as
  `#mm-scope-counts`.

So the extraction should now take **either** page as the reference; they no longer differ.

### Decisions made here that the component must carry

- **Selection is mandatory. There is no implicit "all".** search.php used to fall back to
  `allOrganisms` when nothing was checked — an unscoped fan-out over 85 databases, i.e.
  the most expensive query the site can issue, run by accident. The user's framing
  (2026-07-23): *"I'd rather them pick what they really want… that might bog down the
  system for everyone. I am providing customizable searches and managing resources."*
  The shared component must not reintroduce an implicit select-all, and the same applies
  to annotation types (MOOP deliberately ships none-selected, not all-selected).
- **Blocking is an inline amber hint, not a modal or an `alert()`** — `.tools-select-hint`,
  as BLAST and Retrieve Sequences use. The message must name the step that is actually
  blocking; search's old modal always said "section ③" even when the real blocker was an
  empty Step 2, which is what made ③ empty in the first place.

### Still to decide during extraction: the "Selected" panel

search.php has a right-hand **Selected** panel (grouped by organism, `×` to remove one,
count badge); MOOPmart has only the counts footer. The user asked (2026-07-23) whether
MOOPmart should get the panel too. **Recommendation: yes, as part of the component, not
as a hand-copy now** — a third copy of scope UI written the day before it is deleted is
exactly the duplication this plan exists to end. Make the panel an option of the shared
component (`showSelectedPanel: true|false`) so a page opts in; the counts line is
unconditional. Height note: the panel is capped at **180px to match the organism list**
beside it, so the card is one rectangle — see `feedback_scope_list_height_deliberate`,
that 180px is a deliberate choice and must not be raised.

## Also pending on these pages (fold into the extraction)

- ~~**All / None → one toggle button**~~ — done on BOTH pages 2026-07-23 (`.mm-toggle-all`,
  `.scope-toggle-all`). The component inherits the single toggle plus the select-all
  warning; do not regress to the pair.

Related: `moop-notes plans/MOOPMART_FEATURE_IDEAS.md (private)`, the group-page toggle (commit 1c65a6c),
`lib/help_ui.php`.
