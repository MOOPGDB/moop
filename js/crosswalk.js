/**
 * ID Translator (tools/crosswalk.php).
 *  - The source list: groups with a tick-all box and "n of m ticked", a filter box, and the line of
 *    ticked sources with x to remove each. A new organism reloads the page (its own sources).
 *  - Results: sortable / paged with DataTables (already on every page).
 *  - Download TSV: EVERY row (all pages of the table, not just the visible one), as the cells' text.
 *    Built in the browser from the table the server already sent -- no second request.
 */
(function () {
    'use strict';
    document.addEventListener('DOMContentLoaded', function () {
        const T = (s, ...a) => (typeof moopT === 'function' ? moopT(s, ...a) : s.replace(/%[sd]/g, () => a.shift()));
        const list = document.getElementById('cwSources');
        if (list) {
            const boxes = () => Array.from(list.querySelectorAll('.cw-source input[type=checkbox]'));
            const picked = document.getElementById('cwPicked');
            // Every group's "n of m ticked", its tri-state box, and the line of ticked sources (x removes).
            const refresh = function () {
                list.querySelectorAll('details.cw-group').forEach(function (g) {
                    const own = Array.from(g.querySelectorAll('.cw-source input'));
                    const n = own.filter(b => b.checked).length;
                    const box = g.querySelector('.cw-group-box');
                    box.checked = n === own.length; box.indeterminate = n > 0 && n < own.length;
                    g.querySelector('.cw-group-count').textContent = T('%d of %d ticked', n, own.length);
                });
                if (!picked) return;
                picked.textContent = '';
                const on = boxes().filter(b => b.checked);
                if (!on.length) { picked.textContent = T('Nothing ticked: the table shows just the reference genes.'); picked.className = 'small mb-2 text-muted'; return; }
                picked.className = 'small mb-2 d-flex flex-wrap gap-1 align-items-center';
                const lead = document.createElement('span'); lead.textContent = T('Translating into:'); lead.className = 'me-1'; picked.appendChild(lead);
                on.forEach(function (b) {
                    const chip = document.createElement('span');
                    chip.className = 'badge rounded-pill text-bg-light border d-inline-flex align-items-center gap-1';
                    chip.title = ((b.labels && b.labels[0]) ? b.labels[0].textContent : b.value).replace(/\s+/g, ' ').trim();
                    chip.appendChild(document.createTextNode(b.value));
                    const x = document.createElement('button');
                    x.type = 'button'; x.className = 'btn-close'; x.style.fontSize = '0.55rem';
                    x.setAttribute('aria-label', T('Remove %s', b.value));
                    x.addEventListener('click', () => { b.checked = false; refresh(); });
                    chip.appendChild(x); picked.appendChild(chip);
                });
            };
            list.addEventListener('change', refresh);
            // The group box ticks or clears its whole group. It sits inside <summary>, so stop the click
            // from also opening / closing the group.
            list.querySelectorAll('.cw-group-box').forEach(function (gb) {
                gb.addEventListener('click', function (e) {
                    e.stopPropagation();
                    const g = gb.closest('details');
                    const want = gb.checked;
                    g.querySelectorAll('.cw-source input').forEach(b => { b.checked = want; });
                    if (want) g.open = true;
                    refresh();
                });
                gb.closest('summary').addEventListener('click', function (e) { if (e.target === gb) e.preventDefault(); });
            });
            const none = document.getElementById('cwNone');
            if (none) none.addEventListener('click', () => { boxes().forEach(b => { b.checked = false; }); refresh(); });
            // Filter: show matching sources (label or name), open the groups that have a match.
            const filter = document.getElementById('cwFilter'), nomatch = document.getElementById('cwNoMatch');
            if (filter) filter.addEventListener('input', function () {
                const q = filter.value.trim().toLowerCase();
                let any = false;
                list.querySelectorAll('details.cw-group').forEach(function (g) {
                    let hit = 0;
                    g.querySelectorAll('.cw-source').forEach(function (row) {
                        const show = !q || row.textContent.toLowerCase().includes(q);
                        row.hidden = !show; if (show) hit++;
                    });
                    g.hidden = q !== '' && hit === 0;
                    if (q) g.open = hit > 0;
                    if (hit) any = true;
                });
                if (nomatch) nomatch.hidden = any || !q;
            });
            refresh();
        }
        // Another organism has its own sources: reload the form for it (ids kept, ticks dropped).
        const org = document.getElementById('cwOrganism');
        if (org) org.addEventListener('change', function () {
            const ids = document.getElementById('cwIds');
            location.href = location.pathname + '?organism=' + encodeURIComponent(org.value) + (ids && ids.value ? '&ids=' + encodeURIComponent(ids.value) : '');
        });

        // Translate with an empty box: say so under the box instead of reloading to an empty page.
        const form = document.getElementById('crosswalkForm');
        const idsBox = document.getElementById('cwIds');
        if (form && idsBox) {
            form.addEventListener('submit', function (e) {
                if (idsBox.value.trim() !== '') return;
                e.preventDefault();
                idsBox.classList.add('is-invalid');
                idsBox.focus();
            });
            idsBox.addEventListener('input', function () {
                if (idsBox.value.trim() !== '') idsBox.classList.remove('is-invalid');
            });
        }

        initBulk(T);

        const table = document.getElementById('cwResults');
        if (!table) return;
        if (window.jQuery && jQuery.fn.DataTable) jQuery(table).DataTable({ pageLength: 25, order: [], autoWidth: false });
        // Download TSV is a plain link: the server writes the file (tools/crosswalk.php ?download=tsv).
    });

    /**
     * The whole-list file (tools/crosswalk_bulk.php). Sends the step-1 IDs (or the chosen file), the
     * organism and the ticked sources by POST with the CSRF token and, for anonymous visitors, a
     * FRESH Turnstile token (action 'rosetta_bulk'; the widget is drawn only when the section is
     * opened). The file streams in batch by batch; the status line counts rows as they arrive, then
     * the browser saves it. A refusal comes back as JSON and is shown here.
     */
    function initBulk(T) {
        const box = document.getElementById('cwBulk'), go = document.getElementById('cwBulkGo');
        const status = document.getElementById('cwBulkStatus'), form = document.getElementById('crosswalkForm');
        if (!box || !go || !form) return;
        const check = document.getElementById('cwBulkCheck');
        const say = (msg, cls) => { status.textContent = msg; status.className = 'small mt-2 ' + (cls || ''); };
        let widget = null, token = '', busy = false;
        const ready = () => { go.disabled = busy || (!!check && !token); };

        if (check) {
            ready();
            let loaded = false;
            box.addEventListener('toggle', function () {
                if (!box.open || loaded) return;
                loaded = true;
                window.moopCwBulkCheckLoaded = function () {
                    widget = window.turnstile.render(check, {
                        sitekey: check.dataset.sitekey, action: 'rosetta_bulk',
                        callback: t => { token = t; ready(); },
                        'expired-callback': () => { token = ''; ready(); },
                        'error-callback': () => { token = ''; ready(); say(T('The check could not run in this browser. Reload the page to try again.'), 'text-danger'); }
                    });
                };
                const s = document.createElement('script');
                s.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?onload=moopCwBulkCheckLoaded&render=explicit';
                s.async = true;
                s.onerror = () => say(T('The check could not load. Your network may block challenges.cloudflare.com. Reload to try again.'), 'text-danger');
                document.head.appendChild(s);
            });
        }

        go.addEventListener('click', async function () {
            const fd = new FormData();
            const org = form.querySelector('[name=organism]');
            fd.append('organism', org ? org.value : '');
            form.querySelectorAll('input[name="into[]"]:checked').forEach(b => fd.append('into[]', b.value));
            const file = document.getElementById('cwBulkFile');
            if (file && file.files.length) fd.append('ids_file', file.files[0]);
            else fd.append('ids', (document.getElementById('cwIds') || {}).value || '');
            const meta = document.querySelector('meta[name="csrf-token"]');
            if (meta) fd.append('csrf_token', meta.content);
            if (check) fd.append('cf-turnstile-response', token);

            busy = true; ready();
            const t0 = Date.now();
            say(T('Making the file…'), 'text-muted');
            try {
                const res = await fetch(go.dataset.url, { method: 'POST', body: fd, credentials: 'same-origin' });
                if (!res.ok || (res.headers.get('Content-Type') || '').indexOf('application/json') === 0) {
                    let msg = T('The file could not be made (error %s).', String(res.status));
                    try { const j = await res.json(); if (j && j.error) msg = j.error; } catch (e) { /* not JSON: keep the generic message */ }
                    throw new Error(msg);
                }
                const total = Number(res.headers.get('X-Moop-Ids')) || 0;
                const name = ((res.headers.get('Content-Disposition') || '').match(/filename="([^"]+)"/) || [])[1] || 'id_translator.tsv';
                // Read as it arrives, counting rows, so a minute-long wait shows it is working.
                const reader = res.body.getReader(), parts = [];
                let rows = -1;   // the header line is not a row
                for (;;) {
                    const { done, value } = await reader.read();
                    if (done) break;
                    parts.push(value);
                    for (let i = 0; i < value.length; i++) if (value[i] === 10) rows++;
                    say(T('Making the file for %s IDs: %s rows so far (%s s)…', total.toLocaleString(), Math.max(rows, 0).toLocaleString(),
                          String(Math.round((Date.now() - t0) / 1000))), 'text-muted');
                }
                const url = URL.createObjectURL(new Blob(parts, { type: 'text/tab-separated-values' }));
                const a = document.createElement('a');
                a.href = url; a.download = name; document.body.appendChild(a); a.click(); a.remove();
                setTimeout(() => URL.revokeObjectURL(url), 60000);
                say(T('Done: %s rows for %s IDs, saved as %s.', Math.max(rows, 0).toLocaleString(), total.toLocaleString(), name), 'text-success');
            } catch (e) {
                say(e.message || T('The file could not be made.'), 'text-danger');
            } finally {
                busy = false;
                // Each file needs a new check: the token just sent is spent.
                if (check && widget !== null && window.turnstile) { token = ''; window.turnstile.reset(widget); }
                ready();
            }
        });
    }
})();
