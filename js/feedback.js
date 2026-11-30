/**
 * Message form (tools/feedback.php): a fresh Cloudflare Turnstile check, made when the message is
 * sent, tagged action 'feedback' (2026-11-30). Loaded only when Turnstile is on and the visitor
 * is not signed in.
 *
 * Send stays disabled until the check passes, which for a person is usually a moment with no
 * click. The server confirms the token with Cloudflare; nothing here lets a message in on its
 * own. Same loading pattern as js/verify-human.js, so a blocked Cloudflare script says so
 * instead of leaving a dead Send button.
 */
(function () {
  var box = document.getElementById('fb-human-check');
  var send = document.getElementById('fb-send');
  var status = document.getElementById('fb-human-status');
  if (!box || !send) return;

  function say(msg) {
    status.textContent = msg;
    status.classList.remove('d-none');
  }

  send.disabled = true;

  window.moopFeedbackCheckLoaded = function () {
    window.turnstile.render(box, {
      sitekey: box.dataset.sitekey,
      action: 'feedback',
      // The widget writes its token into a hidden cf-turnstile-response field inside the form.
      callback: function () {
        send.disabled = false;
        status.classList.add('d-none');
      },
      // Tokens last 5 minutes; the widget fetches a new one by itself. Hold Send until it has.
      'expired-callback': function () { send.disabled = true; },
      'error-callback': function () {
        send.disabled = true;
        say(moopT('The check could not run in this browser. Reload the page to try again, or email us.'));
      }
    });
  };

  var s = document.createElement('script');
  s.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?onload=moopFeedbackCheckLoaded&render=explicit';
  s.async = true;
  s.onerror = function () {
    say(moopT('The check could not load. Your network may block challenges.cloudflare.com. Reload to try again, or email us.'));
  };
  document.head.appendChild(s);
})();
