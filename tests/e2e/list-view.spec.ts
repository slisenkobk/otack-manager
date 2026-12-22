import { test, expect, type Page } from '@playwright/test';
import fs from 'fs';
import path from 'path';

// Cards / List switch, the type tabs of /forms, and the page entrance.
const ROOT = path.resolve(__dirname, '../..');
test.describe.configure({ mode: 'serial' });

test.beforeAll(() => {
  fs.rmSync(path.join(ROOT, 'data/app.test.sqlite'), { force: true });
  fs.rmSync(path.join(ROOT, 'data/.schema.test'), { recursive: true, force: true });
});

async function login(page: Page) {
  await page.goto('/login');
  await page.fill('input[name=email]', 'admin@panel.com');
  await page.fill('input[name=password]', 'password123');
  await page.click('button.submit[type=submit]');
  await expect(page).toHaveURL('/');
}

async function createForm(page: Page, title: string, kind: 'form' | 'quiz') {
  // The URL changes before the new page is parsed.
  await page.locator('meta[name=csrf-token]').waitFor({ state: 'attached' });
  const status = await page.evaluate(async ([t, k]) => {
    const csrf = document.querySelector<HTMLMetaElement>('meta[name=csrf-token]')!.content;
    const r = await fetch('/forms', {
      method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
      body: JSON.stringify({ title: t, kind: k, fields: [{ key: 'a', type: 'text', label: 'A', required: false }] }),
    });
    return r.status;
  }, [title, kind] as const);
  expect(status).toBe(200);
}

test('forms: type tabs filter, the view is remembered, a row opens and deletes', async ({ page }) => {
  await page.goto('/register');
  await page.fill('input[name=name]', 'Admin');
  await page.fill('input[name=email]', 'admin@panel.com');
  await page.fill('input[name=password]', 'password123');
  await page.click('button.submit[type=submit]');
  await expect(page).toHaveURL('/');
  await createForm(page, 'LV plain form', 'form');
  await createForm(page, 'LV quiz', 'quiz');

  await page.goto('/forms?q=LV');
  await expect(page.locator('.card[data-form-id]')).toHaveCount(2);
  await page.locator('.project-tab').nth(2).click();
  await expect(page.locator('.card[data-form-id]')).toHaveCount(1);
  await expect(page.locator('.card[data-form-id]')).toContainText('LV quiz');

  await page.locator('.pl-viewsw__opt').first().click();
  const rows = page.locator('tr[data-form-id]');
  await expect(rows).toHaveCount(1);
  await page.goto('/forms?q=LV');           // no ?view=: the cookie decides
  await expect(rows).toHaveCount(2);

  await page.setViewportSize({ width: 390, height: 800 });
  expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(0);
  await page.setViewportSize({ width: 1280, height: 800 });

  const quiz = rows.filter({ hasText: 'LV quiz' });
  await quiz.locator('[data-action=delete-form]').click();
  await page.locator('.modal-actions button').last().click();
  await expect(rows).toHaveCount(1);
  await expect(page.locator('.project-tab__count')).toHaveText(['1', '1', '0']);
  await rows.first().locator('.ll-col-date').click();
  await expect(page).toHaveURL(/\/forms\/\d+$/);
});

test('page entrance plays once and leaves no animation behind; off for reduced motion', async ({ page }) => {
  await login(page);
  const rising = () => page.evaluate(() => document.getAnimations().filter(a => (a as CSSAnimation).animationName === 'rise').length);
  await page.goto('/users');
  await expect(page.locator('.body-wrap')).not.toHaveClass(/is-entering/);
  expect(await rising()).toBe(0);
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.goto('/users', { waitUntil: 'domcontentloaded' });
  expect(await rising()).toBe(0);
});

test('toolbar controls share one height: 40 on desktop, 44 on touch widths', async ({ page }) => {
  await login(page);
  const odd = (h: number) => page.evaluate(want => {
    const sel = '.pl-bar > .search-field, .pl-viewsw, .pl-filter > summary, .crm-bar .btn, .crm-viewsw, .page-actions .btn, .page-actions .search-field, .page-head__btn, .project-tabs--inline .project-tab, .custom-select--compact .custom-select__btn';
    return [...document.querySelectorAll<HTMLElement>(sel)]
      .filter(e => e.offsetHeight > 0 && e.offsetHeight !== want).map(e => e.className + ' ' + e.offsetHeight);
  }, h);
  for (const [width, height] of [[1440, 40], [768, 44]]) {
    await page.setViewportSize({ width, height: 800 });
    for (const url of ['/projects', '/crm', '/crm/clients', '/forms', '/forms-data', '/polls', '/links', '/users', '/admin/settings']) {
      await page.goto(url);
      expect(await odd(height), `${url} at ${width}`).toEqual([]);
    }
  }
});
