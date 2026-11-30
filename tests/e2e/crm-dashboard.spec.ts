import { test, expect } from '@playwright/test';
import fs from 'fs';
import path from 'path';
// CRM C6b: Dashboard "Reminders" widget. Written, not run by the lane — the runner executes it.
const ROOT = path.resolve(__dirname, '../..');
test.describe.configure({ mode: 'serial' });
test.beforeAll(() => {
  fs.rmSync(path.join(ROOT, 'data/app.test.sqlite'), { force: true });
  fs.rmSync(path.join(ROOT, 'data/.schema.test'), { recursive: true, force: true });
});

test('admin: reminders widget lists my reminders; Done removes the row', async ({ page }) => {
  await page.goto('/register');
  await page.fill('input[name=name]', 'Admin');
  await page.fill('input[name=email]', 'admin@crm-dash.com');
  await page.fill('input[name=password]', 'password123');
  await page.click('button.submit[type=submit]');
  await expect(page).toHaveURL('/');
  await expect(page.locator('[data-crm-dashboard]')).toBeVisible();
  await expect(page.locator('[data-crm-dash-empty]:not([hidden])')).toBeVisible();

  const csrf = await page.locator('meta[name=csrf-token]').getAttribute('content') || '';
  const headers = { 'X-CSRF-Token': csrf };
  const created = await page.request.post('/crm/api/board/projects', { data: { name: 'Dash project', amount: '100', currency: 'PLN' }, headers });
  expect(created.ok()).toBeTruthy();
  const pid = (await created.json()).project_id;
  const today = new Date().toISOString().slice(0, 10);
  const r = await page.request.post(`/crm/api/projects/${pid}/reminders`, { data: { text: 'Call the client', due_date: today }, headers });
  expect(r.ok()).toBeTruthy();

  await page.goto('/');
  const row = page.locator('[data-crm-dashboard] [data-reminder-id]', { hasText: 'Call the client' });
  await expect(row).toBeVisible();
  await expect(row.locator(`a[href="/crm?project=${pid}"]`)).toHaveText('Dash project');
  await expect(row.locator('[data-crm-dash-done]')).toBeVisible();
  await row.locator('[data-crm-dash-done]').click();
  await expect(row).toHaveCount(0);
  await expect(page.locator('[data-crm-dash-empty]:not([hidden])')).toBeVisible();

  await page.reload();
  await expect(page.locator('[data-crm-dashboard] [data-reminder-id]')).toHaveCount(0);
});
