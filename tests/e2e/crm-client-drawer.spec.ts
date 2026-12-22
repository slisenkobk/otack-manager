import { test, expect, Page } from '@playwright/test';
import fs from 'fs';
import path from 'path';

// Client card in a side drawer: from the list, by address, over the project panel.
const ROOT = path.resolve(__dirname, '../..');
test.describe.configure({ mode: 'serial' });

test.beforeAll(() => {
  fs.rmSync(path.join(ROOT, 'data/app.test.sqlite'), { force: true });
  fs.rmSync(path.join(ROOT, 'data/.schema.test'), { recursive: true, force: true });
});

let clientId = 0;
let projectId = 0;

test.beforeEach(async ({ page }, info) => {
  if (info.title.startsWith('setup')) return;
  await page.goto('/login');
  await page.fill('input[name=email]', 'admin@panel.com');
  await page.fill('input[name=password]', 'password123');
  await page.click('button.submit[type=submit]');
  await expect(page).toHaveURL('/');
});

async function post(page: Page, url: string, body: unknown) {
  await page.waitForLoadState('domcontentloaded'); // toHaveURL passes before the page has its csrf tag
  return page.evaluate(async ([u, b]) => {
    const csrf = (document.querySelector('meta[name=csrf-token]') as HTMLMetaElement)?.content || '';
    const r = await fetch(u as string, {
      method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf }, body: JSON.stringify(b),
    });
    if (!r.ok) throw new Error(`${u}: ${r.status}`);
    return r.json();
  }, [url, body] as const);
}

test('setup: a client with a contact and a project', async ({ page }) => {
  await page.goto('/register');
  await page.fill('input[name=name]', 'Admin');
  await page.fill('input[name=email]', 'admin@panel.com');
  await page.fill('input[name=password]', 'password123');
  await page.click('button.submit[type=submit]');
  await expect(page).toHaveURL('/');
  clientId = (await post(page, '/crm/api/clients', { name: 'Acme', kind: 'company' })).id;
  await post(page, `/crm/api/clients/${clientId}/contacts`, { name: 'Ann', phone: '+48 600 100 200' });
  await page.goto('/crm');
  await page.click('[data-new-project]');
  const modal = page.locator('.modal').last();
  await modal.locator('input[name=name]').fill('Acme site');
  await modal.locator('.modal-actions .btn--primary').click();
  const card = page.locator('[data-card]', { hasText: 'Acme site' });
  await expect(card).toBeVisible();
  projectId = Number(await card.getAttribute('data-project-id'));
  await post(page, `/crm/api/projects/${projectId}/field`, { field: 'client_id', value: String(clientId) });
});

test('a row opens the card; a rename shows in the list after closing', async ({ page }) => {
  await page.goto('/crm/clients');
  await page.locator('[data-client-row] td').nth(1).click();
  const card = page.locator('[data-crm-client]');
  await expect(card.locator('[data-quick="phone"]')).toHaveAttribute('href', 'tel:+48600100200');
  await expect(page).toHaveURL(new RegExp(`client=${clientId}`));

  await card.locator('[data-edit]').click();
  await card.locator('[data-edit-fields] [data-field=role]').fill('CEO');
  await card.locator('[data-edit-fields] [data-field=role]').press('Enter');
  await expect(card.locator('[data-show=role]').first()).toHaveText('CEO');
  await card.locator('[data-section=details] [data-field=name]').fill('Acme Two');
  await card.locator('[data-section=details] [data-field=name]').press('Enter');
  await expect(card.locator('[data-panel-title]')).toHaveText('Acme Two');

  await page.keyboard.press('Escape');
  await expect(card).toHaveCount(0);
  await expect(page.locator('[data-client-row]')).toContainText('Acme Two');
  await expect(page).not.toHaveURL(/client=/);
});

test('the old page address opens the card', async ({ page }) => {
  await page.goto(`/crm/clients/${clientId}`);
  await expect(page).toHaveURL(new RegExp(`/crm/clients\\?client=${clientId}`));
  await expect(page.locator('[data-crm-client]')).toBeVisible();
});

test('opens over the project panel; Esc closes only the card', async ({ page }) => {
  await page.goto(`/crm?project=${projectId}`);
  await page.locator('[data-panel-field="client_id"] [data-open-client]').click();
  await expect(page.locator('[data-crm-client]')).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(page.locator('[data-crm-client]')).toHaveCount(0);
  await expect(page.locator('[data-crm-panel]')).toBeVisible();
});

test('every script comes with the version of the release', async ({ page }) => {
  const urls: string[] = [];
  page.on('request', r => { if (r.url().includes('/assets/js/')) urls.push(r.url()); });
  await page.goto(`/projects/${projectId}`);
  await expect(page.locator('.topbar__back')).toHaveAttribute('href', '/projects');
  await page.waitForLoadState('networkidle');
  expect(urls.length).toBeGreaterThan(5);
  expect(urls.filter(u => !u.includes('?v='))).toEqual([]);
});
