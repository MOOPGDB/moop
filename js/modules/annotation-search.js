/**
 * Reusable Annotation Search Module
 * Consolidates shared search logic for annotation searches across organisms
 *
 * Usage:
 *   const search = new AnnotationSearch({
 *     formSelector: '#groupSearchForm',
 *     organismsVar: groupOrganisms,
 *     totalVar: totalOrganisms,
 *     hideSections: ['#groupDescription'],
 *     scrollToResults: false,
 *     extraAjaxParams: {group: groupName},
 *     noReadMoreButton: false
 *   });
 *   search.init();
 */

class AnnotationSearch {
    constructor(config) {
        this.config = {
            formSelector: config.formSelector,
            organismsVar: config.organismsVar || [],
            totalVar: config.totalVar || config.organismsVar.length,
            hideSections: config.hideSections || [],
            scrollToResults: config.scrollToResults || false,
            extraAjaxParams: config.extraAjaxParams || {},
            noReadMoreButton: config.noReadMoreButton || false,
            // Kept so existing callers need no change: the scope pop-up it switched off no
            // longer exists (2026-11-16).
            noScopeFilter: config.noScopeFilter || false,
            // No "Searching N organisms. Narrow by ..." line under the box: the page shows what
            // is searched itself (the group page's "Refine selection" bar).
            noOrganismNote: config.noOrganismNote || false,
            // {assemblies, gene_sets} from PHP, or null: what the note counts before anything is narrowed.
            scopeCounts: config.scopeCounts || null,
            // An on-page anchor for "See the gene sets below" (assembly / gene-set pages);
            // without one the note names what is searched and offers no link.
            scopeNoteTarget: config.scopeNoteTarget || null,
            // What the page is scoped to, for the single-gene-set wording. The assembly
            // page said "this organism's only gene set", which is wrong there -- the
            // organism may have several, just not in THIS assembly.
            scopeNoun: config.scopeNoun || 'organism',
            sitePath: config.sitePath || window.sitePath
        };

        this.allResults = [];
        this.zeroResultOrganisms = [];
        this.crosswalkHits = [];
        this.otherHints = [];
        this.currentKeywords = '';
        this.cappedOrganisms = [];
        // null = no filter; [] = gene-only mode; [...] = specific sources
        this.selectedSources = null;
        // selectedScope: {org: {accession: {gene_set: bool}}} or null (= all included)
        this.selectedScope = null;
    }

    init() {
        $(this.config.formSelector).on('submit', (e) => {
            e.preventDefault();
            this.handleSearch();
        });

        this.addFilterButton();
        this.updateOrganismNote();
    }

    /**
     * Add advanced search filter button and clear button to form
     */
    addFilterButton() {
        const form = $(this.config.formSelector);
        if (form.find('.search-controls').length === 0) {
            const submitBtn = form.find('button[type="submit"]');

            // No separate "clear" button for EITHER filter: clearing is reopening the
            // modal and ticking things back on, which is where the user already is. A
            // second icon that appears and disappears next to the first one costs more
            // attention than the action it saves.
            //
            // The scope filter never had one; the source filter did, which made two
            // controls that behave the same look like they behave differently. The
            // filter button already shows a count badge when a filter is applied, so
            // the state is visible without a second icon to explain it.
            // The scope pop-up (sitemap icon) is gone: every page narrows with the shared
            // organism selector instead (js/modules/scope-selector.js, 2026-11-16).
            const scopeBtn = '';

            const buttonGroup = `
                <div class="search-controls d-flex gap-2 align-items-center ms-2">
                    <!-- Annotation source filter button -->
                    <button type="button" class="btn btn-icon btn-advanced-filter"
                            title="Annotation Source Filter"
                            data-bs-toggle="tooltip" data-bs-placement="bottom">
                        <i class="fa fa-sliders-h"></i>
                    </button>

                    ${scopeBtn}
                </div>
            `;

            submitBtn.after(buttonGroup);

            form.find('.btn-advanced-filter').on('click', () => this.showFilterModal());


            const tooltipTriggerList = [].slice.call(form.find('[data-bs-toggle="tooltip"]'));
            tooltipTriggerList.map(tooltipTriggerEl => new bootstrap.Tooltip(tooltipTriggerEl));
        }
    }

    /**
     * Render or update the "Searching across N organisms" note below the search form.
     * Called on init and whenever the organism selection changes.
     */
    updateOrganismNote() {
        if (this.config.noOrganismNote) return;
        const form = $(this.config.formSelector);
        const parent = form.parent();
        let note = parent.find('.search-org-note');
        if (note.length === 0) {
            note = $('<div class="search-org-note text-muted small mt-2"></div>');
            form.after(note);
        }
        // Count organisms the scope filter actually leaves, not the checkbox total --
        // scoping to one gene set announced "across 49 organisms" while querying one.
        const n = this.organismsInScope().length;
        const selected = this.config.totalVar;
        // Names BOTH ways to narrow, because the scope filter is an unlabelled icon that a
        // new user has no reason to open. Kept to one short sentence: this sits under the
        // search box on every results page, so length here is a tax on every search.
        // "gene set" is a live link -- it opens the same modal the icon does, which is the
        // only affordance telling a first-time user that icon exists.
        // The "narrow by organism / gene set" links opened the scope pop-up, which is gone; the
        // pages that show this note narrow with their own on-page selector.
        const narrow = '';
        // On a single-organism page there is no organism list to jump to, so offer only
        // the control that exists.
        const narrowGeneSetOnly = this.config.scopeNoteTarget
            ? moopTm('See the %s below.', `<a href="${this.config.scopeNoteTarget}">${moopTh('gene sets')}</a>`)
            : '';

        if (n > 1) {
            note.html(moopTm('Searching %s organisms.', `<strong>${n}</strong>`) + ' ' + narrow);
        } else if (n === 1 && selected > 1) {
            // Narrowed by the scope filter rather than by the organism list; saying nothing
            // here would read as "the filter did nothing".
            note.html(moopTm('Searching %s organism, narrowed by gene set.', '<strong>1</strong>') + ' ' + narrow);
        } else {
            // ONE organism and one to choose from -- the organism page. This used to print
            // nothing, which left the scope icon as an unlabelled control a first-time user
            // has no reason to open, on the page where narrowing to a gene set is most
            // likely to be what they want. Say what is being searched, and name the way to
            // change it, exactly as the multi-organism case does.
            // Before the scope filter has ever been opened, selectedScope is null and
            // countScopedGeneSets() returns 0/0 -- so fall back to what PHP counted. Without
            // this the note appears only AFTER filtering, which is exactly backwards: it is
            // needed most before, to say what is being searched and that it can be narrowed.
            let { included, total } = this.countScopedGeneSets();
            if (total === 0 && this.config.scopeCounts) {
                total = included = this.config.scopeCounts.gene_sets || 0;
            }
            // Name assemblies only when there is more than one. The page already lists
            // them as chips, so repeating "1 assembly" spends a line to say nothing; more
            // than one is the case where the gene set count needs explaining.
            const asm = (this.config.scopeCounts || {}).assemblies || 0;
            // Whole sentences, with and without the assemblies (a translator cannot reorder a
            // phrase glued onto the end of another).
            const strong = v => `<strong>${v}</strong>`;
            if (total > 1) {
                note.html((included < total
                    ? (asm > 1 ? moopTm('Searching %s of %d gene sets in %d assemblies.', strong(included), total, asm)
                               : moopTm('Searching %s of %d gene sets.', strong(included), total))
                    : (asm > 1 ? moopTm('Searching all %s gene sets in %d assemblies.', strong(total), asm)
                               : moopTm('Searching all %s gene sets.', strong(total)))) + ' ' + narrowGeneSetOnly);
            } else {
                // A single gene set cannot be narrowed, so a "narrow by" link would offer a
                // modal that can do nothing. Name what is searched and stop there.
                note.html(total === 1
                    ? (this.config.scopeNoun === 'assembly' ? moopTh("Searching this assembly's only gene set.")
                                                            : moopTh("Searching this organism's only gene set.")) : '');
            }
        }

    }

    /**
     * Confirm a large cross-organism search before running it.
     *
     * A Bootstrap modal rather than the browser's confirm() — same reason the select-first
     * reminders are inline now: a native dialog is jarring. The modal is built once and
     * reused; the confirm button's handler is rebound each call so it runs the right
     * continuation.
     *
     * @param {number}   n         organism count, shown to the user
     * @param {function} onConfirm run when the user chooses to proceed
     */
    confirmLargeSearch(n, onConfirm) {
        let modalEl = document.getElementById('large-search-modal');
        if (!modalEl) {
            modalEl = document.createElement('div');
            modalEl.className = 'modal fade';
            modalEl.id = 'large-search-modal';
            modalEl.tabIndex = -1;
            modalEl.setAttribute('aria-hidden', 'true');
            modalEl.innerHTML =
                '<div class="modal-dialog modal-dialog-centered"><div class="modal-content">' +
                '<div class="modal-header py-2">' +
                  '<h5 class="modal-title fw-bold"><i class="fa fa-exclamation-triangle text-warning me-2"></i>' + moopTh('Search every organism?') + '</h5>' +
                  '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="' + moopTh('Close') + '"></button>' +
                '</div>' +
                '<div class="modal-body">' +
                  moopTm('You are about to search across %s organisms.', '<strong class="ls-count"></strong>') + ' ' +
                  moopTh('The search runs on every one, so this can take a while. You can narrow the selection first, or go ahead.') +
                '</div>' +
                '<div class="modal-footer py-2">' +
                  '<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">' + moopTh('Narrow it down') + '</button>' +
                  '<button type="button" class="btn btn-warning ls-confirm"></button>' +
                '</div>' +
                '</div></div>';
            document.body.appendChild(modalEl);
        }
        modalEl.querySelector('.ls-count').textContent = n.toLocaleString();
        const confirmBtn = modalEl.querySelector('.ls-confirm');
        confirmBtn.textContent = moopT('Search all %s', n.toLocaleString());
        const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
        // Rebind cleanly so a stale continuation from a previous call cannot fire.
        confirmBtn.onclick = () => { modal.hide(); onConfirm(); };
        modal.show();
    }

    /**
     * Update filter button visual state based on applied filters
     */
    updateFilterButtonState() {
        const form = $(this.config.formSelector);
        const filterBtn = form.find('.btn-advanced-filter');
        const submitBtn = form.find('button[type="submit"]');

        if (this.selectedSources && this.selectedSources.length > 0) {
            filterBtn.removeClass('btn-outline-secondary').addClass('btn-primary');
            filterBtn.html('<i class="fa fa-sliders-h"></i><span class="badge badge-filter">' + this.selectedSources.length + '</span>');
            submitBtn.addClass('btn-success');
        } else {
            filterBtn.removeClass('btn-primary').addClass('btn-outline-secondary');
            filterBtn.html('<i class="fa fa-sliders-h"></i>');
            submitBtn.removeClass('btn-success');
        }
    }

    /**
     * Show advanced search filter modal
     */
    showFilterModal() {
        const organisms = this.config.organismsVar;

        const selectedSourcesObj = {};
        if (this.selectedSources && this.selectedSources.length > 0) {
            this.selectedSources.forEach(source => {
                selectedSourcesObj[source] = true;
            });
        }

        const filter = new AdvancedSearchFilter({
            organisms: organisms,
            sitePath: this.config.sitePath,
            // Assembly page: extraAjaxParams carries its assembly; gene set page: assembly + gene_set.
            assembly: this.config.extraAjaxParams.assembly || '',
            geneSet: this.config.extraAjaxParams.gene_set || '',
            group: this.config.extraAjaxParams.group || '',   // group page
            selectedSources: selectedSourcesObj,
            onApply: (selectedSources) => {
                this.selectedSources = selectedSources;
                this.updateFilterButtonState();
            }
        });

        filter.show();
    }

    // ── Scope (from the page's organism selector, as selectedScope) ─────────────

    /**
     * Gene sets currently in scope, as {included, total}.
     *
     * The badge deliberately reports INCLUDED, not excluded. Counting exclusions is
     * correct arithmetic but answers the wrong question: selecting 1 of 49 gene sets
     * produced a badge reading "48", and unticking a single gene set produced "1",
     * which looks like "1 selected" and means the opposite. Showing included/total
     * is unambiguous in both directions.
     */
    countScopedGeneSets() {
        if (!this.selectedScope) return { included: 0, total: 0 };
        let included = 0, total = 0;
        for (const org in this.selectedScope) {
            for (const accession in this.selectedScope[org]) {
                for (const gs in this.selectedScope[org][accession]) {
                    total++;
                    if (this.selectedScope[org][accession][gs]) included++;
                }
            }
        }
        return { included, total };
    }

    /**
     * The organisms a search will actually query, after the scope filter.
     * getScopePairsForOrganism() returns [] for an organism scoped out entirely, and
     * null when there is no filter at all.
     */
    organismsInScope() {
        return (this.config.organismsVar || []).filter(org => {
            const pairs = this.getScopePairsForOrganism(org);
            return !(pairs !== null && pairs.length === 0);
        });
    }

    /**
     * Returns scope pairs for one organism for the AJAX call.
     * - null  → no scope filter; search everything for that organism
     * - []    → organism is entirely excluded; skip the AJAX call
     * - [...] → search only these (assembly, gene_set) pairs
     */
    getScopePairsForOrganism(organism) {
        if (!this.selectedScope || !(organism in this.selectedScope)) return null;

        const orgScope = this.selectedScope[organism];
        const pairs = [];
        let allSelected = true;

        for (const accession in orgScope) {
            for (const gs in orgScope[accession]) {
                if (orgScope[accession][gs]) {
                    pairs.push({ assembly: accession, gene_set: gs });
                } else {
                    allSelected = false;
                }
            }
        }

        if (allSelected) return null;
        return pairs;
    }

    handleSearch() {
        const keywords = $('#searchKeywords').val().trim();
        this.currentKeywords = keywords;

        // Per-term, not total length -- see js/modules/search-terms.js for the measurements.
        if (!moopSearchInputIsUsable(keywords)) {
            alert(moopSearchInputHint());
            return;
        }

        // "Do you really want every organism?" — a cross-organism search fans out to every
        // selected organism, and cold that is seconds per organism, so a large selection can
        // be genuinely slow. Warn once before running it, and let the user narrow first. The
        // guard keys on totalVar, which is 1 on the single-organism pages, so it only ever
        // fires on the multi pages (groups / multi-organism / taxonomy). Confirmed once per
        // page, so a user who accepts the cost is not nagged on every subsequent search.
        // Count what will really be queried. Scoping down to a single gene set still
        // prompted "search 48 organisms?" while 47 of them were about to be skipped.
        const LARGE_SEARCH = 15;
        const scopedCount = this.organismsInScope().length;
        if (scopedCount >= LARGE_SEARCH && !this._largeSearchConfirmed) {
            this.confirmLargeSearch(scopedCount, () => {
                this._largeSearchConfirmed = true;
                this.handleSearch();
            });
            return;
        }

        const quotedSearch = /^".+"$/.test(keywords);

        let searchExplanation = '';

        if (!quotedSearch) {
            // EVERY term is searched, including short ones. This used to split the terms
            // and announce that anything under three characters had been "ignored" -- it
            // never was, the unsplit string always went to the server, and it should not
            // be: in this domain the short token is usually a gene number and the most
            // specific thing the user typed. "histone deacetylase 1" ranks HDAC1 first;
            // dropping the "1" ranks HDAC8 first. The 3-character minimum applies to the
            // whole query (see the length guard above), not to individual words.
            const terms = keywords.trim().split(/\s+/).filter(t => t.length > 0);
            const boldTerms = terms.map(t => `<strong>${escapeHtml(t)}</strong>`).join(', ');

            if (terms.length > 1) {
                searchExplanation = '<br><small class="text-muted">' + moopTm('Searching with: %s — a record must contain all of them.', boldTerms) + '</small>';
                searchExplanation += '<br><small class="text-muted">' + moopTm('Tip: Use quotes like %s to search for exact phrase instead of individual terms.', '<code>"exact phrase"</code>') + '</small>';
            }
        }

        if ($('#searchResults').is(':hidden')) {
            this.config.hideSections.forEach(selector => {
                $(selector).slideUp();
            });
        }

        this.allResults = [];
        this.zeroResultOrganisms = [];
        this.crosswalkHits = [];
        this.otherHints = [];
        this.warnings = [];
        this.cappedOrganisms = [];
        this.cancelled = false;
        $('#searchResults').show();
        $('#resultsContainer').html('');
        $('#search-cancel-btn').show();

        // Wire progress-area cancel (injected into #searchProgress below)
        $(document).off('click.cancel').on('click.cancel', '#search-cancel-progress-btn', () => this.cancel());

        // Escaped: the words come from the box, which ?q= in a link can fill (tools/pages/search.php).
        let searchInfo = moopTm('Searched for any record containing %s', `<strong>${escapeHtml(keywords)}</strong>`);
        if (this.selectedSources && this.selectedSources.length > 0) {
            searchInfo += ' ' + moopTh('(limited to %s)', this.selectedSources.join(', '));
        }
        if (searchExplanation) {
            searchInfo += searchExplanation;
        }
        $('#searchInfo').html(searchInfo);

        $('#searchProgress').html(`
            <div class="search-progress-bar">
                <div class="search-progress-fill" id="progressFill" style="width: 0%">0%</div>
            </div>
            <div class="d-flex align-items-center justify-content-between mt-1">
                <small class="text-muted" id="progressText">Starting search…</small>
                <button type="button" class="btn btn-sm btn-outline-danger ms-3" id="search-cancel-progress-btn">
                    <i class="fa fa-ban me-1"></i>Cancel
                </button>
            </div>
        `);

        $('#searchBtn').prop('disabled', true).addClass('btn-searching').html('<i class="fa fa-search"></i>');

        this.searchAllOrganisms(keywords, quotedSearch);
    }

    /**
     * Search all organisms in parallel with a concurrency limit of 5.
     */
    searchAllOrganisms(keywords, quotedSearch) {
        // Organisms the scope filter leaves something to search. Everything the user is
        // told -- the confirm prompt, this progress bar, the note under the form -- counts
        // THESE, not the organism checkboxes. Scoping down to one gene set used to still
        // announce "48 organisms" and count 48 steps of progress, 47 of which completed
        // instantly, because the counts read config.totalVar and ignored the scope filter.
        const organisms = this.organismsInScope();
        const total = organisms.length;
        let nextIndex = 0;
        let completed = 0;

        const launchNext = () => {
            if (this.cancelled || nextIndex >= total) return;
            const index = nextIndex++;
            const organism = organisms[index];

            // Non-null with entries, or null for "no filter" — organisms scoped out
            // entirely are already gone, filtered by organismsInScope() above.
            const scopePairs = this.getScopePairsForOrganism(organism);

            const ajaxData = {
                search_keywords: keywords,
                organism: organism,
                quoted: quotedSearch ? '1' : '0',
                ...this.config.extraAjaxParams
            };
            // Few organisms searched: on no results the server may also look the word up in the genome
            // browser's genes (reads whole coordinate files, so not for a search across every organism).
            if (this.organismsInScope().length <= 3) ajaxData.few = '1';
            if (this.selectedSources !== null) {
                if (this.selectedSources.length === 0) {
                    // Explicit "no annotation sources" — search gene fields only
                    ajaxData.no_annotations = '1';
                } else {
                    // A JSON list, not a comma-joined string: real source names contain commas
                    // ("Closest human gene (Ensembl, no HGNC record)"). See
                    // moop_parse_source_names() in lib/functions_validation.php.
                    ajaxData.source_names = JSON.stringify(this.selectedSources);
                }
            }
            if (scopePairs !== null) {
                ajaxData.scope = JSON.stringify(scopePairs);
            }

            $.ajax({
                url: this.config.sitePath + '/tools/annotation_search_ajax.php',
                method: 'GET',
                data: ajaxData,
                dataType: 'json',
                success: (data) => {
                    if (this.cancelled) return;
                    if (data.results && data.results.length > 0) {
                        this.allResults = this.allResults.concat(data.results);
                        this.displayOrganismResults(data);
                    } else {
                        this.zeroResultOrganisms.push({
                            organism: organism,
                            genus: data.genus || '',
                            species: data.species || ''
                        });
                        // An ID the organism's crosswalk maps to a gene (tools/annotation_search_ajax.php).
                        if (data.crosswalk_genes && data.crosswalk_genes.length > 0) {
                            this.crosswalkHits.push({ genus: data.genus || '', species: data.species || '', genes: data.crosswalk_genes });
                        }
                        // A gene of the genome browser with no gene page (non-coding), or an ID the ID
                        // Translator knows but cannot link to a gene -- said instead of a bare "No results".
                        if ((data.browser_only && data.browser_only.length > 0) || data.not_linked) {
                            this.otherHints.push({ genus: data.genus || '', species: data.species || '',
                                                   browserOnly: data.browser_only || [], notLinked: data.not_linked || null });
                        }
                    }
                    // A capped response's warning IS the cap; the one cap message below says
                    // it for every organism at once. Told apart by the flag, not by the text --
                    // matching '2,500' broke the moment search_results_limit changed.
                    if (data.capped) {
                        this.cappedOrganisms.push(data.organism);
                    } else if (data.warning) {
                        this.warnings.push({ organism: data.organism, warning: data.warning });
                    }
                    completed++;
                    const progress = Math.round((completed / total) * 100);
                    $('#progressFill').css('width', progress + '%').text(progress + '%');
                    $('#progressText').html(`Searching... (${completed}/${total} complete)`);
                    if (completed >= total) {
                        this.finishSearch();
                    } else {
                        launchNext();
                    }
                },
                error: () => {
                    if (this.cancelled) return;
                    completed++;
                    const progress = Math.round((completed / total) * 100);
                    $('#progressFill').css('width', progress + '%').text(progress + '%');
                    if (completed >= total) {
                        this.finishSearch();
                    } else {
                        launchNext();
                    }
                }
            });
        };

        const concurrency = Math.min(5, total);
        for (let i = 0; i < concurrency; i++) {
            launchNext();
        }
    }

    displayOrganismResults(data) {
        const organism = data.organism;
        const results = data.results;
        const imageUrl = data.organism_image_path || '';
        const isUniquenameSearch = data.search_type === 'Gene/Transcript ID';

        let tableHtml;
        if (!isUniquenameSearch && results.length > 0) {
            tableHtml = createSimpleResultsTable(organism, results, this.config.sitePath, 'tools/parent.php', imageUrl, this.currentKeywords);
        } else {
            tableHtml = createOrganismResultsTable(organism, results, this.config.sitePath, 'tools/parent.php', imageUrl, this.currentKeywords);
        }

        $('#resultsContainer').append(tableHtml);
        // No table init here: createOrganismResultsTable / createSimpleResultsTable each
        // initialise their own DataTable. A second, dead init used to be queued from here
        // against selectors like '#resultsTable-Organism_name' (hyphen) while the tables are
        // created as '#resultsTable_Organism_name' (underscore), so it never matched anything
        // and was masked by `retrieve: true` on the init.
    }

    cancel() {
        this.cancelled = true;
        $('#search-cancel-btn').hide();
        $('#searchBtn').prop('disabled', false).removeClass('btn-searching').html('<i class="fa fa-search"></i>');
        $('#progressText').html('<span class="text-warning"><i class="fa fa-ban me-1"></i>Search canceled.</span>');
    }

    /**
     * Tell the site a search found nothing (api/search_miss.php), so admins can see what people
     * look for and do not find. Only searches with NO results are ever reported; fire and forget.
     */
    reportMiss() {
        if (this.cancelled || !this.currentKeywords) return;
        try {
            $.post(this.config.sitePath + '/api/search_miss.php', {
                words: this.currentKeywords,
                organisms: this.organismsInScope().length,
                maps_to: this.crosswalkHits.length > 0 ? '1' : '0',
                page: window.location.pathname
            });
        } catch (e) { /* never let reporting break the search page */ }
    }

    finishSearch() {
        $('#search-cancel-btn').hide();
        $('#searchBtn').prop('disabled', false).removeClass('btn-searching').html('<i class="fa fa-search"></i>');

        let capMessageHtml = '';
        if (this.cappedOrganisms.length > 0) {
            const cappedList = this.cappedOrganisms.join(', ');
            // The limit is configurable (search_results_limit), so read it rather than
            // hardcoding -- a message that names the wrong number is worse than none.
            const lim = (window.MOOP_SEARCH_RESULTS_LIMIT || 2500).toLocaleString();
            // Names no control: the six pages that share this narrow in different places
            // (Steps 2 and 3 on Search, a filter icon elsewhere), and "Use Advanced Filter"
            // matched none of them.
            capMessageHtml = `<div class="alert alert-warning mb-3">
                <strong>Showing the first ${lim} matches per organism &mdash; there are more.</strong>
                To see others, add another search word, or search fewer organisms or annotation types.
                More matches than shown: <em>${escapeHtml(cappedList)}</em>
                <br><small>Downloads from this search are capped too, and their filename says so.</small>
            </div>`;
        }

        let warningsHtml = '';
        const otherWarnings = this.warnings;
        if (otherWarnings.length > 0) {
            warningsHtml = '<div class="alert alert-warning mb-3">';
            otherWarnings.forEach((item, idx) => {
                warningsHtml += '<strong>' + item.organism + ':</strong> ' + item.warning;
                if (idx < otherWarnings.length - 1) warningsHtml += '<br>';
            });
            warningsHtml += '</div>';
        }

        // "X was not found, but it maps to gene Y" -- one line per organism whose crosswalk knew the word.
        let crosswalkHtml = '';
        if (this.crosswalkHits.length > 0) {
            // Same shape as the ID box (feature-search.js): a heading per organism, one line per gene
            // with its name (2026-11-30).
            crosswalkHtml = '<div class="alert alert-info mb-3">';
            this.crosswalkHits.forEach((item, idx) => {
                const org = `<em>${escapeHtml((item.genus + ' ' + item.species).trim())}</em>`;
                const rows = item.genes.map(g => `<div class="ms-4"><a href="${escapeHtml(g.url)}"${g.external ? ' target="_blank" rel="noopener"' : ''} class="fw-semibold font-monospace">${escapeHtml(g.id)}</a>`
                    + (g.external ? ' <i class="fa fa-external-link-alt small" aria-hidden="true"></i>' : '')
                    + (g.name ? ` <span class="text-muted ms-2">${escapeHtml(g.name)}</span>` : '') + '</div>').join('');
                crosswalkHtml += `<div${idx > 0 ? ' class="mt-2"' : ''}><i class="fa fa-exchange-alt me-1" aria-hidden="true"></i>`
                    + (item.genes.length === 1 ? moopTm('%1$s is another ID for this gene (%2$s):', `<strong>${escapeHtml(this.currentKeywords || '')}</strong>`, org)
                                               : moopTm('%1$s is another ID for these genes (%2$s):', `<strong>${escapeHtml(this.currentKeywords || '')}</strong>`, org))
                    + rows + '</div>';
            });
            crosswalkHtml += '</div>';
        }

        // Explained misses (2026-12-16): five of six zebrafish IDs a visitor found nothing for were
        // lncRNA / pseudogenes in our own gene set, and one a model NCBI had dropped.
        let hintsHtml = '';
        const term = `<strong>${escapeHtml(this.currentKeywords || '')}</strong>`;
        this.otherHints.forEach((item) => {
            const org = `<em>${escapeHtml((item.genus + ' ' + item.species).trim())}</em>`;
            if (item.browserOnly.length > 0) {
                hintsHtml += '<div class="alert alert-info mb-3"><i class="fa fa-info-circle me-1" aria-hidden="true"></i>'
                    + moopTm('%1$s is a gene of %2$s with no gene page: it is in the genome browser only.', term, org)
                    + ' ' + moopTh('Gene pages are made for protein-coding genes; non-coding genes (such as lncRNA, tRNA and rRNA genes) and pseudogenes are in the genome browser only.')
                    + item.browserOnly.map(b => '<div class="ms-4 mt-1">'
                        + `<span class="text-muted small">${escapeHtml(b.assembly)} / ${escapeHtml(b.gene_set)}: ${escapeHtml(b.chr)}:${Number(b.start).toLocaleString()}&ndash;${Number(b.end).toLocaleString()}</span>`
                        + (b.browser_url ? ` <a class="ms-2" href="${escapeHtml(b.browser_url)}"><i class="fa fa-dna me-1" aria-hidden="true"></i>${moopTh('View in the genome browser')}</a>` : '')
                        + '</div>').join('')
                    + '</div>';
            } else if (item.notLinked) {
                const n = item.notLinked;
                hintsHtml += '<div class="alert alert-info mb-3"><i class="fa fa-exchange-alt me-1" aria-hidden="true"></i>'
                    + moopTm('%1$s is known to the ID Translator for %2$s, but is not linked to a gene on this site.', term, org)
                    + ` ${escapeHtml(n.reason)}<div class="ms-4 mt-1">`
                    + `<a href="${escapeHtml(n.translator)}"><i class="fa fa-language me-1" aria-hidden="true"></i>${moopTh('Open in the ID Translator')}</a>`
                    + (n.browser_url ? ` <a class="ms-3" href="${escapeHtml(n.browser_url)}"><i class="fa fa-map-marker-alt me-1" aria-hidden="true"></i>${moopTh('See where it aligns in the genome browser')}</a>` : '')
                    + '</div></div>';
            }
        });

        if (this.allResults.length === 0) {
            this.reportMiss();
            $('#searchProgress').html(capMessageHtml + warningsHtml + ((crosswalkHtml + hintsHtml)
                || '<div class="alert alert-warning">No results found. Try different search terms.</div>'));
        } else {
            // Count RESULTS (transcripts / genes), as the summary table and its badge do -- the rows
            // are annotations, and 1,075 "matches" for 7 transcripts read as 1,075 hits (2026-11-23).
            const organismFeatures = {};
            this.allResults.forEach(r => {
                (organismFeatures[r.organism] = organismFeatures[r.organism] || new Set()).add(r.feature_uniquename);
            });
            const organismCounts = Object.fromEntries(Object.entries(organismFeatures).map(([o, set]) => [o, set.size]));

            let jumpToHtml = '<div class="alert alert-info mb-3 d-flex justify-content-between align-items-start gap-3">';
            jumpToHtml += '<div>';
            const nA = this.allResults.length.toLocaleString();
            const nF = Object.values(organismCounts).reduce((a, b) => a + b, 0);
            const noun = moopRowNoun(this.allResults);
            const what = nF === 1 ? noun[0] : noun[1];
            jumpToHtml += '<strong>' + (this.allResults.length === 1
                ? moopTh('Found %1$s %2$s, with %3$s annotation:', nF.toLocaleString(), what, nA)
                : moopTh('Found %1$s %2$s, with %3$s annotations:', nF.toLocaleString(), what, nA)) + '</strong> ';

            Object.keys(organismCounts).forEach((org, idx) => {
                const anchorId = 'results-' + org.replace(/[^a-zA-Z0-9]/g, '_');
                const genus = this.allResults.find(r => r.organism === org)?.genus || '';
                const species = this.allResults.find(r => r.organism === org)?.species || '';
                if (idx > 0) jumpToHtml += ' | ';
                jumpToHtml += `<a href="#${anchorId}" class="jump-link"><em>${genus} ${species}</em> <span class="badge bg-secondary">${organismCounts[org]}</span></a>`;
            });

            this.zeroResultOrganisms.forEach((orgInfo) => {
                jumpToHtml += ` | <em>${orgInfo.genus} ${orgInfo.species}</em> <span class="badge bg-secondary">0</span>`;
            });

            jumpToHtml += '</div>';
            jumpToHtml += `<div class="btn-group flex-shrink-0">
                <button class="btn btn-sm btn-outline-success download-all-results" title="${moopTh('Download all annotation results as CSV')}"><i class="fa fa-table"></i> ${moopTh('Table CSV')}</button>
                <button class="btn btn-sm btn-outline-primary download-fasta-results" title="${moopTh('Download FASTA sequences for all features found')}"><i class="fa fa-dna"></i> FASTA</button>
            </div>`;
            jumpToHtml += '</div>';

            $('#searchProgress').html(`
                ${capMessageHtml}
                ${warningsHtml}
                ${crosswalkHtml}
                ${jumpToHtml}
            `);
            $('#searchProgress').find('.download-all-results').on('click', () => this.downloadResults());
            $('#searchProgress').find('.download-fasta-results').on('click', () => this.downloadFasta());
        }

        if (this.config.scrollToResults) {
            $('html, body').animate({ scrollTop: $('#searchResults').offset().top - 100 }, 'smooth');
        }
    }

    /**
     * Download filename, which SAYS SO when the data is capped.
     *
     * A per-organism search stops at the results limit, so an export of a broad search is
     * truncated -- 15 organisms x 2,500 was 37,500 rows that looked like a complete answer.
     * The cap was announced on screen and nowhere in the file, so the moment it left the
     * browser nothing recorded that it was partial, and a file outlives the page that
     * produced it.
     *
     * The marker goes in the FILENAME rather than inside the CSV: a comment line before the
     * header breaks every parser that reads the first row as column names, and a trailing
     * note row reads as data. A filename travels with the file, survives being emailed, and
     * breaks nothing.
     */
    exportFilename(ext) {
        const label = this.currentKeywords.replace(/[^a-zA-Z0-9_\-]/g, '_').replace(/_+/g, '_').replace(/^_|_$/g, '');
        const date = new Date().toISOString().slice(0, 10);
        const capped = (this.cappedOrganisms || []).length > 0
            ? `_CAPPED-${window.MOOP_SEARCH_RESULTS_LIMIT || 'limit'}-per-organism` : '';
        return (label ? `annotation_search_${label}_${date}` : `annotation_search_${date}`) + capped + '.' + ext;
    }

    downloadResults() {
        const decodeHtml = (html) => {
            const txt = document.createElement('textarea');
            txt.innerHTML = html;
            return txt.value;
        };
        const escape = (val) => {
            const s = decodeHtml(String(val ?? ''));
            return (s.includes(',') || s.includes('"') || s.includes('\n'))
                ? '"' + s.replace(/"/g, '""') + '"'
                : s;
        };

        // Assembly and Gene Set sit with the other provenance columns, right after Species,
        // matching where they appear in the results table. Without them a downloaded row
        // cannot say which assembly or gene set it came from — and an organism can carry
        // several of each. resultAssemblyLabel() is shared with the table (defined in
        // js/modules/shared-results-table.js) so the two can never format an assembly
        // differently. This projection is wider than the on-screen table (it adds Organism,
        // Genus and Score, and spans every organism searched), so it stays an explicit list;
        // if you add a column to RESULT_COLUMNS that belongs in a download, add it here too.
        const headers = ['Organism', 'Genus', 'Species', 'Assembly', 'Gene Set', 'Feature ID', 'Feature Type', 'Feature Name', 'Feature Description', 'Annotation Source', 'Annotation ID', 'Annotation Description', 'Score'];
        const rows = [headers.join(',')];
        this.allResults.forEach(r => {
            rows.push([
                r.organism, r.genus, r.species,
                resultAssemblyLabel(r), r.gene_set,
                r.feature_uniquename, r.feature_type, r.feature_name, r.feature_description,
                r.annotation_source_name, r.annotation_accession, r.annotation_description, r.score
            ].map(escape).join(','));
        });

        const blob = new Blob([rows.join('\n')], { type: 'text/csv' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = this.exportFilename('csv');
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        setTimeout(() => URL.revokeObjectURL(url), 1000);
    }

    downloadFasta() {
        // Group unique feature IDs by organism
        const byOrganism = {};
        this.allResults.forEach(r => {
            if (!byOrganism[r.organism]) byOrganism[r.organism] = new Set();
            byOrganism[r.organism].add(r.feature_uniquename);
        });

        const features = {};
        Object.keys(byOrganism).forEach(org => {
            features[org] = [...byOrganism[org]];
        });

        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';

        const form = document.createElement('form');
        form.method = 'POST';
        form.action = this.config.sitePath + '/api/download_search_fasta.php';
        form.style.display = 'none';

        const csrfInput = document.createElement('input');
        csrfInput.type = 'hidden';
        csrfInput.name = 'csrf_token';
        csrfInput.value = csrfToken;
        form.appendChild(csrfInput);

        const featuresInput = document.createElement('input');
        featuresInput.type = 'hidden';
        featuresInput.name = 'features';
        featuresInput.value = JSON.stringify(features);
        form.appendChild(featuresInput);

        const labelInput = document.createElement('input');
        labelInput.type = 'hidden';
        labelInput.name = 'label';
        // Same marker the CSV carries: this export is built from capped results, and the
        // file outlives the page that warned about it.
        labelInput.value = this.currentKeywords
            + ((this.cappedOrganisms || []).length > 0
                ? `_CAPPED-${window.MOOP_SEARCH_RESULTS_LIMIT || 'limit'}-per-organism` : '');
        form.appendChild(labelInput);

        document.body.appendChild(form);
        form.submit();
        document.body.removeChild(form);
    }
}

// Make AnnotationSearch available globally for non-module scripts
window.AnnotationSearch = AnnotationSearch;
