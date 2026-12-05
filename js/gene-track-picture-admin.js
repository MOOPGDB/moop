/**
 * Admin -> Manage JBrowse -> "Gene page picture" card.
 * Choose tracks per assembly, with a fixed height and scale maximum each; saved to
 * metadata/gene_page_tracks.json by admin/api/gene_track_picture.php (which re-checks everything).
 * Needs: jQuery (csrf.js attaches the token to $.post), sitePath (inline script).
 */
(function () {
    'use strict';

    const API = sitePath + '/admin/api/gene_track_picture.php';
    const MAX_LISTED = 60;          // candidate rows drawn at once; the search narrows the rest

    let current = null;             // {organism, assembly}
    let candidates = {};            // trackId -> candidate
    let chosen = [];                // [{trackId, label, height_px, max, missing}]
    let limits = {};
    let dirty = false;

    // Small DOM helper: text goes in as text, never as HTML.
    function el(tag, cls, text) {
        const e = document.createElement(tag);
        if (cls) e.className = cls;
        if (text !== undefined && text !== null) e.textContent = text;
        return e;
    }
    const $id = id => document.getElementById(id);

    function status(kind, msg) {
        const s = $id('gtpStatus');
        s.className = 'small text-' + kind;
        s.textContent = msg;
    }

    function markDirty() {
        dirty = true;
        status('muted', 'Unsaved changes.');
    }

    function post(fields) {
        return $.post(API, fields).then(
            r => r,
            xhr => xhr.responseJSON || { ok: false, errors: ['Request failed (' + xhr.status + ').'] });
    }

    // ── assembly list ──────────────────────────────────────────────────────

    function loadAssemblies() {
        post({ action: 'list' }).then(r => {
            const sel = $id('gtpAssembly');
            sel.replaceChildren();
            if (!r.ok || !r.assemblies.length) {
                sel.append(el('option', '', 'No assembly has bigWig or grouped tracks'));
                return;
            }
            sel.append(el('option', '', 'Choose an assembly…'));
            sel.firstChild.value = '';
            r.assemblies
                .sort((a, b) => (a.organism + a.assembly).localeCompare(b.organism + b.assembly))
                .forEach(a => {
                    const label = a.organism.replace(/_/g, ' ') + ' — ' + a.assembly
                        + (a.configured ? (a.enabled ? '  (on, ' : '  (off, ') + a.configured + ' tracks)' : '');
                    const o = el('option', '', label);
                    o.value = a.organism + '/' + a.assembly;
                    sel.append(o);
                });
        });
    }

    function openAssembly(key) {
        if (dirty && !confirm('Discard unsaved changes to the picture for ' + current.assembly + '?')) {
            $id('gtpAssembly').value = current.organism + '/' + current.assembly;
            return;
        }
        dirty = false;
        status('muted', '');
        $id('gtpTestPicture').hidden = true;         // a test picture belongs to the assembly it was drawn for
        testStatus('muted', '');
        if (!key) { $id('gtpEditor').hidden = true; current = null; return; }
        const [organism, assembly] = key.split('/');
        status('muted', 'Loading tracks…');
        post({ action: 'load', organism, assembly }).then(r => {
            if (!r.ok) { status('danger', r.error || 'Could not load.'); return; }
            current = { organism, assembly };
            limits = r.limits;
            candidates = {};
            r.candidates.forEach(c => { candidates[c.trackId] = c; });
            chosen = r.settings.tracks.map(t => Object.assign({}, t));
            $id('gtpEnabled').checked = r.settings.enabled;
            $id('gtpTitle').value = r.settings.title;
            $id('gtpTitle').placeholder = limits.title_def;
            $id('gtpTitle').maxLength = limits.title_max;
            $id('gtpUp').value = r.settings.upstream_bp;
            $id('gtpDown').value = r.settings.downstream_bp;
            $id('gtpUp').max = $id('gtpDown').max = limits.flank_max;
            $id('gtpFlankHelp').textContent = 'Regulatory DNA (promoters, most enhancers) is mainly upstream and in '
                + 'introns, so more upstream is usual. A short gene is widened to at least '
                + limits.min_width.toLocaleString() + ' bp so it stays readable.';
            fillTechniques();
            $id('gtpEditor').hidden = false;
            renderChosen();
            renderCandidates();
            const missing = chosen.filter(t => t.missing).length;
            status(missing ? 'warning' : 'muted', missing
                ? missing + ' saved track(s) are no longer public tracks of this assembly; remove them and save.'
                : r.candidates.length.toLocaleString() + ' public tracks can be chosen.');
        });
    }

    // ── chosen tracks ──────────────────────────────────────────────────────

    function numInput(value, attrs, onChange) {
        const i = el('input', 'form-control form-control-sm');
        i.type = 'number';
        Object.assign(i, attrs);
        i.value = value === null || value === undefined ? '' : value;
        i.addEventListener('input', () => { onChange(i.value); markDirty(); });
        return i;
    }

    function renderChosen() {
        const tbody = $id('gtpChosen').querySelector('tbody');
        tbody.replaceChildren();
        chosen.forEach((t, i) => {
            const c = candidates[t.trackId];
            const tr = el('tr', t.missing ? 'table-warning' : '');

            const order = el('td');
            const up = el('button', 'btn btn-sm btn-outline-secondary py-0 px-1 me-1');
            up.type = 'button'; up.title = 'Move up'; up.setAttribute('aria-label', 'Move up');
            up.append(el('i', 'fa fa-arrow-up'));
            up.disabled = i === 0;
            up.addEventListener('click', () => move(i, -1));
            const down = el('button', 'btn btn-sm btn-outline-secondary py-0 px-1');
            down.type = 'button'; down.title = 'Move down'; down.setAttribute('aria-label', 'Move down');
            down.append(el('i', 'fa fa-arrow-down'));
            down.disabled = i === chosen.length - 1;
            down.addEventListener('click', () => move(i, 1));
            order.append(up, down);

            const name = el('td', 'small');
            if (c) {
                name.append(el('div', 'fw-semibold', c.name), describe(c));
            } else {
                name.append(el('div', 'fw-semibold', t.trackId),
                    el('div', 'text-danger', 'No longer a public track of this assembly'));
            }

            const label = el('td');
            const li = el('input', 'form-control form-control-sm');
            li.maxLength = limits.label_max;
            li.value = t.label || '';
            li.placeholder = c ? c.name : '';
            li.addEventListener('input', () => { t.label = li.value; markDirty(); });
            label.append(li);

            const height = el('td');
            height.append(numInput(t.height_px, { min: limits.height_min, max: limits.height_max, step: 5 },
                v => { t.height_px = v; }));
            const max = el('td');
            const mi = numInput(t.max, { min: 0, step: 'any', placeholder: 'required' }, v => { t.max = v; });
            max.append(mi);
            const unit = el('td');
            const ui = el('input', 'form-control form-control-sm');
            ui.maxLength = limits.unit_max;
            ui.value = t.unit || '';
            ui.placeholder = 'RPM, %…';
            ui.title = 'How the bigWig values were made, e.g. RPM, CPM or %. Shown after the scale.';
            ui.addEventListener('input', () => { t.unit = ui.value; markDirty(); });
            unit.append(ui);

            const rm = el('td');
            const rb = el('button', 'btn btn-sm btn-outline-danger py-0 px-1');
            rb.type = 'button'; rb.title = 'Remove from the picture'; rb.setAttribute('aria-label', 'Remove from the picture');
            rb.append(el('i', 'fa fa-times'));
            rb.addEventListener('click', () => { chosen.splice(i, 1); markDirty(); renderChosen(); renderCandidates(); });
            rm.append(rb);

            tr.append(order, name, label, height, max, unit, rm);
            tbody.append(tr);
        });
        $id('gtpCount').textContent = chosen.length + ' / ' + limits.max_tracks;
        $id('gtpNone').hidden = chosen.length > 0;
    }

    function move(i, d) {
        const j = i + d;
        [chosen[i], chosen[j]] = [chosen[j], chosen[i]];
        markDirty();
        renderChosen();
    }

    // One line under a track name: kind, technique, stage, lab.
    function describe(c) {
        const d = el('div', 'text-muted');
        // Grouped tracks are drawn as one row: replicates overlaid, plus one input as a dark band.
        const kind = el('span', 'badge ' + (c.kind === 'Grouped' ? 'bg-info text-dark' : 'bg-secondary') + ' me-1',
            c.kind === 'Grouped'
                ? c.parts + (c.parts === 1 ? ' replicate' : ' replicates') + (c.inputs ? ' + input' : ' · no input') + ' in one row'
                : 'single bigWig');
        d.append(kind, [c.technique, c.stage, c.source].filter(Boolean).join(' · '));
        if (c.mixed) {
            d.append(el('div', 'text-danger',
                'Mixes several stages or samples: they would be overlaid in one row. Prefer a one-stage group.'));
        }
        return d;
    }

    // ── candidates ─────────────────────────────────────────────────────────

    function fillTechniques() {
        const sel = $id('gtpTechnique');
        const keep = sel.value;
        const counts = {};
        Object.values(candidates).forEach(c => { const k = c.technique || '(not stated)'; counts[k] = (counts[k] || 0) + 1; });
        sel.replaceChildren(el('option', '', 'All techniques'));
        sel.firstChild.value = '';
        Object.keys(counts).sort().forEach(k => {
            const o = el('option', '', k + ' (' + counts[k] + ')');
            o.value = k;
            sel.append(o);
        });
        sel.value = counts[keep] ? keep : '';
    }

    function renderCandidates() {
        const words = $id('gtpSearch').value.toLowerCase().split(/\s+/).filter(Boolean);
        const tech = $id('gtpTechnique').value;
        const taken = new Set(chosen.map(t => t.trackId));
        const hits = Object.values(candidates).filter(c => {
            if (taken.has(c.trackId)) return false;
            if (tech && (c.technique || '(not stated)') !== tech) return false;
            const hay = [c.name, c.trackId, c.technique, c.stage, c.source, c.category].join(' ').toLowerCase();
            return words.every(w => hay.includes(w));
        });
        const tbody = $id('gtpCandidates').querySelector('tbody');
        tbody.replaceChildren();
        hits.slice(0, MAX_LISTED).forEach(c => {
            const tr = el('tr');
            const td = el('td', 'small');
            td.append(el('div', 'fw-semibold', c.name), describe(c));
            const act = el('td', 'text-end');
            const b = el('button', 'btn btn-sm btn-outline-primary py-0');
            b.type = 'button';
            b.append(el('i', 'fa fa-plus'), ' Add');
            b.disabled = chosen.length >= limits.max_tracks;
            b.addEventListener('click', () => add(c));
            act.append(b);
            tr.append(td, act);
            tbody.append(tr);
        });
        // Full: say so -- a disabled outline button looks clickable and silently does nothing (12-05).
        const note = $id('gtpFull');
        if (note) {
            note.hidden = chosen.length < limits.max_tracks;
            note.textContent = 'The picture is full (' + limits.max_tracks + ' rows). Remove a row above to add another track.';
        }
        $id('gtpFound').textContent = hits.length > MAX_LISTED
            ? MAX_LISTED + ' of ' + hits.length.toLocaleString() + ' shown'
            : hits.length.toLocaleString() + ' found';
    }

    function add(c) {
        if (chosen.length >= limits.max_tracks) return;
        // Same mark already chosen? Start from its scale so the two compare (one N per mark).
        const sameMax = chosen.find(t => candidates[t.trackId] && t.max
            && markOf(candidates[t.trackId].name) === markOf(c.name));
        chosen.push({ trackId: c.trackId, label: c.name, height_px: limits.height_def,
                      max: sameMax ? sameMax.max : null, unit: sameMax ? (sameMax.unit || '') : '' });
        markDirty();
        renderChosen();
        renderCandidates();
    }

    // First word of a track name, e.g. "H3K4me3" from "H3K4me3 Adult female Vienna" -- only a hint.
    function markOf(name) {
        return (name || '').split(/[\s_:-]/)[0].toLowerCase();
    }

    // ── save ───────────────────────────────────────────────────────────────

    function save() {
        if (!current) return;
        const btn = $id('gtpSave');
        btn.disabled = true;
        status('muted', 'Saving…');
        const settings = {
            enabled: $id('gtpEnabled').checked,
            title: $id('gtpTitle').value,
            upstream_bp: $id('gtpUp').value,
            downstream_bp: $id('gtpDown').value,
            tracks: chosen.map(t => ({ trackId: t.trackId, label: t.label, height_px: t.height_px, max: t.max, unit: t.unit || '' })),
        };
        post({ action: 'save', organism: current.organism, assembly: current.assembly,
               settings: JSON.stringify(settings) }).then(r => {
            btn.disabled = false;
            if (!r.ok) {
                status('danger', (r.errors || [r.error || 'Not saved.']).join(' '));
                return;
            }
            dirty = false;
            chosen = r.settings.tracks.map(t => Object.assign({}, t));
            renderChosen();
            status('success', 'Saved.');
            refreshAssemblyLabel(r.settings);
        });
    }

    function refreshAssemblyLabel(s) {
        const o = $id('gtpAssembly').selectedOptions[0];
        if (!o) return;
        o.textContent = current.organism.replace(/_/g, ' ') + ' — ' + current.assembly
            + (s.tracks.length ? (s.enabled ? '  (on, ' : '  (off, ') + s.tracks.length + ' tracks)' : '');
    }

    // ── test picture + picture cache ───────────────────────────────────────

    function testStatus(kind, msg) {
        const s = $id('gtpTestStatus');
        s.className = 'small mb-2 text-' + kind;
        s.textContent = msg;
    }

    function testPicture() {
        if (!current) return;
        const gene = $id('gtpTestGene').value.trim();
        if (!gene) { testStatus('danger', 'Type a gene ID first.'); return; }
        if (dirty) { testStatus('warning', 'Save first: the test draws the saved settings.'); return; }
        const btn = $id('gtpTest');
        btn.disabled = true;
        testStatus('muted', 'Drawing from the genome browser… a few seconds.');
        const t0 = Date.now();
        post({ action: 'preview', organism: current.organism, assembly: current.assembly, gene: gene }).then(r => {
            btn.disabled = false;
            const box = $id('gtpTestPicture');
            if (!r.ok) { box.hidden = true; testStatus('danger', r.error || (r.errors || ['Not drawn.']).join(' ')); return; }
            const img = el('img', 'img-fluid');
            img.alt = 'Genome-browser tracks around ' + r.gene;
            img.src = 'data:image/svg+xml;base64,' + r.svg;
            box.replaceChildren(img);
            box.hidden = false;
            testStatus('success', r.gene + ' (' + r.gene_set + '): '
                + (r.drawn ? 'drawn in ' + (r.ms / 1000).toFixed(1) + ' s.' : 'already drawn, shown from the cache.')
                + ' ' + ((Date.now() - t0) / 1000).toFixed(1) + ' s in all.');
        });
    }

    function clearPictures() {
        if (!current) return;
        post({ action: 'clear', organism: current.organism, assembly: current.assembly }).then(r => {
            if (!r.ok) { testStatus('danger', r.error || 'Not done.'); return; }
            testStatus('success', r.removed === 1 ? '1 picture forgotten.' : r.removed + ' pictures forgotten.');
        });
    }

    // ── wiring ─────────────────────────────────────────────────────────────

    function init() {
        if (!$id('geneTrackPicture')) return;
        // Loaded straight away (one small request): js/admin-utilities.js opens admin cards with a bare
        // class toggle, so Bootstrap's 'show.bs.collapse' never fires on this page.
        loadAssemblies();
        $id('gtpAssembly').addEventListener('change', e => openAssembly(e.target.value));
        $id('gtpSearch').addEventListener('input', renderCandidates);
        $id('gtpTechnique').addEventListener('change', renderCandidates);
        $id('gtpEnabled').addEventListener('change', markDirty);
        $id('gtpTitle').addEventListener('input', markDirty);
        $id('gtpUp').addEventListener('input', markDirty);
        $id('gtpDown').addEventListener('input', markDirty);
        $id('gtpSave').addEventListener('click', save);
        $id('gtpTest').addEventListener('click', testPicture);
        $id('gtpClear').addEventListener('click', clearPictures);
        $id('gtpTestGene').addEventListener('keydown', e => { if (e.key === 'Enter') testPicture(); });
        window.addEventListener('beforeunload', e => { if (dirty) { e.preventDefault(); e.returnValue = ''; } });
    }
    // Works whether this file runs before or after the page finished parsing.
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
