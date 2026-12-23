// Authenticated JSON fetch wrapper used by every page module. Pulls the
// CSRF token from <meta>, sets Content-Type for JSON bodies, and surfaces
// non-2xx responses through UI.toast so silent failures stay visible.
//
// **Import via `./ui.js` (the façade), not directly from this file.** The
// façade also triggers `./ui-bootstrap.js`, which sets up the shell
// listeners (user menu, flash, mobile nav, custom-select observer). Direct
// imports bypass those.
import { UI } from './ui-modal.js';
import { logSilent, t } from './utils.js';

export async function api(url, opts = {}) {
  const headers = opts.headers || {};
  headers['X-CSRF-Token'] = document.querySelector('meta[name=csrf-token]')?.content || '';
  if (opts.body && !(opts.body instanceof FormData)) {
    headers['Content-Type'] = 'application/json';
  }
  let res;
  try {
    res = await fetch(url, { ...opts, headers });
  } catch (e) {
    if (e?.name === 'AbortError') throw e;
    throw toasted(t('js.error.network', 'No connection. Check your network and try again.'));
  }
  let data = null;
  try { data = await res.json(); } catch (e) { logSilent(e, 'api.parseJson'); }
  if (!res.ok) {
    const err = toasted(data?.error
      || t('js.error.request', 'Request failed (code :status)').replace(':status', res.status));
    err.fields = data?.fields; // per-field messages of a 422, for the form that sent it
    throw err;
  }
  return data;
}

// Toast the message once and mark the error, so callers don't add a second toast.
function toasted(message) {
  UI.toast(message, 'error');
  const err = new Error(message);
  err.toasted = true;
  return err;
}
