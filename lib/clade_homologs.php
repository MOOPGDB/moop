<?php
/**
 * Clade comparative genomics (OrthoFinder runs over MOOP gene sets) for the gene page's
 * "Orthologs in related species" and "Gene family in related species" cards. One read-only file per clade, shipped by compute:
 *
 *     organisms/.clades/<clade>/homologs.sqlite      format clade_homologs/1 or /2
 *
 * /2 adds sequence evidence to every ortholog pair (DIAMOND: support, evalue, bitscore, pident,
 * cov_a, cov_b) and the rule behind it in meta. A /1 file reads as before, with no evidence.
 *
 * Format, and the words the page must use: docs/CLADE_HOMOLOGS_FORMAT.md. In short: the card shows
 * "Orthologs in <clade>" (OrthoFinder pairwise, typed 1:1 / 1:many / many:1 / many:many) and
 * "Gene family in <clade>" (the rest of the N0 HOG, paralogs included) -- never plain "homologs",
 * which on a gene page means the similarity annotations.
 *
 * ACCESS: a gene is listed, or counted, only if the visitor may see ITS OWN gene set
 * (moop_dataset_visible). A clade mixes many gene sets; any of them can be private.
 */

const MOOP_CLADE_FORMATS = ['clade_homologs/1', 'clade_homologs/2'];

/** support values that count as a sequence-supported ortholog; the others (weak, no_hit) do not. */
const MOOP_CLADE_SUPPORTED = ['reciprocal_best', 'co_ortholog'];

/**
 * Is this ortholog backed by sequence? A /2 pair: its support is reciprocal_best or co_ortholog.
 * A /1 pair has no evidence and counts as supported -- the card shows it exactly as before.
 */
function moop_clade_supported(array $ortholog): bool {
    return !isset($ortholog['support']) || in_array($ortholog['support'], MOOP_CLADE_SUPPORTED, true);
}

function moop_clades_dir(): string {
    return rtrim(ConfigManager::getInstance()->getPath('organism_data'), '/') . '/.clades';
}

/** Every valid clade file: [clade => PDO]. A file without the expected format is skipped (and logged). */
function moop_clades_open(): array {
    // Memo per folder, not per process: a cached answer for one organism_data must never be handed
    // out for another (the smoke tests switch it; a once-only memo leaked an empty list between them).
    static $memo = [];
    $dir = moop_clades_dir();
    if (isset($memo[$dir])) return $memo[$dir];
    $open = [];
    foreach (glob($dir . '/*/homologs.sqlite') ?: [] as $f) {
        $clade = basename(dirname($f));
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $clade)) continue;
        try {
            $db = new PDO('sqlite:' . $f, null, null, [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
            $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $fmt = $db->query("SELECT value FROM meta WHERE key = 'format'")->fetchColumn();
            if (!in_array($fmt, MOOP_CLADE_FORMATS, true)) { error_log("MOOP: $f is not a known clade format ($fmt) -- skipped"); continue; }
            $open[$clade] = $db;
        } catch (Throwable $e) {
            error_log("MOOP: cannot open $f: " . $e->getMessage());
        }
    }
    return $memo[$dir] = $open;
}

/**
 * The card's data for one gene: one entry per (clade, reference gene) it reaches.
 *   ['clade', 'label', 'method', 'version', 'gene_sets', 'orthogroup', 'family' (N0 HOG id), 'outgroups', 'family_total', 'self_gene',
 *    'via' => null | ['gene', 'gene_set']     (this page's gene set is not the clade's: matched through the crosswalk)
 *    'organisms' => [organism => ['assembly', 'gene_set', 'self', 'orthologs' => [['gene','kind', + evidence],..], 'family' => [gene,..]]],
 *    'evidence'  => null (a /1 file) | ['rule', 'tool', 'version', 'evalue', 'min_cov']
 *   An ortholog from a /2 file also has 'support' (reciprocal_best|co_ortholog|weak|no_hit), 'evalue',
 *   'bitscore', 'pident', 'cov_self', 'cov_other' (coverage of this gene's / the ortholog's protein).
 *    'aliases'   => [organism => [gene => [['gene_set','assembly','gene'], ...]]]]   (its ids in other gene sets)
 *
 * Orthology is computed on ONE gene set per species (the clade's member gene sets). Every other gene
 * set of a species reaches it through that organism's crosswalk (RosettaStone, lib/crosswalk.php) --
 * the same mapping the images and anatomy search use; nothing extra in the clade file.
 * $page_ids: the page's own ids to look up in the crosswalk (the gene and its transcripts).
 * Only genes whose own gene set the visitor may see are listed or counted.
 */
function moop_clade_homologs_for_gene(string $organism, string $gene_set, string $gene, array $page_ids = []): array {
    require_once __DIR__ . '/crosswalk.php';
    $out = [];
    foreach (moop_clades_open() as $clade => $db) {
        $member_gs = $db->prepare('SELECT gene_set FROM member WHERE organism = ?');
        $member_gs->execute([$organism]);
        $ref_set = (string) $member_gs->fetchColumn();
        if ($ref_set === '') continue;                       // this organism is not in the clade
        if ($ref_set === $gene_set) {
            foreach (moop_clade_homologs_in($db, $clade, $organism, $gene, null) as $e) $out[] = $e;
            continue;
        }
        // Another gene set of this species: its reference gene(s) through the crosswalk hub that IS the
        // clade's gene set. No hub, or no match: no card (better than a guess).
        $refs = [];
        foreach (moop_crosswalk_genes($organism, array_merge([$gene], $page_ids)) as $rows) {
            foreach ($rows as $r) if ($r['hub'] === $ref_set) $refs[$r['ref_id']] = true;
        }
        $bridged = [];
        foreach (array_keys($refs) as $ref) {
            foreach (moop_clade_homologs_in($db, $clade, $organism, (string) $ref, ['gene' => (string) $ref, 'gene_set' => $ref_set]) as $e) $bridged[] = $e;
        }
        foreach (moop_clade_merge_bridged($bridged) as $e) $out[] = $e;
    }
    foreach ($out as &$e) $e['aliases'] = moop_clade_aliases($e);
    unset($e);
    usort($out, fn($a, $b) => strcmp($a['label'], $b['label']));
    return $out;
}

/**
 * One page gene that reaches SEVERAL genes of the clade's gene set (Ensembl's one gene where RefSeq has
 * two: Danio ENSDARG00000008835 -> a2m3h 793035 + a2m3g 100136837) drew one identical-looking block per
 * gene. Entries with the same orthologs (same genes, kind and support label in every species) and the
 * same family become ONE block naming all of them (Sofia, 2026-12-11). Each pair keeps its own
 * evidence numbers ('ev_by' on an ortholog: gene -> evidence) and the original entries stay in
 * 'merged' for the download, whose rows are per pair. Different orthologs: separate blocks, since
 * then the difference is real.
 */
function moop_clade_merge_bridged(array $entries): array {
    if (count($entries) < 2) return $entries;
    $sig = function (array $e): string {
        $o = [];
        foreach ($e['organisms'] as $org => $x) {
            $o[$org] = array_map(fn($g) => [$g['gene'], $g['kind'], $g['support'] ?? ''], $x['orthologs']);
        }
        ksort($o);
        return $e['family'] . "\0" . json_encode($o);
    };
    $groups = [];
    foreach ($entries as $e) $groups[$sig($e)][] = $e;
    $out = [];
    foreach ($groups as $list) {
        if (count($list) === 1) { $out[] = $list[0]; continue; }
        $m = $list[0];
        $genes = array_column($list, 'self_gene');
        $m['via'] = ['gene' => $genes[0], 'genes' => $genes, 'gene_set' => $m['via']['gene_set']];
        $m['merged'] = $list;
        foreach ($m['organisms'] as $org => &$x) {
            foreach ($x['orthologs'] as $i => &$g) {
                if (!isset($g['support'])) continue;
                foreach ($list as $e) {
                    $h = $e['organisms'][$org]['orthologs'][$i];
                    $g['ev_by'][$e['self_gene']] = array_intersect_key($h, array_flip(['support', 'evalue', 'bitscore', 'pident', 'cov_self', 'cov_other']));
                }
            }
            unset($g);
            // The family: every entry's, less the genes this block is about (each listed the other).
            $fam = [];
            foreach ($list as $e) foreach ($e['organisms'][$org]['family'] ?? [] as $f) if (!in_array($f, $genes, true)) $fam[$f] = true;
            $x['family'] = array_keys($fam);
            sort($x['family']);
        }
        unset($x);
        $out[] = $m;
    }
    return $out;
}

/**
 * One clade file's entry for one gene OF ITS MEMBER GENE SET (see moop_clade_homologs_for_gene).
 * Separate so it can be tested on a file. $via: set when the page reached this gene through the crosswalk.
 */
function moop_clade_homologs_in(PDO $db, string $clade, string $organism, string $gene, ?array $via): array {
    $members = [];   // organism/gene_set -> assembly
    foreach ($db->query('SELECT organism, assembly, gene_set FROM member') as $m) $members[$m['organism'] . '/' . $m['gene_set']] = $m['assembly'];
    $visible = function (string $org, string $gs) use ($members, $clade): bool {
        $asm = $members["$org/$gs"] ?? null;
        return $asm !== null && moop_dataset_visible($org, $asm, $gs, "clade:$clade");
    };
    $st = $db->prepare('SELECT g.id, g.orthogroup, g.gene, g.gene_set FROM gene g JOIN member m ON m.organism = g.organism AND m.gene_set = g.gene_set
                        WHERE g.gene_lc = ? AND g.organism = ?');
    $st->execute([strtolower($gene), $organism]);
    $me = $st->fetch(PDO::FETCH_ASSOC);
    if (!$me || !$visible($organism, $me['gene_set'])) return [];

    $orgs = [];
    $slot = function (string $org, string $gs) use (&$orgs, $members, $organism) {
        if (!isset($orgs[$org])) $orgs[$org] = ['assembly' => $members["$org/$gs"] ?? '', 'gene_set' => $gs,
                                                'self' => $org === $organism, 'orthologs' => [], 'family' => []];
    };
    $meta = $db->query('SELECT key, value FROM meta')->fetchAll(PDO::FETCH_KEY_PAIR);
    $v2   = ($meta['format'] ?? '') === 'clade_homologs/2';
    // Orthologs: pairwise, stored both ways, so one indexed read from this gene's side. In a /2 file
    // gene_a is this gene, so cov_a is this gene's protein and cov_b the ortholog's.
    $ev = $v2 ? ', p.support, p.evalue, p.bitscore, p.pident, p.cov_a, p.cov_b' : '';
    $st = $db->prepare("SELECT g.organism, g.gene_set, g.gene, p.kind$ev FROM pair p JOIN gene g ON g.id = p.gene_b
                        WHERE p.gene_a = ? ORDER BY (p.kind = '1:1') DESC, g.gene");
    $st->execute([$me['id']]);
    $listed = [];
    foreach ($st as $r) {
        if (!$visible($r['organism'], $r['gene_set'])) continue;
        $slot($r['organism'], $r['gene_set']);
        $o = ['gene' => $r['gene'], 'kind' => $r['kind']];
        if ($v2) $o += ['support' => (string) $r['support'], 'evalue' => $r['evalue'], 'bitscore' => $r['bitscore'],
                        'pident' => $r['pident'], 'cov_self' => $r['cov_a'], 'cov_other' => $r['cov_b']];
        $orgs[$r['organism']]['orthologs'][] = $o;
        $listed[$r['organism'] . "\0" . $r['gene']] = true;
    }
    // Gene family: everything else in this gene's whole-clade HOG (N0), paralogs included.
    $st = $db->prepare("SELECT g.organism, g.gene_set, g.gene FROM hog h0
                        JOIN hog h ON h.hog = h0.hog AND h.node = 'N0' JOIN gene g ON g.id = h.gene_id
                        WHERE h0.gene_id = ? AND h0.node = 'N0' AND g.id != ? ORDER BY g.organism, g.gene");
    $st->execute([$me['id'], $me['id']]);
    // The family's NAME is this N0 HOG, not the orthogroup: with an outgroup in the run (compute,
    // 2026-11-13) one orthogroup spans the outgroup and can hold several N0 HOGs, so the orthogroup
    // would name a bigger group than the one listed. Orthogroup only when the gene has no HOG.
    $hq = $db->prepare("SELECT hog FROM hog WHERE gene_id = ? AND node = 'N0' LIMIT 1");
    $hq->execute([$me['id']]);
    $family_id = (string) ($hq->fetchColumn() ?: $me['orthogroup']);
    $family_total = 0;
    foreach ($st as $r) {
        if (isset($listed[$r['organism'] . "\0" . $r['gene']]) || !$visible($r['organism'], $r['gene_set'])) continue;
        $slot($r['organism'], $r['gene_set']);
        $orgs[$r['organism']]['family'][] = $r['gene'];
        $family_total++;
    }
    if (!$orgs) return [];
    uksort($orgs, fn($a, $b) => [$a !== $organism, $a] <=> [$b !== $organism, $b]);
    return [[
        'clade'        => $clade,
        'label'        => (string) ($meta['label'] ?? $clade),
        'method'       => (string) ($meta['method'] ?? 'OrthoFinder'),
        'version'      => (string) ($meta['method_version'] ?? $meta['orthofinder_version'] ?? ''),
        'gene_sets'    => count($members),
        'orthogroup'   => (string) $me['orthogroup'],
        'family'       => $family_id,
        'outgroups'    => (string) ($meta['outgroups'] ?? ''),
        'via'          => $via,
        'self_gene'    => (string) $me['gene'],
        'self_set'     => (string) $me['gene_set'],
        'self_assembly'=> (string) ($members[$organism . '/' . $me['gene_set']] ?? ''),
        'organism'     => $organism,
        'organisms'    => $orgs,
        'aliases'      => [],
        'family_total' => $family_total,
        'evidence'     => $v2 ? ['rule' => (string) ($meta['evidence_rule'] ?? ''), 'tool' => (string) ($meta['evidence_tool'] ?? 'DIAMOND'),
                                 'version' => (string) ($meta['evidence_version'] ?? ''), 'evalue' => (string) ($meta['evidence_evalue'] ?? ''),
                                 'min_cov' => (string) ($meta['evidence_min_cov'] ?? '')] : null,
    ]];
}

/**
 * Each listed gene's ids in the OTHER gene sets of its species, from that organism's crosswalk:
 * [organism => [gene => [['gene_set', 'assembly', 'gene'], ...]]]. Only crosswalk sources that are
 * gene sets on this site (configured with gene_set + assembly) and visible to the visitor.
 */
function moop_clade_aliases(array $entry): array {
    $want = [];
    foreach ($entry['organisms'] as $org => $o) {
        $want[$org] = ['set' => $o['gene_set'], 'genes' => array_merge(array_column($o['orthologs'], 'gene'), array_slice($o['family'], 0, 200))];
    }
    // The page's own gene too -- its species may have no row (no paralogs), so never infer it from the rows.
    $self_org = $entry['organism'];
    $want[$self_org] = ['set' => $entry['self_set'], 'genes' => array_merge($want[$self_org]['genes'] ?? [], [$entry['self_gene']])];
    // GENES only, once each: primary ids (no alias spellings -- unversioned, protein, gene-id aliases),
    // and a transcript replaced by its gene in that gene set. Danio's Ensembl set is mapped by
    // transcript, so one RefSeq gene listed 3 transcripts as 18 ids (gene, protein, transcript, each
    // with and without version); now its 3 Ensembl genes (Sofia, 2026-12-11).
    $out = [];
    foreach ($want as $org => $w) {
        if ($org === '' || !$w['genes'] || !moop_crosswalk_open($org)) continue;
        $sources = moop_crosswalk_sources()[$org]['sources'] ?? [];
        $hits = [];   // [ref_id, gene_set, assembly, accession]
        foreach (moop_crosswalk_members($org, $w['genes'], false) as $m) {
            if ($m['hub'] !== $w['set']) continue;                          // mapped through this clade's gene set
            $src = $sources[$m['source']] ?? null;
            if (!$src || empty($src['gene_set']) || $src['gene_set'] === $w['set']) continue;   // a gene set on this site, not the same one
            if (!moop_dataset_visible($org, (string) $src['assembly'], (string) $src['gene_set'])) continue;
            $hits[] = [$m['ref_id'], (string) $src['gene_set'], (string) $src['assembly'], $m['accession']];
        }
        $gene_of = moop_clade_gene_of($org, $hits);
        $seen = [];
        foreach ($hits as [$ref, $gs, $asm, $acc]) {
            $gene = $gene_of[$gs . "\t" . $acc] ?? $acc;
            if (isset($seen["$ref\t$gs\t$gene"])) continue;
            $seen["$ref\t$gs\t$gene"] = true;
            $out[$org][$ref][] = ['gene_set' => $gs, 'assembly' => $asm, 'gene' => $gene];
        }
    }
    return $out;
}

/**
 * For crosswalk hits [[ref, gene_set, assembly, accession], ...]: the GENE each transcript belongs to in
 * its own gene set, ["gene_set \t accession" => gene id]. Genes and unknown ids are left out (kept as is).
 */
function moop_clade_gene_of(string $organism, array $hits): array {
    $f = rtrim(ConfigManager::getInstance()->getPath('organism_data'), '/') . '/' . $organism . '/organism.sqlite';
    if (!$hits || !is_file($f)) return [];
    $by_set = [];
    foreach ($hits as [, $gs, , $acc]) $by_set[$gs][$acc] = true;
    $out = [];
    try {
        $db = new PDO('sqlite:' . $f, null, null, [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        foreach ($by_set as $gs => $accs) foreach (array_chunk(array_keys($accs), 400) as $chunk) {
            $st = $db->prepare("SELECT c.feature_uniquename AS acc, p.feature_uniquename AS gene FROM feature c
                                JOIN feature p ON p.feature_id = c.parent_feature_id AND p.feature_type = 'gene'
                                JOIN gene_set s ON s.gene_set_id = c.gene_set_id AND s.gene_set_name = ?
                                WHERE c.feature_uniquename IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $st->execute(array_merge([$gs], $chunk));
            foreach ($st as $r) $out[$gs . "\t" . $r['acc']] = (string) $r['gene'];
        }
    } catch (PDOException $e) {
        return [];   // unreadable database: the ids as the crosswalk has them
    }
    return $out;
}

/**
 * Names and descriptions for the genes the card lists, from each organism's own database:
 * [organism => [gene => ['name' => ..., 'description' => ...]]]. One query per organism.
 * The card names the first 200 family members of each organism; the download ($family_cap null) all.
 */
function moop_clade_gene_labels(array $clades, ?int $family_cap = 200): array {
    $want = [];
    foreach ($clades as $c) foreach ($c['organisms'] as $org => $o) {
        foreach ($o['orthologs'] as $g) $want[$org][$g['gene']] = true;
        foreach (array_slice($o['family'], 0, $family_cap) as $g) $want[$org][$g] = true;
    }
    $out = [];
    foreach ($want as $org => $genes) {
        if ($l = moop_gene_labels($org, array_keys($genes))) $out[$org] = $l;
    }
    return $out;
}

/**
 * Names and descriptions of some genes of one organism, from its own database:
 * [gene => ['name' => ..., 'description' => ...]]; genes it does not have are left out.
 */
function moop_gene_labels(string $organism, array $genes): array {
    $f = rtrim(ConfigManager::getInstance()->getPath('organism_data'), '/') . "/$organism/organism.sqlite";
    if (!$genes || !is_file($f)) return [];
    $out = [];
    try {
        $db = new PDO('sqlite:' . $f, null, null, [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
        foreach (array_chunk(array_values(array_unique(array_map('strval', $genes))), 400) as $chunk) {
            $st = $db->prepare('SELECT feature_uniquename, feature_name, feature_description FROM feature WHERE feature_uniquename IN ('
                               . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $st->execute($chunk);
            foreach ($st as $r) $out[$r['feature_uniquename']] = ['name' => (string) $r['feature_name'], 'description' => (string) $r['feature_description']];
        }
    } catch (Throwable $e) {
        error_log("MOOP: gene labels for $organism: " . $e->getMessage());
    }
    return $out;
}

/**
 * Is $label a real gene symbol / description, rather than an id? Many gene sets name an unnamed
 * gene by its id (LOC107373014, NY_Scal100_v1.14367.1): showing that beside the id says nothing.
 */
function moop_clade_has_symbol(string $label, string $gene): bool {
    $label = trim($label);
    if ($label === '' || strcasecmp($label, $gene) === 0 || stripos($label, $gene) !== false || stripos($gene, $label) !== false) return false;
    return !preg_match('/^(LOC\d+|NY_[A-Za-z0-9_.]+|[A-Za-z]{1,6}[_.]?\d{5,}[0-9._]*)$/', $label);
}

/**
 * A gene page card as a TSV, one row per PAIR: gene1 (this gene, as the clade has it -- the Rosetta
 * Stone match when the page's gene set is not the clade's), then gene2, each fully described, then
 * what the pair is.
 *   $part 'orthologs' -- "Orthologs in related species": its orthologs, with kind and (a /2 file)
 *                        the sequence evidence: support, evalue, bitscore, pident, both coverages.
 *   $part 'family'    -- "Gene family in related species": paralogs and the other family members,
 *                        the WHOLE family (the card names the first 200). No evidence: not pairs.
 * $section is the page's compgen_section (moop_clade_homologs_for_gene() + its gene).
 */
function moop_clade_homologs_tsv(array $section, string $part = 'orthologs'): string {
    $orth  = $part !== 'family';
    $cell  = fn($s) => str_replace(["\t", "\r", "\n"], ' ', (string) $s);
    $cols  = ['organism', 'assembly', 'gene_set', 'id', 'name', 'description'];
    $out   = implode("\t", array_merge(array_map(fn($c) => "gene1_$c", $cols), array_map(fn($c) => "gene2_$c", $cols),
                                     $orth ? ['relationship', 'kind', 'support', 'evalue', 'bitscore', 'pident', 'gene1_coverage', 'gene2_coverage',
                                              'gene_family', 'clade', 'method']
                                           : ['relationship', 'gene_family', 'clade', 'method'])) . "\n";
    // Labels for every listed gene, plus each clade's own gene (gene1 -- not in its organism lists).
    $labels = moop_clade_gene_labels($section['clades'], null);
    foreach ($section['clades'] as $c) $labels[$c['organism']] = ($labels[$c['organism']] ?? []) + moop_gene_labels($c['organism'], $c['via']['genes'] ?? [$c['self_gene']]);
    $describe = function (string $org, string $asm, string $gs, string $gene) use ($labels): array {
        $l    = $labels[$org][$gene] ?? ['name' => '', 'description' => ''];
        $desc = trim(preg_replace('/\s*\[[^\]]*\]\s*$/', '', $l['description']));   // drop the "[ISO|1to1|...]" evidence tag
        if ($desc !== '' && !moop_clade_has_symbol($desc, $gene)) $desc = '';      // only an id, as on the card
        return [$org, $asm, $gs, $gene, moop_clade_has_symbol($l['name'], $gene) ? $l['name'] : '', $desc];
    };
    $clades = [];
    foreach ($section['clades'] as $c) foreach ($c['merged'] ?? [$c] as $one) $clades[] = $one;   // a merged block: its pairs, each with its own evidence
    foreach ($clades as $c) {
        $g1     = $describe($c['organism'], $c['self_assembly'] ?? '', $c['self_set'], $c['self_gene']);
        $method = trim($c['method'] . ' ' . $c['version']);
        foreach ($c['organisms'] as $org => $o) {
            $rows = [];
            // "1:1" -> "1-to-1": Excel reads 1:1 as a time and shows 1:01 (Sofia, 2026-11-12).
            // Evidence (a /2 file): support, evalue, bitscore, pident, coverage of gene1's and gene2's protein.
            $ev = fn(array $g) => isset($g['support']) ? [$g['support'], $g['evalue'], $g['bitscore'], $g['pident'], $g['cov_self'], $g['cov_other']] : ['', '', '', '', '', ''];
            if ($orth && !$o['self']) foreach ($o['orthologs'] as $g) $rows[] = ['ortholog', $g['gene'], [str_replace(':', '-to-', $g['kind'])], $ev($g)];
            if (!$orth) foreach ($o['family'] as $g) $rows[] = [$o['self'] ? 'paralog' : 'family member (not ortholog)', $g, [], []];
            foreach ($rows as [$rel, $gene, $kind, $evidence]) {
                $out .= implode("\t", array_map($cell, array_merge($g1, $describe($org, $o['assembly'], $o['gene_set'], $gene),
                        [$rel], $kind, $evidence, [$c['family'] ?? $c['orthogroup'], $c['label'], $method]))) . "\n";
            }
        }
    }
    return $out;
}

/**
 * A gene's orthologs and gene family in related species, as rows (column => value) -- exactly the
 * rows of the gene page cards' TSV downloads (moop_clade_homologs_tsv()), so every place that
 * hands them out agrees: the gene record (api/v1/gene.php) and the ortholog download
 * (api/v1/orthologs.php). Only genes whose own gene set the visitor may see.
 *
 * @param string[] $gene_ids   the gene to ask for, then fallbacks (an mRNA page asks for its gene);
 *                             the first one in a clade wins, as on the gene page
 * @param string[] $child_ids  the gene's transcript / protein IDs (clades may list those)
 * @return array{orthologs: list<array<string,string>>, family: list<array<string,string>>}
 */
function moop_clade_rows(string $organism, string $gene_set, array $gene_ids, array $child_ids): array {
    $rows = function (string $tsv): array {
        $lines = array_values(array_filter(explode("\n", $tsv), fn($l) => $l !== ''));
        if (count($lines) < 2) return [];
        $head = explode("\t", array_shift($lines));
        return array_map(fn($l) => array_combine($head, array_pad(explode("\t", $l), count($head), '')), $lines);
    };
    if (!moop_clades_open()) return ['orthologs' => [], 'family' => []];
    foreach (array_unique(array_filter(array_map('strval', $gene_ids))) as $g) {
        $cl = moop_clade_homologs_for_gene($organism, $gene_set, $g, $child_ids);
        if (!$cl) continue;
        $sec = ['clades' => $cl, 'labels' => moop_clade_gene_labels($cl), 'gene' => $g, 'page_gene_set' => $gene_set];
        return ['orthologs' => $rows(moop_clade_homologs_tsv($sec, 'orthologs')),
                'family'    => $rows(moop_clade_homologs_tsv($sec, 'family'))];
    }
    return ['orthologs' => [], 'family' => []];
}
