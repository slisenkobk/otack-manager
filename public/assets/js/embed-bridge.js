// Public form / poll pages inside an iframe on the studio sites.
//
// Loaded via FrameEmbed::scriptTag(). On every public page it remembers the
// parent origin (the thank-you screen is a same-origin POST result, so its
// document.referrer is our own page, not the parent). With data-event set
// (thank-you screens) it posts {type: <event>} to the parent — only to a
// concrete origin that passes the allowlist in data-domains, never '*'.
(function () {
  'use strict';

  var STORE_KEY = 'nwl-embed-parent';

  // Exact https origin of an allowlisted domain or one of its subdomains.
  // Rejects other schemes, ports, credentials, paths and lookalikes such as
  // https://neoweblab.eu.evil.com or https://evilneoweblab.eu.
  function isAllowedOrigin(origin, domains) {
    if (typeof origin !== 'string' || origin === '') return false;
    var u;
    try { u = new URL(origin); } catch (_) { return false; }
    if (u.protocol !== 'https:' || u.port !== '' || u.username !== '' || u.password !== '') return false;
    var host = u.hostname.toLowerCase();
    if (origin.toLowerCase() !== 'https://' + host) return false;
    for (var i = 0; i < domains.length; i++) {
      var d = String(domains[i]).toLowerCase();
      if (d === '') continue;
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
