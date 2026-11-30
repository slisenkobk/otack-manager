import { test, expect } from '@playwright/test';
import fs from 'fs';
import path from 'path';
// CRM C6: pipeline List view + finance strip. Written, not run by the lane — the runner executes it.
const ROOT = path.resolve(__dirname, '../..');
test.describe.configure({ mode: 'serial' });
test.beforeAll(() => {
  fs.rmSync(path.join(ROOT, 'data/app.test.sqlite'), { force: true });
  fs.rmSync(path.join(ROOT, 'data/.schema.test'), { recursive: true, force: true });
});

async function createProject(page, name: string) {
  const res = await page.request.post('/crm/api/board/projects', {
    data: { name, amount: '1000', currency: 'PLN' },
    headers: { 'X-CSRF-Token': await page.locator('meta[name=csrf-token]').getAttribute('content') || '' },
  });
  expect(res.ok()).toBeTruthy();
}

test('admin: switch to list, finance strip, search and filters live in the URL', async ({ page }) => {
  await page.goto('/register');
  await page.fill('input[name=name]', 'Admin');
  await page.fill('input[name=email]', 'admin@crm-list.com');
  await page.fill('input[name=password]', 'password123');
  await page.click('button.submit[type=submit]');
  await expect(page).toHaveURL('/');

  await page.goto('/crm');
  await createProject(page, 'Alpha site');
  await createProject(page, 'Beta shop');
  await page.reload();
  await expect(page.locator('[data-crm-finance]')).toBeVisible();

  await page.click('.crm-viewsw__opt:has-text("List")');
  await expect(page).toHaveURL(/view=list/);
  await expect(page.locator('[data-crm-finance]')).toBeVisible();
  await expect(page.locator('tr[data-row]')).toHaveCount(2);
  await expect(page.locator('th[aria-sort="ascending"]')).toHaveCount(1);

  // toggletip: opens on tap, Esc closes
  const tip = page.locator('[data-tip]').first();
  await tip.click();
  await expect(tip).toHaveAttribute('aria-expanded', 'true');
  await page.keyboard.press('Escape');
  await expect(tip).toHaveAttribute('aria-expanded', 'false');

  // search via URL
  await page.goto('/crm?view=list&q=beta');
  await expect(page.locator('tr[data-row]')).toHaveCount(1);
  await expect(page.locator('tr[data-row]')).toContainText('Beta shop');
  await expect(page.locator('.crm-lf__n')).toHaveText('1');

  // sort via header keeps the filter
  await page.goto('/crm?view=list');
  await page.click('.crm-list__sort:has-text("Project")');
  await expect(page).toHaveURL(/sort=project/);
  await expect(page.locator('th[aria-sort="ascending"]')).toContainText('Project');

  // filters with no hits → Reset
  await page.goto('/crm?view=list&q=nothing-matches');
  await expect(page.locator('.crm-list__empty')).toContainText('Reset');
  await page.click('.crm-list__empty a:has-text("Reset")');
  await expect(page.locator('tr[data-row]')).toHaveCount(2);

  // row click fires crm:open-project; the side panel opens (?project=N), no navigation
  await page.goto('/crm?view=list');
  await page.locator('tr[data-row] .crm-list__name', { hasText: 'Alpha site' }).click();
  await expect(page).toHaveURL(/[?&]project=\d+/);
  await expect(page.locator('.crm-panel-host [data-crm-panel]')).toBeVisible();
});

test('mobile 390: filters panel opens, rows are cards', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('/login');
  await page.fill('input[name=email]', 'admin@crm-list.com');
  await page.fill('input[name=password]', 'password123');
  await page.click('button.submit[type=submit]');
  await page.goto('/crm?view=list');
  await expect(page.locator('.crm-lf__panel')).toBeHidden();
  await page.click('[data-lf-toggle]');
  await expect(page.locator('.crm-lf__panel')).toBeVisible();
  await page.selectOption('select[name=deadline]', 'none');
  await page.click('.crm-lf__done');
  await expect(page).toHaveURL(/deadline=none/);
  await expect(page.locator('td[data-label]').first()).toBeVisible();
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth);
  expect(overflow).toBe(false);
});
