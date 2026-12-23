// Public form / poll pages inside an iframe on another site.
//
// Loaded via FrameEmbed::scriptTag(). On every public page it remembers the
// parent origin (the thank-you screen is a same-origin POST result, so its
// document.referrer is our own page, not the parent). With data-event set
// (thank-you screens) it posts {type: <event>} to the parent — only to a
// concrete origin that passes this form's own list in data-domains, never '*'.
(function () {
  'use strict';

  var STORE_KEY = 'nwl-embed-parent';
  var LOCAL_HOSTS = ['localhost', '127.0.0.1'];

  // Origin of a listed domain or one of its subdomains: https on the default
  // port. A listed local host: that host only, http or https, any port.
  // Rejects credentials, paths and lookalikes such as
  // https://example.com.evil.com or https://evilexample.com.
  function isAllowedOrigin(origin, domains) {
    if (typeof origin !== 'string' || origin === '') return false;
    var u;
    try { u = new URL(origin); } catch (_) { return false; }
    if (u.origin !== origin.toLowerCase()) return false;
    var host = u.hostname;
    if (LOCAL_HOSTS.indexOf(host) !== -1) {
      return (u.protocol === 'http:' || u.protocol === 'https:') && domains.indexOf(host) !== -1;
    }
    if (u.protocol !== 'https:' || u.port !== '') return false;
    for (var i = 0; i < domains.length; i++) {
      var d = domains[i];
      if (d === '' || LOCAL_HOSTS.indexOf(d) !== -1) continue;
      if (host === d || host.slice(-(d.length + 1)) === '.' + d) return true;
    }
    return false;
  }

  function originOf(url) {
    try { return new URL(url).origin; } catch (_) { return ''; }
  }

  if (typeof module !== 'undefined' && module.exports) {
    module.exports = { isAllowedOrigin: isAllowedOrigin };
    return;
  }

  var script = document.currentScript;
  if (!script || window.parent === window) return;
  var domains = (script.getAttribute('data-domains') || '').split(/\s+/);
  var event = script.getAttribute('data-event') || '';

  // The remembered origin may come from another form opened in this frame, so it
  // goes through the list of the current one like the rest.
  var stored = '';
  try { stored = window.sessionStorage.getItem(STORE_KEY) || ''; } catch (_) {}
  var ancestor = (window.location.ancestorOrigins && window.location.ancestorOrigins.length)
    ? window.location.ancestorOrigins[0] : '';
  var candidates = [ancestor, originOf(document.referrer), stored];

  var parentOrigin = '';
  for (var i = 0; i < candidates.length; i++) {
    if (isAllowedOrigin(candidates[i], domains)) { parentOrigin = candidates[i]; break; }
  }
  if (parentOrigin === '') return;
  try { window.sessionStorage.setItem(STORE_KEY, parentOrigin); } catch (_) {}

  if (event !== '') window.parent.postMessage({ type: event }, parentOrigin);
})();
