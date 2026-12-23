import { test, expect } from '@playwright/test';
import fs from 'fs';
import path from 'path';

// `[text](https://…)` in a question: a link on the public page, plain text elsewhere.
const ROOT = path.resolve(__dirname, '../..');

test('a question links a product name; answers show it without markup', async ({ page }) => {
  fs.rmSync(path.join(ROOT, 'data/app.test.sqlite'), { force: true });
  fs.rmSync(path.join(ROOT, 'data/.schema.test'), { recursive: true, force: true });
  await page.goto('/register');
  await page.fill('input[name=name]', 'Admin');
  await page.fill('input[name=email]', 'admin@panel.com');
  await page.fill('input[name=password]', 'password123');
  await page.click('button.submit[type=submit]');
  await expect(page).toHaveURL('/');

  await page.goto('/forms/new');
  await page.locator('[data-form-title], input[name=title]').first().fill('Linked form');
  await page.locator('[data-action=add-field]:visible').click();
  await page.locator('[data-field-label]').first().fill('Do you know [Otack Studio](https://studio.example.com/)?');
  await page.click('[data-action=save-form]');
  await expect(page).toHaveURL(/\/forms\/\d+$/);
  await expect(page.locator('[data-field-label]').first()).toHaveValue('Do you know [Otack Studio](https://studio.example.com/)?');

  await page.goto('/forms');
  await page.goto((await page.locator('[data-url*="/f/"]').first().getAttribute('data-url'))!);
  const link = page.locator('.pf-label a');
  await expect(link).toHaveText('Otack Studio');
  await expect(link).toHaveAttribute('href', 'https://studio.example.com/');
  await expect(link).toHaveAttribute('target', '_blank');
  await expect(page.locator('.pf-label')).toContainText('Do you know Otack Studio?');

  await page.locator('.pf-input').first().fill('Yes');
  await page.waitForTimeout(2100); // a form sent sooner is taken for a bot
  await page.locator('form button[type=submit]:visible').click();
  await expect(page.locator('dt')).toHaveText('Do you know Otack Studio?');

  await page.goto('/forms-data/1');
  await expect(page.locator('.submission-answers__label')).toHaveText('Do you know Otack Studio?');
});
