<?php
/**
 * llms.txt — the agent guide: how an AI assistant (or a script) uses this site's data.
 *
 * Served at {site}/llms.txt (nginx: location = <prefix>/llms.txt -> llms.php; also llm.txt) and
 * written by the llms.txt convention (llmstxt.org): Markdown, an H1, a one-line summary, then
 * sections of links. Every link is complete (moop_public_url()), so the text works pasted anywhere,
 * and follows the site when it moves (public_url, link_prefix).
 *
 * It documents api/v1/ only. Those names are a PROMISE (api/v1/catalog.php): once listed here they
 * never change, so add an endpoint here only when it is meant to stay. The people's version of this
 * page is the help topic 'ai-assistants' (tools/pages/help/ai-assistants.php) -- change both together.
 *
 * Opt-in per site (setting ai_guide, moop_ai_guide()): off -> 404; another site's guide -> 302 there.
 * The same text for every visitor (what a visitor may OPEN is decided by each endpoint), so it is
 * cacheable. Not translated: agents read English, and the API's field names are English anyway.
 */

include_once __DIR__ . '/tools/tool_init.php';

$guide = moop_ai_guide();
if (!$guide) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Not found\n";
    exit;
}
if (!$guide['here']) {
    header('Location: ' . $guide['llms'], true, 302);
    exit;
}

// The key to the evidence tag that ends a pipeline-named description -- the same copy the help topic
// 'gene-names' shows (moop_naming_tag_key(), lib/functions_display.php).
require_once __DIR__ . '/lib/functions_display.php';
$tag_key = moop_naming_tag_key();
$tag_md  = "First code -- the kind of evidence (after the Gene Ontology's evidence codes):\n";
foreach ($tag_key['kinds'] as [$c, $words, $label, $text, $eg]) {
    $tag_md .= "- `$c` ($words) $label. $text Example: `$eg`\n";
}
$tag_md .= "\nAfter it -- how the call was made:\n";
foreach ($tag_key['details'] as [$c, $words, $text]) $tag_md .= "- `$c`" . ($words !== '' ? " ($words)" : '') . " $text\n";
$tag_md .= "\nChecks -- each compares the gene with the human gene it is NAMED after, not with its best match. sim and pthr\n"
         . "appear only on ISO names (sim~ also on ISM); tree and the oma marks can follow any name.\n";
foreach ($tag_key['support'] as [$c, $words, $text]) $tag_md .= "- `$c` ($words) $text\n";
$tag_md .= "\nThe last character of a check: " . implode('; ', array_map(fn($m) => "`$m[0]` $m[1]", $tag_key['marks'])) . ".\n";
$tag_md .= "\nOne name per gene: the evidence of all its isoforms is pooled and the name comes from the isoform whose\n"
         . "evidence won (not always the longest; a curator's chosen isoform if there is one). The gene and every isoform\n"
         . "carry that same name, so do not read an isoform's name as evidence about that isoform alone.\n";
$tag_md .= "\nStrong: ISO with nothing against it. Moderate: ISO with one check against it (sim~, sim-, pthrC, treeC), or\n"
         . "ISS|rbh with no tie. Weak: ISO with two or more against it; any other ISS; any ISM.\n"
         . "SRC is not graded: it is the source's own name (e.g. RefSeq), kept unchecked. Before relying on it, compare it\n"
         . "with the gene's own evidence (domains, PANTHER family, best human hit in the naming field); if they point to a\n"
         . "different gene, say so. In [SRC|1to1|nvec] the 1to1 is to the same gene in another annotation of this species,\n"
         . "NOT a human ortholog.\n";
$tag_md = rtrim($tag_md);

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: public, max-age=3600');

$config = ConfigManager::getInstance();
$title  = $config->getString('siteTitle', 'MOOP');
$api    = fn(string $path) => moop_public_url('api/v1/' . $path);
$page   = fn(string $path) => moop_public_url($path);

// Choosing a BLAST program: the same "when" advice the BLAST page shows under its program menu
// (blast_programs()), so the agent and the person read one text.
require_once __DIR__ . '/lib/blast_functions.php';
$blast_choice = '';
foreach (blast_programs() as $key => $p) {
    $blast_choice .= "- `$key`: {$p['query']} query, {$p['db']} database (" . ($p['db'] === 'Protein' ? '`protein`' : '`transcript`, `cds`, `genome`')
                   . "). {$p['when']}\n";
}

echo <<<TXT
# {$title}

> Genome assemblies, genes, transcripts, proteins and their functional annotations (GO terms,
> protein domains, orthologs in related species, predicted subcellular location, expression) for
> many organisms, with a read-only JSON API for AI assistants and scripts. Without a login, and
> from outside the institute network, you see the public data only.

This guide is for an AI assistant working for a person. Use the JSON API below rather than the web
pages: a gene page is ~0.5 MB of HTML, its record here is a few KB.

Can you use it? You need to open addresses you build yourself (filling in the {organism} and {id}
parts below) -- for example with curl or a short script. A coding agent on the person's computer (such
as Claude Code) can. Many chat apps cannot: they only open addresses already in the conversation. If
that is you, tell the person now, plainly: to work with {$title} they should switch to a coding agent
such as Claude Code; meanwhile they can paste a full address here, or open the gene page, choose
Download, save the gene as Markdown and attach it. Do not guess answers in place of the data.

Rules:

- Plain GET requests, no login, no token. JSON unless a link says otherwise (format=md, format=tsv).
- Start with the catalog: every other call takes `organism`, `assembly` and `gene_set` values from it.
  Never guess them.
- An organism often has several gene sets, and none is marked "newest" or "best". If the person did not
  name one, ask which to use before you start: list the organism's gene sets with what the catalog gives
  for each -- assembly, `kind` (genome or transcripts), number of genes, `percent_of_genes_with` (GO,
  domains, orthologs, KEGG) and BUSCO -- in a short table. Do not pick one from its name or ID. If the
  person wants all of them, answer per gene set.
- A 300 answer means the call needs a choice (an assembly, a gene set, a transcript): its `choices` or
  `transcripts` list the options. Put them to the person and ask; never take the first one yourself.
- 404 means "not found or not public" -- the same answer either way, on purpose. Do not retry it, and do
  not try other names to find out what exists.
- Lists are capped and say so (a total next to the items shown). Report the cap; do not page around it.
- Do not read anything into a gene name's capitals. Names follow their source's convention (human-style
  capitals, or the species' own, e.g. lower case in zebrafish), and capitals may or may not mean the name
  was inferred from a human gene. Two genes can share a name (zebrafish `txn` and `TXN` are two
  co-orthologs of human TXN). Identify genes by ID; the gene record's naming field says where each name
  came from.
- Most descriptions end with an evidence tag in square brackets, `[ISO|1to1|sim+|pthr+]`. Read it before
  you describe a gene: `ISO` is an ortholog, `ISS` (a "-like" name) a homolog that may be a paralog, `ISM`
  only a protein family or domain. Never call an `ISS` or `ISM` gene "the ortholog of" the gene it is
  named after. Key: "The tag at the end of a description", below.
- When you use the data, cite this site and the original sources (InterPro, UniProt, ...). Each record
  gives the source of every annotation.
- These api/v1 links are stable: they will not be renamed or removed.

## Please be polite

This is a research group's server, shared with the people using it in a browser. Use it the way a careful
person would:

- One request at a time. Wait for each answer before sending the next; never send requests in parallel.
- Ask for what the person asked for -- not the whole site. Do not crawl, mirror or harvest.
- Use the list calls: one request with up to 200 IDs, not 200 requests with one ID each.
- For a whole gene set or genome, download its FASTA or GFF file once (links in the catalog) instead of
  asking gene by gene.
- Keep what you fetched; do not ask for the same thing twice in one task.
- Stay well inside the limits: the downloads, sequences and gene-list calls allow about 20 requests a
  minute per address, the other calls about 10 a second. On HTTP 429, stop and wait at least a minute.
- Send a User-Agent that names your tool; a script should include a contact address. A request that
  presents itself as a plain web browser must pass the site's human check first.
- Never try to get around a limit or a login (other addresses, other names, guessing IDs).

## Start here

- [Catalog]({$api('catalog.php')}): every organism, assembly and gene set you may open, with complete links to each page and every download (genome, protein, transcript and CDS FASTA, GFF). Also, to choose a gene set and to know what you can ask: per assembly its `kind` (genome or transcripts); per gene set the number of genes, `percent_of_genes_with` (GO, domains, orthologs, KEGG), BUSCO, `annotation_types` (every type with its gene count) and `expression_experiments` (RNA-seq); per organism `curated_anatomy` (curated "expressed in" records from papers). Read it once per task and keep it.
- [Help for people]({$page('help.php?topic=ai-assistants')}): the same, written for the person using the assistant, with example questions.

## Assemblies

- [Assembly statistics]({$api('assembly.php?organism={organism}')}): for each assembly (or `assembly=` one): kind (genome or assembled transcripts), size, sequences, N50/L50, N90, longest, contig N50, GC and gap share; and per gene set the gene and transcript counts and BUSCO completeness.

## Find genes

- [Keyword search]({$api('search.php?organism={organism}&q={words}')}): genes by name, description or annotation -- "piwi", "heat shock protein", an ID; `"double quotes"` for a phrase. The site's own Search, rolled up to genes, each with up to 3 `matched_in` reasons. `in=names` keeps only name and description matches (fewer, closer). `organism` takes up to 10; with one, `assembly` and `gene_set` narrow it. Capped: if it says it stopped, narrow the search -- do not page around it. `format=tsv`.
- [From human genes]({$api('human_genes.php?organism={organism}&human={TP53},{PIWIL1}')}): the genes here for human genes (HGNC symbols or HGNC:ids, up to 200), with their evidence, strongest first: OMA orthologs, then MOOP's "closest human gene" -- as an ortholog, or as a homolog by similarity only, which the evidence says. Report which. Nothing found is not proof of absence: the gene may be linked to a paralog, or be named by a curator from functional studies with no closest human gene (Smed "p53") -- then try keyword search with the name. `organism` takes up to 20. `format=tsv`.
- [Neighbouring genes]({$api('nearby_genes.php?organism={organism}&id={id}&n=5')}): the genes upstream and downstream of a gene (along ITS strand), `n` per side or every one within `distance` bases. Or the genes in a region the person gives: `assembly`, `gene_set`, `seqname`, `start`, `end` (`flank=` adds bases). MOOP holds no peaks or QTLs -- the person supplies coordinates. Not on transcriptomes. `format=tsv`.

## Expression

- [Genes by RNA-seq expression]({$api('expression_genes.php?organism={organism}&assembly={assembly}&gene_set={gene_set}')}): only for gene sets with `expression_experiments` in the catalog. Without `experiment` and `group` it lists the experiments and their groups (conditions, stages, tissues); with them, the genes detected in that group, highest first, or `sort=specific` for the genes that mark it (ratio to the next-highest group). `group` may be the start of a name ("Stage 6"). `n` up to 2,000. Values are in the experiment's unit (TPM, RPKM ...). One gene's expression is in its gene record.
- [Genes curated in an anatomy term]({$api('anatomy_genes.php?organism={organism}&term={PLANA:0000099}')}): only for organisms with `curated_anatomy`. Genes reported in papers as expressed in the term or any part of it (find the term with ontology_search `o=PLANA`), per reference gene set, most-curated first, with evidence (in situ, single-cell ...), stages and PubMed ids. `ev=` narrows the evidence kind. `format=tsv`.

## Genes

- [Gene record]({$api('gene.php?organism={organism}&id={id}')}): one gene as a record -- location, transcripts and proteins, name and how it was named, annotations (GO, domains, predicted subcellular location, ...), expression calls, orthologs and gene family in related species, other IDs. `id` may be a gene, transcript, CDS or protein ID; the record is always the gene. `format=md` gives Markdown to read or quote. `go_sources=panther,oma` limits GO terms to those sources (eggnog, panther, oma, interpro). HTTP 300 = the ID is in more than one gene set: pick one of the `choices`.
- [Find an ID]({$api('id_search.php?q={id}')}): which organism / assembly / gene set holds an ID (or IDs starting with it).
- [All annotations of a gene]({$api('annotations.php?organism={organism}&uniquename={id}')}): the full table as CSV (the gene record's lists are capped at 100 per type).
- [Translate IDs]({$api('translate.php?organism={organism}&ids={id1},{id2}')}): the same genes under their other IDs (other assemblies, older transcriptomes, array probes). Takes gene or transcript IDs AND other names of them -- database IDs and clone names such as zebrafish `ZDB-GENE-...` or `si:ch211-...` (see "Other IDs and names" below). A gene ID is translated through its transcripts (`via` says which). Up to 500 IDs; `into=` keeps only some sources; `format=tsv`. With `organism` alone: which ID sources exist. Use this FIRST for any ID or name the gene record does not take (it answers 404 for a clone name): each row's `reference_gene` is a gene ID the gene record accepts.
- [Orthologs for a gene list]({$api('orthologs.php?organism={organism}&ids={id1},{id2}')}): orthologs in related species, up to 200 IDs; `family=1` adds the rest of each gene family; `format=tsv`.

## Other IDs and names (the ID translator)

Some organisms have an ID translator (the site calls it the Rosetta Stone): it links the IDs of every
gene set, older transcriptome and array of the organism to one reference gene set. Read a translate
answer this way:

- Each row: the ID as typed (`typed_id`), the source ID it stands for (`from_id`, `from_source`,
  `from_assembly`, `from_gene_set`), and the reference gene it reaches (`reference_gene`,
  `reference_transcripts`, `reference_gene_set`, `description`).
- `typed_id_kind` says what the typed ID was. Empty: a source's own ID. `synonym`: another name for that
  one ID. `group`: a name over several IDs -- a database gene ID or clone name that covers several
  transcripts -- so it returns a row for each; tell the person the name covered several.
- The link to the reference gene is made by aligning each sequence to the genome and finding the gene
  whose coding sequence it overlaps. It is not the other source's own claim that the two are the same
  gene. When the reference gene has a different database ID of its own (for zebrafish, a different
  `ZDB-GENE`) or the gene belongs to a family of near-identical copies, say that the ID reaches this
  gene by position, and that the two sources may name different family members.
- `not_found` lists every ID with no translation. Those the site knows but that are not linked to a
  reference gene are listed again in `not_linked` (also sent as `no_gene`, its older name), with the `reason` (not protein-coding, did not align, aligned where no gene is
  annotated ...) and, when it aligned, where (`aligned_at`). Report that reason. Never call such an ID
  "unknown" or "not a real ID". Only an ID in `not_found` and not in `not_linked` is absent from the data. "Not linked" does not mean
  "not a gene": the ID may be a gene of its own source, just not tied to the reference gene set.
- The gene record's `also_known_as` lists the IDs and names from every source that reach the gene, the
  same way (by position), with their `source`.

## Protein domains and KEGG pathways

- [Annotations for a gene list]({$api('gene_annotations.php?organism={organism}&ids={id1},{id2}&type=domains')}): chosen kinds of annotation for up to 200 genes: `type=domains`, `pathways`, `go`, `protein_features` (DeepLoc's predicted location IN THE CELL, signal peptides, transmembrane helices -- not tissue), `closest_genes` (closest human gene, ortholog or homolog), `orthologs` (OMA / eggNOG, every species -- long), or `all`; comma-separate several. `go_sources=` as for the gene record. `format=tsv` (one row per annotation) or `format=wide` (one row per gene, a column per type: a table to hand the person). The usual recipe: build the list with search, domain, GO, pathway, expression or anatomy calls, then annotate it here.
- [Genes with protein domains]({$api('domain_genes.php?organism={organism}&domains={PF00085}')}): genes carrying any of the domains (Pfam PF..., InterPro IPR..., SMART, CDD, PROSITE; up to 50). `name=thioredoxin` alone does NOT return genes: it lists the domains whose name contains the word, with how many genes each has per gene set -- one word also catches superfamilies and loose relatives (thioredoxin: 58 domains). Pick the accession(s) that mean what the person asked (often the Pfam entry and its InterPro entry), say which you chose, then ask with `domains=`. `match=all` keeps genes with every listed domain. `organism` takes up to 20 names, comma-separated; with one organism, `assembly` and `gene_set` narrow it. At most 2,000 genes per gene set; `format=tsv`.
- [KEGG pathways of a gene set]({$api('pathways.php?organism={organism}&assembly={assembly}&gene_set={gene_set}')}): every pathway with its gene count and KOs; find a pathway's id by name here. Without `gene_set`: every gene set of the organism, counts per gene set.
- [Genes in a KEGG pathway]({$api('pathway_genes.php?organism={organism}&assembly={assembly}&gene_set={gene_set}&pathway={map04142}')}): genes in the pathway(s) or module(s) (`04142`, `ko04142` and `map04142` all work; modules `M00001`). `name=lysosome` alone lists the matching pathways and modules with gene counts, as for domains; then ask with `pathway=`. Same options as domain_genes. KEGG assignments come from eggNOG; `score` above 1 means eggNOG offered several KOs for the gene.

## Sequences

- [Sequences for a list of IDs]({$api('sequences.php?organism={organism}&ids={id1},{id2}:1-60&type=protein')}): FASTA (or `format=json`) for up to 200 IDs; `type=protein`, `transcript`, `cds` or `genomic`. A range `ID:start-end` gives a piece (1-based; amino acids on a protein). A gene gives its transcripts' (or proteins') sequences. `type=genomic` with `upstream=500&downstream=500` adds the flanks (up to 100,000 bp each, read 5'->3' along the gene); `flanks_only=1` gives only the flanks. Not on assemblies of transcripts (the assembly call says `kind`). At most 20 MB per call.
- [Download a file]({$api('download.php?organism={organism}&assembly={assembly}&gene_set={gene_set}&filename=protein.aa.fa')}): a whole FASTA or GFF file. Take these links from the catalog rather than building them.
- [Genome region]({$api('region.php?organism={organism}&assembly={assembly}&seqname={scaffold}&start={start}&end={end}')}): a piece of the genome sequence; `strand=-` for the reverse complement. Gene records give the coordinates.

## BLAST

BLAST runs in the background, in the same queue as the BLAST page: submit, then check back.

- [Submit]({$api('blast.php')}): POST (or GET for a short query) `organism`, `database` (`protein`, `transcript`, `cds` or `genome` -- a wrong one lists what this gene set has), `program` (`blastp`, `blastx`, `blastn`, `megablast`, `blastn-short` for primers and other short DNA, `tblastn`, `tblastx`) and `query` (FASTA). `assembly` and `gene_set` when the organism has more than one (a 300 lists them; for `genome` only the assembly matters). Optional `evalue` (default 1e-3) and `max_hits` (default 50). Put up to 10 sequences (100,000 letters) in ONE job: one run of 5 is about twice as fast as 5 runs. Answers 202 with a `job` id and `check_back_seconds`.
- [Status and result]({$api('blast.php?job={job}')}): `state` is starting, waiting (with `position_in_line`), running, done or failed (with `error`). Poll no more often than `check_back_seconds`. When done: per query the top hits (`top=` up to 50; each with identity, length, E-value, bit score, coordinates, and for gene-set databases the `gene` and its `gene_page`) and `downloads`. `format=md` gives a Markdown table.
- Downloads: `downloads.txt` (the alignments), `downloads.tsv` (one line per hit) and `downloads.xml` -- the very files the BLAST page gives a person, kept 24 hours. Offer these links to the person; do not rewrite them in another format.
- To BLAST a gene from this site against another organism, fetch its sequence with the sequences call (`type=protein`) and submit that FASTA unchanged as `query` -- all its proteins in one job. For orthologs already computed, the orthologs call is faster and says ortholog or only similar; BLAST gives similarity, not orthology.
Which program -- match the query to the database, then the question:

{$blast_choice}- A protein from another species: `blastp` against `protein`. A DNA sequence from another species: `blastx` against `protein` (finds more than `blastn`). Its gene in a genome without gene models: `tblastn` against `genome`. Any DNA under ~30 bases: `blastn-short` -- but for a primer PAIR use the primer check below, which says whether the pair makes one product. A sequence from the same species: `blastn` (or `megablast`, faster, near-identical only).
- A wrong pairing is refused before it runs, with the programs that fit.
- One unfinished job per person or address at a time: a second submit gets 429 with the job to wait for.

## Primers

Both answer at once (no job): Primer Maker designs pairs with Primer3, Primer BLAST says whether a pair amplifies only its target. The same runs as the two pages, so a person checking your answer on the page gets the same primers and the same verdict.

- [Design primers]({$api('primer_maker.php?organism={organism}&gene={id}&primer_type=qpcr')}): from a gene or transcript ID (`organism` + `gene`; a gene with several transcripts answers 300 with them -- ask the person which, isoforms differ in exactly what matters here; `seq_type=cds` for the CDS) or from `sequence` (FASTA, POST for long ones; up to 50 records). `primer_type`: `standard`, `qpcr`, `rtpcr` (a primer spans an exon junction, looked up for a transcript of this site, so it cannot amplify genomic DNA), `sequencing` -- a wrong one lists this site's. Optional `num_return` (default 5), `size_range` (`150-400`), `tail` (a 5' tag: `t4p`, `t7`, or `custom` with `tail_forward` / `tail_reverse`; added after design, so Tm and GC are for the bare primer and `left_tailed` / `right_tailed` are what to order), and the page's design options (`tm_opt`, `gc_min`, ... -- out of range is a 400). Answers `pairs` (names, sequences, Tm, GC, positions, product size and sequence), `failures` (a sequence that gave no pair, with Primer3's reason: say it to the person), and `check_primers`, ready to send to Primer BLAST. `format=md` or `format=tsv` (the page's download).
- [Check primers]({$api('primer_blast.php?organism={organism}&forward={seq}&reverse={seq}')}): `organism`, and `forward` + `reverse` for one pair or `primers` for up to 20 (a table with a header row `name, forward, reverse` -- `check_primers` from the design call). `mode=genome` (default; genomic DNA template) or `mode=cdna` (RT-PCR / qPCR: products on the transcripts, and on the genome too, since genomic DNA left in an RNA prep can amplify). `assembly` / `gene_set` when there is more than one (300). Per pair a `verdict`: `specific`, `nonspecific` (with `reasons`, e.g. which other genes amplify) or `none`, and the products per template with size, place, mismatches, gene and introns spanned. `format=md` or `format=tsv` (the page's download).
- Design, then always check: a designed pair is only as specific as the genome allows. A pair that also amplifies a second copy of the gene is worth telling the person plainly.

## Ontologies and GO

- [Search terms]({$api('ontology_search.php?o=GO&q={text}')}): find ontology terms by name or ID (GO, PLANA, ...; `o=GO,PLANA` for several).
- [Child terms]({$api('ontology_children.php?o=GO&id={GO:0005515}')}): the terms directly below one; `parts=1` adds part-of.
- [Genes with a GO term]({$api('go_term_genes.php?term={GO:0005515}&organism={organism}&assembly={assembly}&gene_set={gene_set}')}): in one gene set; `sub=1` includes more specific terms; `go_sources=` as for the gene record.

## Not in the API -- send the person to the page

- [Search]({$page('tools/search.php')}): the same keyword search, for a person to browse and filter.
- [BLAST]({$page('tools/blast.php')}): the same BLAST for a person, with the alignments drawn.
- [Primer Maker]({$page('tools/primer_maker.php')}) and [Primer BLAST]({$page('tools/primer_blast.php')}): the same primer design and check for a person, with each product drawn in the genome browser.
- [Gene page]({$page('tools/parent.php?organism={organism}&uniquename={id}')}): the gene, for a person to read; the gene record links to it.

## The tag at the end of a description

The site's pages leave the tag out and say it in words; the API keeps it. The same key for a person:
[How genes are named]({$page('help.php?topic=gene-names')}).

{$tag_md}

TXT;
