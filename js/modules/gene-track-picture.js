/**
 * Gene page: the genome-browser picture card (tools/pages/parent.php, default title "Chromatin
 * around this gene"; data from moop_gtp_card(), lib/gene_track_picture_draw.php).
 *
 * The card starts closed and nothing is fetched until it opens:
 *   - picture already drawn (data-cached="1"): it is shown as the card opens (a GET of the SVG);
 *   - not drawn yet: "Show picture" POSTs to api/gene_track_picture.php, which draws it (a few
 *     seconds, one drawing at a time per host) and caches it for every later visitor.
 * Anonymous visitors on a site with Turnstile on are asked for a fresh person check for a NEW
 * drawing: the POST answers {human_required, sitekey}, the widget is shown here, and its token is
 * sent with a second POST (action 'gene_picture'; the server checks it with Cloudflare). For most
 * people the check passes by itself, so this reads as one click.
 *
 * Opening is watched with a MutationObserver on the section's class, not shown.bs.collapse:
 * js/modules/collapse-handler.js toggles .show itself and fires no Bootstrap events, while the
 * page navigation (parent-nav.js) opens sections through Bootstrap. The observer sees both.
 */
document.addEventListener('DOMContentLoaded', function () {
  'use strict';
  var card = document.querySelector('.gtp-card');
  if (!card) return;
  var section = card.closest('.collapse');
  function q(sel) { return card.querySelector(sel); }
  var startBox = q('.gtp-start'), busy = q('.gtp-busy'), human = q('.gtp-human'), humanBox = q('.gtp-human-box'),
      errBox = q('.gtp-error'), fig = q('.gtp-figure'), img = q('.gtp-img'), dl = q('.gtp-download'), btn = q('.gtp-show');
  var loaded = false, loading = false, drawing = false, widgetId = null;

  function show(el, on) { if (el) el.classList.toggle('d-none', !on); }
  function error(msg) { errBox.textContent = msg || ''; show(errBox, !!msg); }

  // The SVG goes in an <img>: an SVG shown that way can run no script, whatever it contains.
  function showPicture() {
    if (loaded || loading) return;
    loading = true;
    show(startBox, false);
    show(busy, true);
    img.onload = function () {
      loading = false; loaded = true;
      show(busy, false); show(fig, true); show(dl, true); error('');
    };
    img.onerror = function () {
      loading = false;
      show(busy, false); show(startBox, true);
      error(moopT('The picture could not be loaded. Press Show picture to try again.'));
      card.dataset.cached = '0';
    };
    img.src = card.dataset.picture;
  }

  function draw(token) {
    if (drawing || loaded) return;
    drawing = true;
    error('');
    show(startBox, false); show(human, false); show(busy, true);
    var data = { organism: card.dataset.organism, assembly: card.dataset.assembly,
                 gene_set: card.dataset.geneSet, gene: card.dataset.gene };
    if (token) data['cf-turnstile-response'] = token;
    // jQuery adds the CSRF token (js/modules/csrf.js). A drawing can wait for others in the queue.
    $.ajax({ url: card.dataset.picture.split('?')[0], method: 'POST', data: data, dataType: 'json', timeout: 90000 })
      .always(function (a, status, b) {
        drawing = false;
        var r = status === 'success' ? a : ((a && a.responseJSON) || {});
        if (r.ok) { card.dataset.cached = '1'; loading = false; showPicture(); return; }
        show(busy, false);
        if (r.human_required && r.sitekey) { askHuman(r.sitekey); return; }
        show(startBox, true);
        if (status === 'timeout') error(moopT('The picture is taking too long. Please try again in a minute.'));
        else error(r.error || moopT('The picture could not be drawn. Please try again later.'));
      });
  }

  function askHuman(sitekey) {
    show(human, true);
    if (widgetId !== null && window.turnstile) { window.turnstile.reset(widgetId); return; }
    window.moopGtpCheckLoaded = function () {
      widgetId = window.turnstile.render(humanBox, {
        sitekey: sitekey,
        action: 'gene_picture',
        // Each token is single-use: one drawing per check.
        callback: function (tok) { draw(tok); },
        'error-callback': function () {
          show(human, false); show(startBox, true);
          error(moopT('The check could not run in this browser. Reload the page to try again.'));
        }
      });
    };
    if (window.turnstile) { window.moopGtpCheckLoaded(); return; }
    var s = document.createElement('script');
    s.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?onload=moopGtpCheckLoaded&render=explicit';
    s.async = true;
    s.onerror = function () {
      show(human, false); show(startBox, true);
      error(moopT('The check could not load. Your network may block challenges.cloudflare.com. Reload to try again, or sign in.'));
    };
    document.head.appendChild(s);
  }

  btn.addEventListener('click', function () { draw(''); });

  function onOpen() {
    if (section.classList.contains('show') && card.dataset.cached === '1') showPicture();
  }
  if (section) {
    new MutationObserver(onOpen).observe(section, { attributes: true, attributeFilter: ['class'] });
    onOpen();
  }
});
