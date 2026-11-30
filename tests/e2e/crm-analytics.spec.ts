import { test, expect } from '@playwright/test';
import fs from 'fs';
import path from 'path';
// CRM C7: pipeline Analytics view (admin only). Written, not run by the lane — the runner executes it.
const ROOT = path.resolve(__dirname, '../..');
test.describe.configure({ mode: 'serial' });
test.beforeAll(() => {
  fs.rmSync(path.join(ROOT, 'data/app.test.sqlite'), { force: true });
  fs.rmSync(path.join(ROOT, 'data/.schema.test'), { recursive: true, force: true });
});

test('admin opens Analytics, switches period, sees empty states then data', async ({ page }) => {
  await page.goto('/register');
  await page.fill('input[name=name]', 'Admin');
  await page.fill('input[name=email]', 'admin@crm-analytics.com');
  await page.fill('input[name=password]', 'password123');
  await page.click('button.submit[type=submit]');
  await expect(page).toHaveURL('/');

  await page.goto('/crm');
  await page.click('.crm-viewsw__opt:has-text("Analytics")');
  await expect(page).toHaveURL(/view=analytics/);
  await expect(page.locator('[data-crm-analytics]')).toBeVisible();
  await expect(page.locator('.crm-an__empty').first()).toContainText('Not enough data');

  const csrf = (await page.locator('meta[name=csrf-token]').getAttribute('content')) || '';
  const res = await page.request.post('/crm/api/board/projects', { data: { name: 'Alpha', amount: '1000', currency: 'PLN' }, headers: { 'X-CSRF-Token': csrf } });
  expect(res.ok()).toBeTruthy();

  await page.click('.crm-an__period a:has-text("This month")');
  await expect(page).toHaveURL(/period=month/);
  await expect(page.locator('.crm-an__period a[aria-current]')).toHaveText('This month');
  await expect(page.locator('.crm-an__bar').first()).toBeVisible(); // funnel has the new project

  await page.click('.crm-an__period a:has-text("All time")');
  await expect(page).toHaveURL(/period=all/);
  await page.setViewportSize({ width: 390, height: 800 });
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBeTruthy();
});

test('manager has no Analytics option and gets 403 on the URL', async ({ page, browser }) => {
  // the admin creates a ready (approved) manager through POST /users, as crm-panel.spec does
  const admin = page;
  await admin.goto('/login');
  await admin.fill('input[name=email]', 'admin@crm-analytics.com');
  await admin.fill('input[name=password]', 'password123');
  await admin.click('button[type=submit]');
  await expect(admin).toHaveURL('/');
  const csrf = (await admin.locator('meta[name=csrf-token]').getAttribute('content')) || '';
  const created = await admin.request.post('/users', {
    data: { name: 'Manager', email: 'manager@crm-analytics.com', password: 'password123', role: 'manager', locale: 'en' },
    headers: { 'X-CSRF-Token': csrf },
  });
  expect(created.status()).toBeLessThan(300);
  const ctx = await browser.newContext();
  const mp = await ctx.newPage();
  await mp.goto('/login');
  await mp.fill('input[name=email]', 'manager@crm-analytics.com');
  await mp.fill('input[name=password]', 'password123');
  await mp.click('button.submit[type=submit]');
  await expect(mp).toHaveURL('/');

  await mp.goto('/crm');
  await expect(mp.locator('.crm-viewsw__opt:has-text("Analytics")')).toHaveCount(0);
  const resp = await mp.goto('/crm?view=analytics');
  expect(resp?.status()).toBe(403);
  await ctx.close();
});
