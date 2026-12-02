/**
 * MOOP JavaScript smoke tests — the search-term and highlighting logic.
 *
 * Companion to tests/smoke_tests.php, and deliberately the same shape: plain assertions,
 * no framework, no dependencies, exit 0 = all pass. Run:
 *
 *     node tests/js_smoke_tests.js
 *
 * WHY THESE FUNCTIONS. They are pure, they decide what the user sees on every results
 * page, and they are the ones that have actually been wrong:
 *
 *   - the "is this input usable?" rule was once three different expressions of one idea
 *     living in three files, none of which agreed (see search-terms.js);
 *   - highlighting marked `HD` inside "PHD finger protein 12" for a search of HDAC, on a
 *     row whose annotation column matched HDAC properly — the short wrong mark appears in
 *     an earlier column, so it is the one the user sees first.
 *
 * Everything here runs against the real module files, loaded into a vm context, so a test
 * cannot drift from the shipped source the way a copied fixture would.
 */
'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');

// MOOP_JS_ROOT lets the suite run against a DIFFERENT checkout of the modules — which is
// how you prove the tests can actually fail. Point it at an older revision and the
// highlighting cases must go red; if they stay green the tests are not testing anything.
const ROOT = process.env.MOOP_JS_ROOT || path.resolve(__dirname, '..');
// utilities.js first: it is loaded on every page before the others (includes/layout.php),
// and they use its escapeHtml() / escapeRegExp().
const MODULES = ['js/modules/utilities.js', 'js/modules/search-terms.js', 'js/modules/shared-results-table.js'];

const sandbox = { console };
vm.createContext(sandbox);
for (const rel of MODULES) {
    vm.runInContext(fs.readFileSync(path.join(ROOT, rel), 'utf8'), sandbox, { filename: rel });
}
const {
    moopSearchTerms, moopSearchInputIsUsable, moopHighlightableTerms, moopCleanTypedText,
    moopTermHighlight, highlightSearchTerms, moopRowHighlightText, moopStripNamingTag,
    resultAssemblyLabel, moopT, moopTh, moopTm, moopMatchedInNote, moopRowsToTsv,
} = sandbox;

// ---------------------------------------------------------------------------- harness
let PASS = 0, FAIL = 0;
const FAILURES = [];

// A throw part-way through must be a REPORTED failure with a non-zero exit, not a bare
// stack trace. Without this the suite dies silently mid-run: the summary never prints, and
// a caller that pipes the output (`| tail`) reads the pipe's exit status and calls it a
// pass. That is exactly how a broken suite looks like a green one.
process.on('uncaughtException', (err) => {
    console.log('\n  FAIL  suite aborted: ' + err.message);
    console.log('\n' + '-'.repeat(60));
    console.log('JS smoke tests: ' + PASS + ' passed, ' + (FAIL + 1) + ' failed (aborted early)');
    console.log('SOME JS SMOKE TESTS FAILED');
    process.exit(1);
});
function group(name) { console.log('\n== ' + name + ' =='); }
function ok(cond, label) {
    if (cond) { PASS++; console.log('  PASS  ' + label); }
    else { FAIL++; FAILURES.push(label); console.log('  FAIL  ' + label); }
}
function eq(got, want, label) {
    const same = JSON.stringify(got) === JSON.stringify(want);
    if (!same) console.log('        got  ' + JSON.stringify(got) +
                           '\n        want ' + JSON.stringify(want));
    ok(same, label);
}

/** The visible marks in highlighted HTML, tagged exact (amber) or stem (blue). */
function marks(html) {
    return (html.match(/<strong[^>]*>(.*?)<\/strong>/g) || [])
        .map(m => m.replace(/<[^>]*>/g, '') + (/fff3cd/.test(m) ? '[exact]' : '[stem]'));
}

// ---------------------------------------------------------------------------- terms
group('moopSearchTerms — splitting');
eq(moopSearchTerms('histone deacetylase 1'), ['histone', 'deacetylase', '1'], 'splits on whitespace');
eq(moopSearchTerms('  spaced   out  '), ['spaced', 'out'], 'collapses repeated whitespace');
eq(moopSearchTerms('"zinc finger"'), ['zinc finger'], 'a quoted phrase is ONE term, not two');
eq(moopSearchTerms('""'), [], 'an empty phrase yields no terms');
eq(moopSearchTerms('SMED300007704​  ​'), ['SMED300007704'], 'a zero-width space pasted with an ID is dropped (outside visitor, 2026-12-02)');
eq(moopSearchTerms('﻿wnt1 notum'), ['wnt1', 'notum'], 'byte-order mark dropped; a non-breaking space separates terms');
eq(moopCleanTypedText('so­x2⁠'), 'sox2', 'soft hyphen and word joiner are invisible, so they go');
eq(moopSearchTerms(''), [], 'empty input yields no terms');
eq(moopSearchTerms('--- +++'), [], 'punctuation-only tokens are dropped');
eq(moopSearchTerms('HDAC -'), ['HDAC'], 'keeps real terms, drops punctuation-only ones');

group('moopSearchInputIsUsable — at least one term of 2+ characters');
ok(moopSearchInputIsUsable('F8'), 'F8 (a real gene symbol) is usable');
ok(moopSearchInputIsUsable('AR'), 'AR (androgen receptor) is usable');
ok(!moopSearchInputIsUsable('a'), 'a single letter is refused');
ok(!moopSearchInputIsUsable('1'), 'a single digit is refused');
ok(moopSearchInputIsUsable('histone deacetylase 1'), 'a short term alongside long ones is fine');
ok(!moopSearchInputIsUsable(''), 'empty input is refused');

group('moopHighlightableTerms — same threshold as the gate');
eq(moopHighlightableTerms('histone deacetylase 1'), ['histone', 'deacetylase'],
   'the 1-character term is not highlightable but the others are');
eq(moopHighlightableTerms('F8 clotting'), ['F8', 'clotting'],
   'a 2-character term IS highlightable — if it can be searched it must be markable');

// ---------------------------------------------------------------------------- highlighting
group('moopTermHighlight — exact vs stem vs nothing');
eq(moopTermHighlight('HDAC1 and HDAC2', 'HDAC', false), { text: 'HDAC', exact: true },
   'the literal term is found and marked exact');
eq(moopTermHighlight('protein kinase', 'proteins', false), { text: 'protein', exact: false },
   'a porter stem is reached by trimming from the right');
eq(moopTermHighlight('PHD finger protein 12', 'HDAC', false), null,
   'a mid-word letter run (HD inside PHD) is NOT a stem match');
eq(moopTermHighlight('PHD finger protein 12', 'HDAC', true), null,
   'and is refused outright once the row matched the term exactly elsewhere');
eq(moopTermHighlight('coagulation factor VIII', 'F8', false), null,
   'a term that is genuinely absent from this cell marks nothing');

group('highlightSearchTerms — the reported HDAC row (Bipalium vagum)');
const hdacRow = {
    feature_name: 'Phf12',
    feature_description: 'PHD finger protein 12 OS=Mus musculus OX=10090 GN=Phf12 PE=1 SV=1',
    annotation_description: 'Sin3-type complex: any of a number of conserved histone '
        + 'deacetylase complexes (HDACs) containing at least one class I histone '
        + 'deacetylase (e.g. HDAC1 and HDAC2 in mammals)',
};
const hdacText = moopRowHighlightText(hdacRow);
eq(marks(highlightSearchTerms(hdacRow.feature_description, 'HDAC', hdacText)), [],
   'Description marks nothing — no more HD inside PHD');
eq(marks(highlightSearchTerms(hdacRow.feature_name, 'HDAC', hdacText)), [],
   'Name marks nothing');
eq(marks(highlightSearchTerms(hdacRow.annotation_description, 'HDAC', hdacText)),
   ['HDAC[exact]', 'HDAC[exact]', 'HDAC[exact]'],
   'Annotation Description marks every real HDAC as exact');

group('highlightSearchTerms — stem marking must keep working');
const stemRow = { feature_description: 'protein kinase activity', annotation_description: '' };
eq(marks(highlightSearchTerms(stemRow.feature_description, 'proteins', moopRowHighlightText(stemRow))),
   ['protein[stem]'], 'proteins still marks protein as a stem hit');
const tRow = { feature_description: 'transposon protein', annotation_description: '' };
eq(marks(highlightSearchTerms(tRow.feature_description, 'transposons', moopRowHighlightText(tRow))),
   ['transposon[stem]'], 'transposons still marks transposon');
const exactRow = { feature_description: 'HDAC1 deacetylase', annotation_description: '' };
eq(marks(highlightSearchTerms(exactRow.feature_description, 'HDAC', moopRowHighlightText(exactRow))),
   ['HDAC[exact]'], 'HDAC is still marked inside HDAC1');

group('highlightSearchTerms — edges');
const noneRow = { feature_description: 'PHD finger protein 12', annotation_description: 'zinc finger' };
eq(marks(highlightSearchTerms(noneRow.feature_description, 'HDAC', moopRowHighlightText(noneRow))), [],
   'a row with no HDAC anywhere still refuses to mark HD in PHD');
eq(marks(highlightSearchTerms('a zinc finger domain', '"zinc finger"', '')),
   ['zinc finger[exact]'], 'a quoted phrase is marked as one unit');
eq(highlightSearchTerms('', 'HDAC', ''), '', 'empty text returns empty, not undefined');
eq(highlightSearchTerms('some text', '', ''), 'some text', 'empty keywords leave the text alone');
ok(!/undefined/.test(String(highlightSearchTerms(null, 'HDAC', ''))),
   'null text never renders the string "undefined"');

group('moopStripNamingTag — the naming pipeline\'s evidence tag (shared fixture with PHP)');
const TAGS = JSON.parse(fs.readFileSync(path.join(__dirname, 'fixtures/naming_tags.json'), 'utf8')).cases;
TAGS.forEach(([input, want]) => eq(moopStripNamingTag(input), want, JSON.stringify(input)));
const tagRow = { feature_description: 'HIVEP zinc finger 3 [ISS|rbh|tree+]' };
ok(!moopRowHighlightText(tagRow).includes('tree'), 'the tag is not part of the row\'s highlightable text either');

group('resultAssemblyLabel — a placeholder name is no name (same rule as assembly_label())');
eq(resultAssemblyLabel({ genome_name: 'NA', genome_accession: 'GCF_013753865.1' }), 'GCF_013753865.1', '"NA" → bare accession, no parentheses');
eq(resultAssemblyLabel({ genome_name: 'n/a', genome_accession: 'X1' }), 'X1', 'case-insensitive');
eq(resultAssemblyLabel({ genome_name: 'X1', genome_accession: 'X1' }), 'X1', 'name equal to the accession → bare accession');
eq(resultAssemblyLabel({ genome_name: 'Nvec200', genome_accession: 'GCA_033964005.1' }), 'Nvec200 (GCA_033964005.1)', 'a real name keeps "Name (Accession)"');

group('moopMatchedInNote — why a simple-view row matched (review N52)');
{
    const ann = (src, acc, desc) => ({ annotation_source_name: src, annotation_accession: acc, annotation_description: desc || '' });
    const item = (name, desc, anns) => ({ result: { feature_uniquename: 'XM_1.1', feature_name: name, feature_description: desc }, annotations: anns });
    const go = item('LOC1', 'uncharacterized protein', [ann('InterProScan (InterPro2GO)', 'GO:0005524', 'ATP binding'), ann('EggNOG (EggNOG2GO)', 'GO:0005524', 'ATP binding'), ann('Pfam', 'PF00069', 'Protein kinase domain')]);
    const note = moopMatchedInNote(go, 'GO:0005524');
    ok(note.includes('matched in') && note.includes('InterProScan (InterPro2GO)') && note.includes('GO:0005524') && note.includes('(+1 more)'),
       'an accession search names the first matching annotation and counts the others (not the Pfam row that did not match)');
    ok(note.includes('class="moop-matched-more" data-feature="XM_1.1"') && note.includes('title="Show all 2 matches for XM_1.1"'),
       '"(+N more)" is a link to that feature\'s matches, saying how many');
    ok(!moopMatchedInNote(item('LOC3', 'unknown', [ann('Pfam', '', 'cox2')]), 'cox2').includes('<a '),
       'a single match has nothing more to open: no link');
    eq(moopMatchedInNote(item('LOC2', 'serine/threonine kinase', [ann('Pfam', 'PF00069', 'Protein kinase domain')]), 'kinase'), '',
       'the term is in the description already: no note (a name search looks as it did)');
    eq(moopMatchedInNote(item('LOC2', 'protein kinase', [ann('Pfam', 'PF00069', 'kinases')]), 'kinases'), '',
       'a stem the description already shows (kinases ~ kinase): no note');
    eq(moopMatchedInNote(item('NV2g1', '', [ann('Pfam', 'PF00069', 'x')]), 'NV2g1'), '', 'an ID search: the ID column explains it');
    ok(moopMatchedInNote(item('LOC3', 'unknown', [ann('Pfam', '', 'cytochrome c oxidase subunit cox2')]), 'cox2') === '<div class="small text-muted moop-matched-in mt-1" data-no-export>matched in <span class="fw-semibold">Pfam</span></div>',
       'matched in an annotation description with no accession: names the source; marked so exports leave it out');
    ok(moopMatchedInNote(item('LOC4', 'x', [ann('<b>evil</b>', '<i>', 'cox2')]), 'cox2').includes('&lt;b&gt;evil&lt;/b&gt;'),
       'source and accession are escaped (the endpoint sends them raw)');
    eq(moopMatchedInNote({ result: {}, annotations: [] }, 'cox2'), '', 'no annotations: no note');
    eq(moopMatchedInNote(go, ''), '', 'no search words: no note');
}

group('moopT — interface text in the browser (the JS side of t(), CLAUDE.md 7b)');
eq(moopT('No matches found'), 'No matches found', 'no catalog (a one-language site): the English, unchanged');
eq(moopT('Showing %d of %d hits', 3, 10), 'Showing 3 of 10 hits', 'placeholders are filled in order');
eq(moopT('100%% done', 1), '100% done', '%% is a percent sign when there are arguments');
eq(moopT('100%'), '100%', 'and left alone when there are none');
eq(moopTh('Say "%s"', '<b>'), 'Say &quot;&lt;b&gt;&quot;', 'moopTh escapes the sentence and its arguments');
eq(moopTm('Looking up %s…', '<strong>x</strong>'), 'Looking up <strong>x</strong>…', 'moopTm inserts the caller\'s markup as given');
sandbox.MOOP_I18N = { 'No matches found': 'Sin resultados', 'Showing %d of %d hits': 'Mostrando %2$d: %1$d', 'Empty': '' };
eq(moopT('No matches found'), 'Sin resultados', 'with a catalog: the translation');
eq(moopT('Showing %d of %d hits', 3, 10), 'Mostrando 10: 3', 'a translation may reorder with %1$d / %2$d');
eq(moopT('Empty'), 'Empty', 'an empty translation shows the English, never a blank');
sandbox.MOOP_I18N = { 'Bold': '<b>bad</b>' };
eq(moopTh('Bold'), '&lt;b&gt;bad&lt;/b&gt;', 'a translation never carries markup into moopTh');
eq(moopTm('Bold'), '&lt;b&gt;bad&lt;/b&gt;', '... nor into moopTm');
sandbox.MOOP_I18N_GAPS = true;
eq(moopT('Untranslated'), '\u27E6Untranslated\u27E7', 'show gaps (admin only): untranslated text is bracketed');
delete sandbox.MOOP_I18N; delete sandbox.MOOP_I18N_GAPS;
eq(moopT('No matches found'), 'No matches found', 'catalog removed: English again');

// ---------------------------------------------------------------------------- default columns per site
// Site Configuration -> Search results: which columns show when the table opens (2026-11-06).
{
    const vis = (variant) => {
        const defs = sandbox.resultsColumnDefs(variant);
        const cols = sandbox.resultColumnsFor(variant);
        return Object.fromEntries(cols.map((c, i) => [c.key, defs[i].visible !== false]));
    };
    let v = vis('simple');
    eq([v.species, v.assembly, v.gene_set, v.type, v.name], [false, true, false, false, true], 'no site setting: the shipped defaults');
    sandbox.MOOP_RESULT_COLUMNS = { assembly: false, species: true, feature_id: false, select: false, bogus: true };
    v = vis('simple');
    eq(v.assembly, false, 'a site can hide Assembly by default');
    eq(v.species, true, 'a site can show Species by default');
    eq([v.select, v.feature_id], [true, true], 'Select and Feature ID can never be hidden');
    eq(v.name, true, 'columns the site did not mention keep their default');
    eq(vis('full').ann_source, true, 'the per-annotation view keeps its columns too');
    delete sandbox.MOOP_RESULT_COLUMNS;
    eq(vis('simple').assembly, true, 'setting removed: shipped defaults again');
}

// Summary | Matching text (2026-11-23): where the words were found, what a row is, and row order.
group('Matching text — Found in, row noun, order');
{
    const { moopFoundIn, moopRowNoun, moopRowsInSummaryOrder } = sandbox;
    const row = (desc, annDesc, extra = {}) => Object.assign({ feature_uniquename: 'NV2t1.1', feature_name: '',
        feature_description: desc, annotation_source_name: 'EggNOG', annotation_accession: 'X1', annotation_description: annDesc }, extra);
    eq(moopFoundIn(row('forkhead box protein A2-A [SRC|1to1|nvec]', 'FOXA1: forkhead box protein A1'), '"forkhead box protein A2"'), ['Description'],
       'a quoted phrase must appear as written: FOXA1 is not "forkhead box protein A2" (the 513-row bug)');
    eq(moopFoundIn(row('forkhead box protein A2-A', 'forkhead box protein A2'), '"forkhead box protein A2"'), ['Description', 'Annotation'],
       'both places named when both hold the phrase');
    eq(moopFoundIn(row('unknown', 'Protein kinase domain'), 'kinases'), ['Annotation'], 'one word still finds its stem (kinases -> kinase)');
    eq(moopFoundIn(row('protein kinase', 'ATP binding'), 'kinase ATP'), ['Description', 'Annotation'],
       'words split across places: each place holding one is named');
    eq(moopFoundIn(row('protein kinase', 'protein kinase ATP binding'), 'kinase ATP'), ['Annotation'],
       'several words: the place holding ALL of them wins over one holding some');
    eq(moopFoundIn(row('x', 'y'), 'NV2t1.1'), ['Name'], 'an ID search is found in the name/ID');
    eq(moopFoundIn(row('x', 'y'), ''), [], 'no words: nothing claimed');
    eq(moopRowNoun([{ feature_type: 'mRNA' }, { feature_type: 'mRNA' }]), ['transcript', 'transcripts'], 'mRNA rows are transcripts');
    eq(moopRowNoun([{ feature_type: 'gene' }]), ['gene', 'genes'], 'annotations on the gene: rows are genes, never called transcripts');
    eq(moopRowNoun([{ feature_type: 'mRNA' }, { feature_type: 'gene' }]), ['sequence', 'sequences'], 'mixed: the neutral word');
    const r = (f, n) => ({ feature_uniquename: f, n });
    eq(moopRowsInSummaryOrder([r('A', 1), r('B', 2), r('A', 3), r('C', 4), r('B', 5)]).map(x => x.n), [1, 3, 2, 5, 4],
       'Matching text keeps the Summary order, one block per result, ranking kept inside each');
}

// ---------------------------------------------------------------------------- TSV: browser = API
// The primer pages build their download in the browser (moopRowsToTsv) from rows the server
// embedded as JSON; api/v1/primer_*.php writes the same rows on the server (moop_rows_to_tsv,
// lib/rows_tsv.php). One set of awkward rows through BOTH, compared byte for byte.
group('TSV — browser download = API file');
{
    const { execFileSync } = require('child_process');
    let fx = null;
    try {
        fx = JSON.parse(execFileSync('php', [path.join(__dirname, 'rows_tsv_fixture.php')], { encoding: 'utf8' }));
    } catch (e) {
        ok(false, 'TSV twin: could not run tests/rows_tsv_fixture.php with php (' + e.message.split('\n')[0] + ')');
    }
    if (fx) {
        const js = moopRowsToTsv(JSON.parse(fx.json));
        ok(js === fx.tsv, 'TSV twin: the browser download and the API file are the same bytes');
        if (js !== fx.tsv) {
            const a = js.split('\n'), b = fx.tsv.split('\n');
            for (let i = 0; i < Math.max(a.length, b.length); i++) {
                if (a[i] !== b[i]) { console.log('    line ' + (i + 1) + '\n      js : ' + JSON.stringify(a[i]) + '\n      php: ' + JSON.stringify(b[i])); break; }
            }
        }
        ok(moopRowsToTsv([]) === '', 'TSV: no rows is an empty file, not a lone newline');
        eq(js.split('\n')[0].split('\t').length, 18, 'TSV: header from the first row only (a later extra key is dropped)');
    }
}

// ---------------------------------------------------------------------------- report
console.log('\n' + '-'.repeat(60));
console.log('JS smoke tests: ' + PASS + ' passed, ' + FAIL + ' failed');
if (FAIL) {
    console.log('\nFailures:');
    FAILURES.forEach(f => console.log('  - ' + f));
    console.log('SOME JS SMOKE TESTS FAILED');
    process.exit(1);
}
console.log('ALL JS SMOKE TESTS PASSED');
