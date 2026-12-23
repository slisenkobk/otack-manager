// "Sites where it can be shown" in the form and poll builders. The server checks
// the list (App\Http\FrameEmbed); here its answer is only put on the page.

import { showError } from './form-builder-fields.js';

const field = root => root.querySelector('[data-embed-domains]');

/** Shows the message of a refused save at the field, if the list was the reason. */
export function showEmbedError(root, err) {
  const message = err?.fields?.embed_domains;
  if (!message) return;
  showError(field(root), message);
  field(root).focus();
}

/** Puts the saved list back: pasted URLs have become plain domains. */
export function showEmbedList(root, res) {
  if (Array.isArray(res?.embed_domains)) field(root).value = res.embed_domains.join('\n');
}
