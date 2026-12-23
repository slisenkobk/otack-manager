// Runs public/assets/js/embed-bridge.js outside a browser; called by
// test_form_embed_headers.php. Prints "ok" or the failed assertion.
const assert = require('node:assert');
const fs = require('node:fs');
const vm = require('node:vm');

const file = process.argv[2];
const { isAllowedOrigin } = require(file);

const list = ['example.com', 'localhost'];
for (const origin of ['https://example.com', 'https://a.b.example.com', 'http://localhost', 'http://localhost:3000', 'https://localhost:8443']) {
  assert.ok(isAllowedOrigin(origin, list), origin + ' must pass');
}
for (const origin of ['http://example.com', 'https://example.com:8443', 'https://example.com/', 'https://example.com.evil.com',
  'https://evilexample.com', 'https://user@example.com', 'null', '', undefined, 'http://127.0.0.1:3000', 'http://a.localhost:3000',
  'https://a.localhost', 'ftp://localhost', 'https://localhost.evil.com', 'file://']) {
  assert.ok(!isAllowedOrigin(origin, list), origin + ' must not pass');
}
assert.ok(!isAllowedOrigin('http://localhost:3000', ['example.com']), 'localhost needs its own entry');
assert.ok(!isAllowedOrigin('https://example.com', ['']), 'empty list');

/** One page load in a frame; `storage` lives as long as the tab. */
function page(storage, { domains, event, referrer = '', ancestor }) {
  const posted = [];
  const attrs = { 'data-domains': domains, 'data-event': event };
  const window = {
    parent: { postMessage: (data, target) => posted.push([data.type, target]) },
    location: ancestor ? { ancestorOrigins: [ancestor] } : {},
    sessionStorage: { getItem: k => storage[k] ?? null, setItem: (k, v) => { storage[k] = v; } },
  };
  vm.runInNewContext(fs.readFileSync(file, 'utf8'), {
    window, URL, document: { referrer, currentScript: { getAttribute: k => attrs[k] ?? null } },
  });
  return posted;
}

// Form page remembers the parent, the thank-you screen (own referrer) posts to it.
let tab = {};
const own = 'https://forms.test/f/abc';
assert.deepEqual(page(tab, { domains: 'a.com', referrer: 'https://a.com/page' }), []);
assert.deepEqual(page(tab, { domains: 'a.com', referrer: own, event: 'nwl-brief-submitted' }), [['nwl-brief-submitted', 'https://a.com']]);
// Another form in the same tab does not list that parent: nothing is posted.
assert.deepEqual(page(tab, { domains: 'b.com', referrer: own, event: 'nwl-brief-submitted' }), []);
assert.deepEqual(page(tab, { domains: '', referrer: own, event: 'nwl-brief-submitted' }), []);
// A local parent with a port.
tab = {};
page(tab, { domains: 'localhost', referrer: 'http://localhost:5173/' });
assert.deepEqual(page(tab, { domains: 'localhost', referrer: own, event: 'nwl-poll-voted' }), [['nwl-poll-voted', 'http://localhost:5173']]);
assert.deepEqual(page({}, { domains: 'a.com', ancestor: 'https://x.a.com', event: 'nwl-poll-voted' }), [['nwl-poll-voted', 'https://x.a.com']]);

console.log('ok');
