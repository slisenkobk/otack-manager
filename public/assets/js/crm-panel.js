// Pipeline project side panel (C5b). Opens on the cancelable `crm:open-project`
// event from crm-board.js / crm-list.js. The drawer itself: drawer.js. Saving,
// payments, reminders, stage move and board sync: crm-panel-actions.js.
import { api } from './ui.js';
import { skeleton, whileLoading } from './skeleton.js';
import { createDrawer } from './drawer.js';
import { bindPanel, initPanel } from './crm-panel-actions.js';
import { bindFoot, resetFoot } from './panel-foot.js';
import './crm-client-drawer.js'; // the client card opens over the panel

let lastTab = 'overview'; // this session only, no storage

const drawer = createDrawer({
  param: 'project',
  url: id => '/crm/api/projects/' + id + '/panel',
  root: '[data-crm-panel]',
  bind(host, close) {
    host.addEventListener('click', e => {
      const b = e.target.closest('[data-panel-tab]');
      if (b) showTab(host, b.dataset.panelTab);
      const more = e.target.closest('[data-history-more]');
      if (more) moreHistory(host, more);
    });
    host.addEventListener('keydown', e => onTabKey(host, e));
    bindPanel(host);
    bindFoot(host, close);
  },
  init(host) {
    initPanel(host);
    resetFoot(host);
    showTab(host, lastTab);
  },
  returnTo(id) {
    const card = document.querySelector('[data-card][data-project-id="' + id + '"]');
    return card && (card.querySelector('[data-open]') || card);
  },
});

// ── tabs ──────────────────────────────────────────────────────────────────
const tabsOf = host => Array.from(host.querySelectorAll('[data-panel-tab]'));

function showTab(host, key) {
  const tabs = tabsOf(host);
  if (!tabs.some(b => b.dataset.panelTab === key)) key = 'overview';
  tabs.forEach(b => {
    const on = b.dataset.panelTab === key;
    b.classList.toggle('is-active', on);
    b.setAttribute('aria-selected', on ? 'true' : 'false');
    b.tabIndex = on ? 0 : -1;
  });
  host.querySelectorAll('[data-panel-pane]').forEach(p => { p.hidden = p.dataset.panelPane !== key; });
  lastTab = key;
}

// The same panel with a longer history; only that tab is replaced.
async function moreHistory(host, btn) {
  const id = host.querySelector('[data-crm-panel]').dataset.projectId;
  btn.disabled = true;
  try {
    const data = await whileLoading(api('/crm/api/projects/' + id + '/panel?history=' + btn.dataset.historyMore), skeleton('row', 3), n => btn.before(n));
    const pane = new DOMParser().parseFromString(data.html, 'text/html').querySelector('[data-panel-pane="history"]');
    if (btn.isConnected) btn.closest('[data-panel-pane]').replaceChildren(...document.importNode(pane, true).childNodes);
  } catch { btn.disabled = false; } // api() showed the reason
}

function onTabKey(host, e) {
  const cur = e.target.closest('[data-panel-tab]');
  if (!cur) return;
  const tabs = tabsOf(host);
  const i = tabs.indexOf(cur);
  let n = -1;
  if (e.key === 'ArrowRight') n = (i + 1) % tabs.length;
  else if (e.key === 'ArrowLeft') n = (i - 1 + tabs.length) % tabs.length;
  else if (e.key === 'Home') n = 0;
  else if (e.key === 'End') n = tabs.length - 1;
  if (n < 0) return;
  e.preventDefault();
  showTab(host, tabs[n].dataset.panelTab);
  tabs[n].focus();
}

document.addEventListener('crm:open-project', e => {
  const id = Number(e.detail && e.detail.projectId);
  if (!id) return;
  e.preventDefault();
  drawer.open(id, e.detail.card);
});

// The client card changed the client's name or contacts: the selects here follow.
document.addEventListener('crm:client-updated', () => drawer.reload());
