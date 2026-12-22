import { test, expect, Page } from '@playwright/test';
import fs from 'fs';
import path from 'path';

// CRM project side panel (C5b). Written for the runner; not run by the implementer.
const ROOT = path.resolve(__dirname, '../..');
test.describe.configure({ mode: 'serial' });

test.beforeAll(() => {
  fs.rmSync(path.join(ROOT, 'data/app.test.sqlite'), { force: true });
  fs.rmSync(path.join(ROOT, 'data/.schema.test'), { recursive: true, force: true });
});

let projectId = 0;

// Each test gets a fresh browser context, so every test after the register test logs in again.
test.beforeEach(async ({ page }, info) => {
  if (info.title.startsWith('admin: register')) return;
  await page.goto('/login');
  await page.fill('input[name=email]', 'admin@panel.com');
  await page.fill('input[name=password]', 'password123');
  await page.click('button.submit[type=submit]');
  await expect(page).toHaveURL('/');
});

async function post(page: Page, url: string, body: unknown) {
  return page.evaluate(async ([u, b]) => {
    const csrf = (document.querySelector('meta[name=csrf-token]') as HTMLMetaElement)?.content || '';
    const r = await fetch(u as string, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
      body: JSON.stringify(b),
    });
    return { status: r.status, data: await r.json().catch(() => null) };
  }, [url, body] as const);
}

test('admin: register and add a project to the pipeline', async ({ page }) => {
  await page.goto('/register');
  await page.fill('input[name=name]', 'Admin');
  await page.fill('input[name=email]', 'admin@panel.com');
  await page.fill('input[name=password]', 'password123');
  await page.click('button.submit[type=submit]');
  await expect(page).toHaveURL('/');
  await page.goto('/crm');
  await page.click('[data-new-project]');
  const modal = page.locator('.modal').last();
  await modal.locator('input[name=name]').fill('Panel Project');
  await modal.locator('.modal-actions .btn--primary').click();
  const card = page.locator('[data-card]', { hasText: 'Panel Project' });
  await expect(card).toBeVisible();
  projectId = Number(await card.getAttribute('data-project-id'));
  expect(projectId).toBeGreaterThan(0);
});

test('card click opens the panel, sets ?project and focuses the title; Esc closes and returns focus', async ({ page }) => {
  await page.goto('/crm');
  const card = page.locator(`[data-card][data-project-id="${projectId}"]`);
  await card.locator('[data-open]').click();
  const panel = page.locator('.crm-panel-host [data-crm-panel]');
  await expect(panel).toBeVisible();
  await expect(page).toHaveURL(new RegExp(`[?&]project=${projectId}`));
  await expect(page.locator('[data-panel-title]')).toBeFocused();
  await page.keyboard.press('Escape');
  await expect(panel).toHaveCount(0);
  await expect(page).not.toHaveURL(/project=/);
  await expect(card.locator('[data-open]')).toBeFocused();
});

test('the panel covers the page, header included, without moving it; a click beside it closes it', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/crm');
  const board = page.locator('.crm-board-page');
  await expect(board).toBeVisible();
  const before = await board.boundingBox();
  await page.locator(`[data-card][data-project-id="${projectId}"] [data-open]`).click();
  const host = page.locator('.crm-panel-host');
  await expect(host.locator('[data-crm-panel]')).toBeVisible();
  expect(await board.boundingBox()).toEqual(before);
  await expect.poll(async () => (await host.boundingBox())!.x + (await host.boundingBox())!.width).toBe(1440);
  expect((await host.boundingBox())!.y).toBe(0);
  expect(await page.evaluate(() => document.elementFromPoint(window.innerWidth - 60, 30)!.closest('.crm-panel-host') !== null)).toBe(true);
  await page.mouse.click(300, 30);
  await expect(host).toBeHidden();
  await expect(page).not.toHaveURL(/project=/);

  // The same on a page that scrolls: in Linux CI the scrollbar takes 15px.
  await page.evaluate(() => { document.body.style.minHeight = '3000px'; });
  const tall = (await board.boundingBox())!.width;
  await page.locator(`[data-card][data-project-id="${projectId}"] [data-open]`).click();
  await expect(host.locator('[data-crm-panel]')).toBeVisible();
  expect((await board.boundingBox())!.width).toBe(tall);
});

test('deep link /crm?project=ID opens the panel', async ({ page }) => {
  await page.goto(`/crm?project=${projectId}`);
  await expect(page.locator('.crm-panel-host [data-crm-panel]')).toBeVisible();
  await expect(page.locator('[data-panel-title]')).toContainText('Panel Project');
});

test('tabs switch with arrow keys', async ({ page }) => {
  await page.goto(`/crm?project=${projectId}`);
  const overview = page.locator('#crm-panel-tab-overview');
  await overview.focus();
  await page.keyboard.press('ArrowRight');
  await expect(page.locator('#crm-panel-tab-tasks')).toHaveAttribute('aria-selected', 'true');
  await expect(page.locator('#crm-panel-pane-tasks')).toBeVisible();
  await expect(page.locator('#crm-panel-pane-overview')).toBeHidden();
});

test('blur-save shows "Saved"; invalid value shows the inline error and keeps the value', async ({ page }) => {
  await page.goto(`/crm?project=${projectId}`);
  const field = page.locator('[data-panel-field="url_brief"]');
  const input = field.locator('[data-panel-input]');
  await input.fill('https://example.com/brief');
  await input.press('Enter');
  await expect(field.locator('.crm-panel__saved')).toBeVisible();

  await input.fill('not a url');
  await input.blur();
  await expect(field.locator('[data-panel-error]')).toBeVisible();
  await expect(input).toHaveValue('not a url');

  // Clicking beside the panel closes it before the answer comes: the error must still be seen.
  await input.fill('still not a url');
  await page.mouse.click(300, 30);
  await expect(page.locator('.crm-panel-host')).toBeHidden();
  await expect(page.locator('.toast')).toBeVisible();
});

test('the bottom bar shows the saving state; Done keeps the panel open on a refused value', async ({ page }) => {
  await page.goto(`/crm?project=${projectId}`);
  const status = page.locator('[data-panel-status]');
  const input = page.locator('[data-panel-field="url_brief"] [data-panel-input]');
  await expect(status).toHaveAttribute('data-panel-status', 'auto');
  await input.fill('nope');
  await expect(status).toHaveAttribute('data-panel-status', 'dirty');
  await page.click('[data-panel-done]');
  await expect(status).toHaveAttribute('data-panel-status', 'error');
  await expect(input).toBeFocused();
  await input.fill('https://example.com/done');
  await page.click('[data-panel-done]');
  await expect(page.locator('.crm-panel-host')).toBeHidden();
  await page.goto(`/crm?project=${projectId}`);
  await expect(input).toHaveValue('https://example.com/done');

  // A half-filled add form is not lost silently either.
  await page.locator('[data-panel-reminders] .crm-panel__add > summary').click();
  await page.fill('[data-panel-form="reminder-add"] [name=text]', 'unsent');
  await page.click('[data-panel-done]');
  await expect(page.locator('[data-panel-form="reminder-add"] [type=submit]')).toBeFocused();
});

test('a skeleton stands in while the panel loads', async ({ page }) => {
  await page.route('**/crm/api/projects/*/panel', async r => { await new Promise(s => setTimeout(s, 700)); await r.continue(); });
  await page.goto(`/crm?project=${projectId}`);
  await expect(page.locator('.crm-panel-host .skel').first()).toBeVisible();
  await expect(page.locator('[data-crm-panel]')).toBeVisible();
  await expect(page.locator('.skel')).toHaveCount(0);
});

test('stage select moves the card on the board', async ({ page }) => {
  await page.goto(`/crm?project=${projectId}`);
  const sel = page.locator('[data-panel-input][data-action="move"]');
  await expect(sel).toBeVisible(); // evaluateAll does not wait for the panel
  const options = await sel.locator('option').evaluateAll(os => os.map(o => (o as HTMLOptionElement).value));
  const current = await sel.inputValue();
  const target = options.find(v => v !== current)!;
  await sel.selectOption(target);
  await expect(page.locator('[data-panel-field="stage_id"] .crm-panel__saved')).toBeVisible();
  await expect(page.locator(`[data-col][data-stage-id="${target}"] [data-card][data-project-id="${projectId}"]`)).toBeVisible();
});

test('add a reminder', async ({ page }) => {
  await page.goto(`/crm?project=${projectId}`);
  const form = page.locator('[data-panel-form="reminder-add"]');
  await page.locator('[data-panel-reminders] .crm-panel__add > summary').click();
  await form.locator('input[name=text]').fill('Call the client');
  await form.locator('button[type=submit]').click();
  await expect(page.locator('[data-panel-reminders] [data-reminder-id]', { hasText: 'Call the client' })).toBeVisible();
});

test('a new payment is expected; receipt is confirmed in a dialog and can be returned to expected', async ({ page }) => {
  await page.goto(`/crm?project=${projectId}`);
  const form = page.locator('[data-panel-form="payment-add"]');
  await page.locator('[data-panel-payments] .crm-panel__add > summary').click();
  await expect(form.locator('input[name=planned_date]')).toHaveValue('');
  await form.locator('input[name=label]').fill('Prepayment');
  await form.locator('input[name=amount]').fill('1500');
  await form.locator('button[type=submit]').click();
  const row = page.locator('[data-payment-id]', { hasText: 'Prepayment' });
  await expect(row.locator('[data-payment-state="expected"]')).toBeVisible();
  await expect(row.locator('input[type=date]')).toHaveCount(0);

  await row.locator('[data-action="pay"]').click();
  const modal = page.locator('.modal').last();
  for (const text of ['1,500', 'PLN', 'Panel Project', 'Prepayment']) await expect(modal).toContainText(text);
  await expect(modal.locator('input[type=date]')).not.toHaveValue('');
  await page.keyboard.press('Escape');
  await expect(modal).toHaveCount(0);
  await expect(row.locator('[data-payment-state="expected"]')).toBeVisible();

  await row.locator('[data-action="pay"]').click();
  await modal.locator('.modal-actions .btn--primary').click();
  await expect(row.locator('[data-payment-state="received"]')).toBeVisible();
  await row.locator('[data-action="unpay"]').click();
  await expect(row.locator('[data-payment-state="expected"]')).toBeVisible();
});

test('manager sees no payments section and no money fields', async ({ browser, page }) => {
  await page.goto('/');
  const created = await post(page, '/users', { name: 'Mgr', email: 'mgr@panel.com', password: 'password123', role: 'manager', locale: 'en' });
  expect(created.status).toBeLessThan(300);
  const mgrId = Number(created.data?.id ?? created.data?.user?.id);
  const added = await post(page, `/api/projects/${projectId}/members`, { user_id: mgrId });
  expect(added.status).toBeLessThan(300);

  const ctx = await browser.newContext();
  const mgr = await ctx.newPage();
  await mgr.goto('/login');
  await mgr.fill('input[name=email]', 'mgr@panel.com');
  await mgr.fill('input[name=password]', 'password123');
  await mgr.click('button.submit[type=submit]');
  await mgr.goto(`/crm?project=${projectId}`);
  await expect(mgr.locator('.crm-panel-host [data-crm-panel]')).toBeVisible();
  await expect(mgr.locator('[data-panel-payments]')).toHaveCount(0);
  await expect(mgr.locator('[data-panel-field="amount"]')).toHaveCount(0);
  await expect(mgr.locator('[data-panel-reminders]')).toBeVisible();
  await ctx.close();
});
