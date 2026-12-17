<?php
/**
 * Which gene does this ID mean, for this visitor? The ONE answer, shared by the gene page
 * (tools/parent.php) and the gene record (api/v1/gene.php) -- so the access rules and the choice of
 * gene set cannot drift between what a person sees and what an agent downloads. Moved out of
 * tools/parent.php on 2026-11-17, unchanged; the gene page rendered byte-identical before and after.
 *
 * moop_gene_lookup() prints nothing and never exits; the caller turns the status into a page or JSON:
 *
 *   'no_organism'  no such organism, or not one this visitor may open (the SAME answer: a link must
 *                  not reveal that a restricted organism exists)
 *   'no_gene_sets' the organism has no gene set this visitor may open
 *   'not_found'    the ID is not in any gene set the visitor may open (or not in the one named)
 *   'choose'       the ID is in more than one of them, and no assembly / gene_set narrowed it --
 *                  asked about, never guessed ('choices': assembly_label, assembly, gene_set, url)
 *   'ok'           'row' (getFeatureById(): the gene -- the highest ancestor whose type is a page
 *                  type, moop_gene_page_types()),
 *                  'gene_set_ids' (the one gene set), 'accessible_sources', 'ancestor_uniquename'
 *
 * Every status but 'no_organism' also carries 'label' ("Genus species"), for a not-found message.
 */
require_once __DIR__ . '/feature_types.php';   // moop_gene_page_types()

/**
 * @param string $assembly  optional: the genome accession or the assembly's directory name
 * @param string $gene_set  optional: the gene set name
 */
function moop_gene_lookup(string $organism, string $id, string $assembly = '', string $gene_set = ''): array {
    $organism_data = ConfigManager::getInstance()->getPath('organism_data');
    if (!preg_match('/^[A-Za-z0-9_.-]+$/', $organism) || str_contains($organism, '..')) return ['status' => 'no_organism'];
    $info = loadOrganismInfo($organism, $organism_data);
    if (!$info || (!is_public_organism($organism) && !has_access('COLLABORATOR', $organism))
        || !is_file("$organism_data/$organism/organism.sqlite")) {
        return ['status' => 'no_organism'];
    }
    $db    = "$organism_data/$organism/organism.sqlite";
    $label = trim(($info['genus'] ?? '') . ' ' . ($info['species'] ?? '')) ?: str_replace('_', ' ', $organism);

    // The gene sets this visitor may open, for permission-based DB filtering.
    $accessible_sources = flattenSourcesList(getAccessibleGeneSets($organism));
    $gene_set_ids = array_values(array_filter(array_column($accessible_sources, 'gene_set_id')));
    if (!$gene_set_ids) return ['status' => 'no_gene_sets', 'label' => $label];

    // Which gene set. A link may name one (assembly + gene_set: search results, BLAST, the home
    // page ID search); without it, an ID found in more than one gene set the viewer can open is
    // ASKED about, never guessed -- before 2026-10-20 the page silently took whichever row came
    // first and ignored the parameters the links already sent.
    if ($assembly !== '' || $gene_set !== '') {
        $scoped = array_filter($accessible_sources, fn($src) =>
            // the accession, or the assembly's directory name (they differ for a few assemblies)
            ($assembly === '' || in_array($assembly, [$src['genome_accession'] ?? null, $src['assembly'] ?? null], true))
            && ($gene_set === '' || ($src['gene_set'] ?? '') === $gene_set));
        $gene_set_ids = array_values(array_unique(array_filter(array_column($scoped, 'gene_set_id'))));
    }
    $holding = moop_feature_gene_set_ids($id, $db, $gene_set_ids);
    if (!$holding) {
        // Not in any gene set the viewer may open (or not in the one named): the same answer
        // either way, so a link cannot be used to learn what a restricted gene set holds.
        return ['status' => 'not_found', 'label' => $label];
    }
    if (count($holding) > 1) {
        $choices = [];
        foreach ($accessible_sources as $src) {
            if (!in_array((int)($src['gene_set_id'] ?? 0), $holding, true)) continue;
            $accession = $src['genome_accession'] ?? $src['assembly'];
            $choices["$accession/{$src['gene_set']}"] = [
                'assembly_label' => assembly_label($src['genome_name'] ?? '', $accession),
                'assembly'       => $accession,
                'gene_set'       => $src['gene_set'],
                'url'            => moop_url_base() . "/tools/parent.php?organism=" . urlencode($organism)
                                  . '&uniquename=' . urlencode($id)
                                  . '&assembly=' . urlencode($accession) . '&gene_set=' . urlencode($src['gene_set']),
            ];
        }
        return ['status' => 'choose', 'label' => $label, 'choices' => array_values($choices)];
    }
    $gene_set_ids = $holding;   // the one gene set; everything below reads only it

    // The gene: walk up from the ID to the highest ancestor whose type gets a page.
    $parents = moop_gene_page_types();
    $ancestors = getAncestors($id, $db, $gene_set_ids);
    $ancestor_id = '';
    $ancestor_uniquename = '';
    foreach ($ancestors as $ancestor) {
        $ancestor_id         = $ancestor['feature_id'];
        $ancestor_uniquename = $ancestor['feature_uniquename'];
        if (in_array($ancestor['feature_type'], $parents)) break;   // reached a page type
    }

    $row = getFeatureById($ancestor_id, $db, $gene_set_ids);
    if (empty($row)) return ['status' => 'not_found', 'label' => $label];

    return [
        'status'              => 'ok',
        'label'               => $label,
        'row'                 => $row,
        'gene_set_ids'        => $gene_set_ids,
        'accessible_sources'  => $accessible_sources,
        'ancestor_uniquename' => $ancestor_uniquename,
    ];
}

// A gene that is in the genome browser but has no gene page: the non-coding genes (lncRNA, tRNA,
// rRNA...) are in genes.gff and JBrowse only, by design -- ~190k of 2.5M on 2026-11-24. JBrowse's
// "Open gene page" link (moop_jbrowse_gene_page_details()) names organism, assembly and gene set,
// so look the ID up in that gene set's feature_coords.tsv (written from the GFF). Only for a gene
// set this visitor may open, so the message never confirms a hidden gene exists.
// Returns [chr, start, end, browser_url|null] or null.
function moop_gene_browser_only(string $organism, string $assembly, string $gene_set, string $id): ?array {
    if ($organism === '' || $assembly === '' || $gene_set === '' || $id === '') return null;
    require_once __DIR__ . '/jbrowse/config_functions.php';
    require_once __DIR__ . '/feature_coords.php';
    // The access list holds only real names, so this is also the path check.
    if (!moop_jbrowse_can_open_gene_set($organism, $assembly, $gene_set)) return null;
    $dir = ConfigManager::getInstance()->getPath('organism_data') . "/$organism/$assembly/$gene_set";
    $row = moop_feature_coords_find($dir, $id);
    if (!$row) return null;
    $url = moop_tool_on('genome_browser')
        ? moop_url('jbrowse2.php') . '?' . http_build_query([
            'organism' => $organism, 'assembly' => $assembly,
            'loc' => $row['chr'] . ':' . $row['start'] . '-' . $row['end']])
        : null;
    return ['chr' => $row['chr'], 'start' => $row['start'], 'end' => $row['end'], 'browser_url' => $url];
}

/**
 * A search word that found nothing may be a gene of the genome browser with no gene page (a lncRNA, a
 * pseudogene...): look it up in each gene set the visitor may open, as the gene page does for a missing
 * ID (moop_gene_browser_only). Only one ID-like word (no spaces, has a digit), and at most $max gene
 * sets: each miss reads the gene set's whole feature_coords.tsv (~0.2 s for zebrafish's 146 MB), so the
 * search page asks only when few organisms are searched (2026-12-16: a visitor searched six zebrafish
 * IDs on the organism page and got "No results"; five were non-coding genes in our own gene set).
 *
 * @param list<array{assembly:string,gene_set:string}> $pairs  the gene sets searched; [] = all the
 *        visitor may see in this organism
 * @return list<array{assembly:string,gene_set:string,chr:string,start:int,end:int,browser_url:?string}>
 */
function moop_browser_only_hits(string $organism, string $term, array $pairs = [], int $max = 6): array {
    $term = trim(trim($term), '"\'');
    if (strlen($term) < 3 || strlen($term) > 100 || preg_match('/\s/', $term) || !preg_match('/\d/', $term)) return [];
    if (!$pairs) {
        foreach (getAccessibleGeneSets($organism) as $by_org) {
            foreach ($by_org[$organism] ?? [] as $s) {
                if (($s['genome_accession'] ?? '') !== '') $pairs[] = ['assembly' => (string) $s['genome_accession'], 'gene_set' => (string) $s['gene_set']];
            }
        }
    }
    $out = [];
    foreach (array_slice($pairs, 0, $max) as $p) {
        $hit = moop_gene_browser_only($organism, (string) $p['assembly'], (string) $p['gene_set'], $term);
        if ($hit) $out[] = ['assembly' => (string) $p['assembly'], 'gene_set' => (string) $p['gene_set']] + $hit;
    }
    return $out;
}

/**
 * Exact-word lookup in a JBrowse trix (text-search) index: the genome browser's own search index,
 * one per gene set (data/genomes/{org}/{asm}/{gs}/trix/annotations.gff3.gz.ix, 10-21). The .ix is
 * sorted by word; the small .ixx lists every ~64 KB block's first word prefix (fixed width per
 * file) + its byte offset in 10 hex digits. So a word is one seek and a short scan -- ~1 ms -- where
 * moop_feature_coords_find() reads a whole coordinate file (~0.2 s for zebrafish). That is what makes
 * a lookup across EVERY gene set affordable (the navbar ID box, 2026-12-17).
 *
 * @return list<string>  the word's entries, raw (["loc"|"trackId"|"name"|"id"],count)
 */
function moop_trix_find(string $ix_file, string $word): array {
    $word = mb_strtolower($word);
    if ($word === '' || preg_match('/\s/', $word)) return [];
    $ixx = @file($ix_file . 'x', FILE_IGNORE_NEW_LINES);
    if (!$ixx) return [];
    // Start at the last block whose first-word prefix sorts BEFORE the word (compared at the word's
    // length, as @gmod/trix does): the word can only be in that block or the ones after it.
    $start = 0;
    $wl = strlen($word);
    foreach ($ixx as $line) {
        if (strlen($line) <= 10) continue;
        $prefix = rtrim(substr($line, 0, -10));
        if (strcmp(substr($prefix, 0, $wl), $word) < 0) $start = hexdec(substr($line, -10));
        else break;
    }
    if (!($fh = @fopen($ix_file, 'r'))) return [];
    fseek($fh, $start);
    $out = [];
    $read = 0;
    while (($line = fgets($fh)) !== false && $read < 1048576) {   // a block is ~64 KB; 1 MB is a hard stop
        $read += strlen($line);
        $sp = strpos($line, ' ');
        if ($sp === false) continue;
        $cmp = strcmp(substr($line, 0, $sp), $word);
        if ($cmp < 0) continue;
        if ($cmp > 0) break;                                        // sorted: past it
        if (preg_match_all('/\[[^\]]*\],\d+/', substr($line, $sp + 1), $m)) $out = array_merge($out, $m[0]);
    }
    fclose($fh);
    return $out;
}

/**
 * An ID found nowhere in the gene pages may be a gene of the genome browser only (non-coding genes,
 * pseudogenes: moop_gene_browser_only()). Look it up in the genome browser's search index of EVERY
 * gene set this viewer may open -- for the navbar ID box, which searches all organisms at once, so the
 * coordinate-file reader used by the search page (moop_browser_only_hits) would cost seconds.
 * Exact ID only (any of the feature's indexed names, case ignored); one hit per gene set.
 *
 * @return list<array{organism:string,assembly:string,gene_set:string,id:string,chr:string,start:int,end:int,browser_url:?string}>
 */
function moop_browser_only_everywhere(string $term, int $max = 10): array {
    $term = trim(trim($term), '"\'');
    if (strlen($term) < 3 || strlen($term) > 100 || preg_match('/\s/', $term)) return [];
    require_once __DIR__ . '/jbrowse/config_functions.php';
    require_once __DIR__ . '/jbrowse/gene_set_functions.php';
    $browser_on = moop_tool_on('genome_browser');
    $want = mb_strtolower($term);
    $out = [];
    $checked = 0;
    foreach (moop_jbrowse_viewer_gene_sets() as $org => $asms) {
        foreach ($asms as $asm => $sets) {
            foreach (array_keys($sets) as $gs) {
                if ($gs === 'blast_only') continue;
                [$dir] = moop_jbrowse_trix_location($org, (string) $asm, (string) $gs);
                foreach (moop_trix_find("$dir/trix/annotations.gff3.gz.ix", $term) as $entry) {
                    // ["NC_1.1%3A10..20"|"trackId"|"name"|"id"],1 -- fields URL-encoded.
                    $fields = array_map('rawurldecode', explode('"|"', trim(substr($entry, 0, strrpos($entry, ']')), '["')));
                    if (count($fields) < 3) continue;
                    $names = array_map('mb_strtolower', array_slice($fields, 2));
                    if (!in_array($want, $names, true)) continue;          // the word, but not as a whole ID
                    if (!preg_match('/^(.+):(\d+)\.\.(\d+)$/', $fields[0], $m)) continue;
                    // The index holds every gene, coding ones too, and their symbols ("brca2" matched
                    // ~50 bats): a feature whose ID (field 4, the GFF ID = feature_uniquename) has a
                    // gene page is NOT browser-only. Capped: a common symbol must not cost seconds.
                    if (++$checked > 25) return $out;
                    $gff_id = $fields[3] ?? '';
                    if ($gff_id !== '' && (moop_gene_lookup($org, $gff_id, (string) $asm, (string) $gs)['status'] ?? '') === 'ok') break;
                    $out[] = [
                        'organism' => $org, 'assembly' => (string) $asm, 'gene_set' => (string) $gs,
                        'id' => $fields[2], 'chr' => $m[1], 'start' => (int) $m[2], 'end' => (int) $m[3],
                        'browser_url' => $browser_on ? moop_url('jbrowse2.php') . '?' . http_build_query([
                            'organism' => $org, 'assembly' => $asm, 'loc' => "{$m[1]}:{$m[2]}-{$m[3]}"]) : null,
                    ];
                    if (count($out) >= $max) return $out;
                    break;                                                  // one hit per gene set
                }
            }
        }
    }
    return $out;
}
