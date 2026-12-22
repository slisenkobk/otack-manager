// Helpers of the visual audit (see ../visual-audit.spec.ts).
import { expect, Page } from '@playwright/test';
import fs from 'fs';
import path from 'path';

export const ROOT = path.resolve(__dirname, '../../..');
export const SS_DIR = path.join(ROOT, 'test-results/visual');

// ── Helpers ──────────────────────────────────────────────────────

export async function ss(page: Page, name: string) {
  fs.mkdirSync(SS_DIR, { recursive: true });
  await page.waitForLoadState('networkidle');
  await page.waitForTimeout(500);
  await page.screenshot({ path: path.join(SS_DIR, name), fullPage: true });
}

export async function registerAdmin(page: Page) {
  await page.goto('/register');
  await page.fill('input[name=name]', 'Alice Admin');
  await page.fill('input[name=email]', 'alice@u.com');
  await page.fill('input[name=password]', 'password123');
  await page.locator('button.submit[type=submit], button.submit').first().click();
  await page.waitForURL('/');
}

export async function loginAs(page: Page, email: string, password: string) {
  await page.goto('/login');
  await page.fill('input[name=email]', email);
  await page.fill('input[name=password]', password);
  await page.locator('button.submit[type=submit], button.submit').first().click();
  await expect(page).toHaveURL('/');
}

export async function createProject(page: Page, name: string, description: string = '') {
  // /projects/new is gone — project creation is now a UI.modal() opened from
  // the [data-action="new-project"] trigger on the /projects index. The
  // modal posts JSON and navigates to /projects/{id}?tab=overview.
  await page.goto('/projects');
  await page.click('[data-action="new-project"]');
  const modal = page.locator('.modal').last();
  await modal.waitFor({ state: 'visible' });
  await modal.locator('input.input').first().fill(name);
  if (description) {
    try {
      await page.waitForSelector('.ql-editor', { timeout: 3000 }).catch(() => {});
      const ed = modal.locator('.ql-editor').first();
      if (await ed.count()) { await ed.fill(description); await page.waitForTimeout(150); }
    } catch {}
  }
  await Promise.all([
    page.waitForURL(/\/projects\/\d+/),
    modal.locator('button.submit').click(),
  ]);
  const m = page.url().match(/\/projects\/(\d+)/);
  return m ? parseInt(m[1]) : 1;
}

export async function quickAddTaskInCol(col: ReturnType<Page['locator']>, title: string) {
  // An empty column next to filled ones is a narrow strip: open it first.
  const strip = col.locator('[data-strip]');
  if (await strip.isVisible()) await strip.click();
  // If form is hidden, click trigger to open it
  const trigger = col.locator('[data-quickadd-trigger]').first();
  const triggerHidden = await trigger.isHidden();
  if (!triggerHidden) {
    await trigger.click();
  }
  const input = col.locator('input[name=title]').first();
  await input.fill(title);
  const countBefore = await col.locator('.kanban-card').count();
  await input.press('Enter');
  // Wait for the new card to appear
  await col.locator('.kanban-card').nth(countBefore).waitFor({ timeout: 5000 });
}
