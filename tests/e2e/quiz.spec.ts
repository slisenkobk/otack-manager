import { test, expect, Page, Locator } from '@playwright/test';
import fs from 'fs';
import path from 'path';

const ROOT = path.resolve(__dirname, '../..');
test.describe.configure({ mode: 'serial' });
test.beforeAll(() => {
  fs.rmSync(path.join(ROOT, 'data/app.test.sqlite'), { force: true });
  fs.rmSync(path.join(ROOT, 'data/.schema.test'), { recursive: true, force: true });
});

const QUIZ_TITLE = 'Site estimate quiz';
const PROMO_CODE = 'QUIZ-SENTINEL-15';
const PROMO_LABEL = 'Your discount code';

// The key change re-renders nothing, but conditions read it on `change`.
async function fillField(card: Locator, label: string, key: string, type?: string) {
  await card.locator('[data-field-label]').fill(label);
  await card.locator('input[data-focus$=":key"]').fill(key);
  await card.locator('input[data-focus$=":key"]').press('Tab');
  if (type) await card.locator('select[data-focus$=":type"]').selectOption(type);
}

async function expectStep(page: Page, title: string) {
  await expect(page.locator('.pf-step.is-on h2')).toHaveText(title);
}

test('quiz: two steps + contacts, conditional field, promo code only after sending', async ({ page, browser }) => {
  await page.goto('/register');
  await page.fill('input[name=name]', 'Admin');
  await page.fill('input[name=email]', 'admin@quiz.test');
  await page.fill('input[name=password]', 'password123');
  await page.click('button.submit[type=submit]');
  await expect(page).toHaveURL('/');

  // ── build ──
  await page.goto('/forms/new?kind=quiz');
  await page.fill('input[data-form-title]', QUIZ_TITLE);

  const steps = page.locator('[data-step-card]:not(.step-card--contact)');
  await expect(page.locator('.step-card--contact')).toHaveCount(1);
  while (await steps.count() < 2) {
    await page.locator('.builder-toolbar [data-action=add-step]').click();
  }
  await expect(steps).toHaveCount(2);
  const first = steps.nth(0);
  const second = steps.nth(1);
  await first.locator('.step-card__title').fill('Project');
  await second.locator('.step-card__title').fill('Budget');

  const firstCards = first.locator('.field-card');
  while (await firstCards.count() < 2) await first.locator('.step-card__add').click();
  await fillField(firstCards.nth(0), 'What do you need?', 'need', 'radio');
  const options = firstCards.nth(0).locator('textarea[data-focus$=":options"]');
  await options.fill('Website\nShop');
  await options.blur();
  await fillField(firstCards.nth(1), 'How many products?', 'products');
  await firstCards.nth(1).locator('select[data-focus$=":when"]').selectOption('need');
  await firstCards.nth(1).locator('select[data-focus$=":option"]').selectOption('Shop');

  const secondCards = second.locator('.field-card');
  while (await secondCards.count() < 1) await second.locator('.step-card__add').click();
  await fillField(secondCards.nth(0), 'Your budget', 'budget');

  await page.fill('input[data-promo-label]', PROMO_LABEL);
  await page.fill('input[data-promo-code]', PROMO_CODE);
  await page.click('button[data-action=save-form]');
  await expect(page).toHaveURL(/\/forms\/\d+$/);

  const publicUrl = (await page.locator('[data-public-url-text]').textContent())!.trim();
  const hash = publicUrl.match(/\/f\/([A-Za-z0-9_-]+)$/)![1];

  // ── answer as an anonymous visitor ──
  const ctx = await browser.newContext();
  const visitor = await ctx.newPage();
  const response = await visitor.goto('/f/' + hash);
  // Neither the served markup nor the rendered page may carry the code.
  expect(await response!.text()).not.toContain(PROMO_CODE);
  expect(await visitor.content()).not.toContain(PROMO_CODE);
  const openedAt = Date.now();

  await expectStep(visitor, 'Project');
  const products = visitor.locator('input[name=products]');
  await expect(products).toBeDisabled();
  await visitor.locator('.pf-tile', { hasText: 'Website' }).click();
  await expect(products).toBeDisabled();
  await visitor.locator('.pf-tile', { hasText: 'Shop' }).click();
  await expect(products).toBeEnabled();
  await products.fill('120');
  await visitor.click('.pf-next');

  await expectStep(visitor, 'Budget');
  await visitor.fill('input[name=budget]', '5000');
  await visitor.click('.pf-next');

  await expect(visitor.locator('.pf-count')).toContainText('3');
  await visitor.fill('input[name=name]', 'Quiz Visitor');
  await visitor.fill('input[name=email]', 'visitor@quiz.test');
  await visitor.fill('input[name=phone]', '+48 600 100 200');
  // The time-trap treats a form sent within 2 s of opening as a bot.
  await visitor.waitForTimeout(Math.max(0, 2500 - (Date.now() - openedAt)));
  await visitor.click('.pf-next');

  const thanks = visitor.locator('[data-pf-thanks]');
  await expect(thanks.locator('.pf-code strong')).toHaveText(PROMO_CODE);
  await expect(thanks).toContainText(PROMO_LABEL);
  await ctx.close();

  // ── the submission is stored ──
  await page.goto('/forms-data');
  const rows = page.locator('a.card[href^="/forms-data/"]');
  await expect(rows).toHaveCount(1);
  await expect(rows.first()).toContainText(QUIZ_TITLE);
  await rows.first().click();
  const answers = page.locator('.submission-answers').first();
  for (const value of ['Shop', '120', '5000', 'Quiz Visitor', 'visitor@quiz.test', '+48 600 100 200']) {
    await expect(answers).toContainText(value);
  }
});
