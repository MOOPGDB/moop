<?php
/**
 * FEATURE_FILTER — one track-sheet column that lets several rows show different parts of ONE
 * feature file (GFF / GTF / BED), turned into JBrowse's `jexlFilters` display setting.
 *
 * Why (2026-12-17): rows pointing at the same file all drew the WHOLE file -- MAKER's evidence GFF
 * as "Aligned Proteins", "Aligned Nucleotides", "repeatmasker"... five identical tracks -- and,
 * because the browser track ID was md5(path), they also shared one ID (tick one, all tick).
 * Design first noted 2026-07-13 (moop-notes archive/PAGE_BY_PAGE_AUDIT_PLAN.md §K).
 *
 * Column syntax (plain, for whoever edits the sheet):
 *     source=protein2genome               one value
 *     source=est2genome,blastn            any of these values
 *     gene_biotype!=protein_coding        none of these values
 *     type=gene; cpc2=noncoding           several conditions, ALL must hold (";" between)
 * A field is the GFF column `source` or `type`, or any attribute name (column 9). The filter sees
 * the TOP-LEVEL feature only (a gene, a match), not its children.
 *
 * ⚠️ JBrowse 4.3 adds the "jexl:" prefix itself ("these do not use the jexl prefix" -- its own
 * config schema); a prefixed string would become "jexl:jexl:..." and break. And never emit a display
 * property the deployed build lacks: one unknown key rejects the WHOLE config (2026-07-08..14,
 * `filterFeatureTypes`). `jexlFilters` is in the 4.3.0 build (checked 2026-12-17).
 */

/**
 * @return array{0: list<string>, 1: ?string}  [jexl expressions (all must pass), error or null]
 */
function moop_jbrowse_feature_filter(string $spec): array
{
    $spec = trim($spec);
    if ($spec === '') return [[], null];
    $out = [];
    foreach (explode(';', $spec) as $part) {
        $part = trim($part);
        if ($part === '') continue;
        if (!preg_match('/^([A-Za-z][A-Za-z0-9_.:-]*)\s*(!=|=)\s*(.+)$/', $part, $m)) {
            return [[], "\"$part\" is not field=value or field!=value"];
        }
        // JBrowse reads GFF attribute names in lower case (source and type are lower case anyway).
        $field = strtolower($m[1]);
        $values = array_values(array_filter(array_map('trim', explode(',', $m[3])), 'strlen'));
        if (!$values) return [[], "\"$part\" has no value"];
        $neg = $m[2] === '!=';
        $tests = [];
        foreach ($values as $v) {
            $tests[] = "get(feature,'" . $field . "') " . ($neg ? '!=' : '==') . " '" . addcslashes($v, "\\'") . "'";
        }
        $out[] = count($tests) === 1 ? $tests[0] : '(' . implode($neg ? ' && ' : ' || ', $tests) . ')';
    }
    return [$out, null];
}

/**
 * The LinearBasicDisplay entry for a feature track, with the row's filter when it has one.
 * An invalid filter throws: a track that silently showed the whole file would look right and be wrong.
 */
function moop_jbrowse_feature_display(string $browserTrackId, string $spec): array
{
    [$jexl, $error] = moop_jbrowse_feature_filter($spec);
    if ($error !== null) throw new InvalidArgumentException("FEATURE_FILTER: $error");
    $display = ['type' => 'LinearBasicDisplay', 'displayId' => "{$browserTrackId}-LinearBasicDisplay"];
    if ($jexl) $display['jexlFilters'] = $jexl;
    return $display;
}
