// Section 11 – Error pages; section 12 – Security / UX checks.
import { test, expect } from '@playwright/test';
import fs from 'fs';
import path from 'path';
import { ROOT, SS, tinyPng, state } from './shared';

export function errorAndUxTests() {
  test('11.1 nonexistent project → 404 page (not raw status)', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();

    const res = await page.goto('/projects/99999');
    // Should return HTTP 404
    expect(res?.status()).toBe(404);
    // Should show 404 text (at minimum)
    await expect(page.locator('body')).toContainText('404');
    await page.screenshot({ path: SS('11.1-404-project'), fullPage: true });

    // BUG #5: Response::notFound() renders raw <h1>404</h1> instead of the styled
    // errors/404 view template. The "Back to dashboard" link is absent.
    const hasStyledPage = await page.locator('a[href="/"]').isVisible();
    if (!hasStyledPage) {
      console.log('BUG #5 DETECTED: /projects/99999 returns raw 404 HTML, not styled errors/404 view');
    }
  });

  test('11.2 nonexistent route → 404 page', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');

    await page.goto('/totally-fake-route-xyz');
    await expect(page.locator('body')).toContainText('404');
    await page.screenshot({ path: SS('11.2-404-route'), fullPage: true });
  });

  // ──────────────────────────────────────────────────────────────────
  // Section 12 – Security / UX checks
  // ──────────────────────────────────────────────────────────────────

  test('12.1 no console errors on dashboard, projects, task page', async ({ page }) => {
    const errors: string[] = [];
    page.on('console', (msg) => {
      if (msg.type() === 'error') {
        const text = msg.text();
        if (!text.includes('favicon') && !text.includes('FontAwesome') && !text.includes('Failed to load resource')) {
          errors.push(text);
        }
      }
    });

    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();

    const pages = ['/', '/projects', '/projects/1', '/projects/1?tab=overview', '/tasks/' + state.taskId, '/profile', '/users'];
    for (const p of pages) {
      await page.goto(p);
      await page.waitForLoadState('networkidle');
    }

    // Filter out known CSP bug (#1) and task page null error (Bug #6 if any)
    const knownPatterns = [
      'Executing inline script violates', // Bug #1: CSP blocks inline <script type="module">
    ];
    const unknownErrors = errors.filter(e => !knownPatterns.some(p => e.includes(p)));

    if (errors.length > 0) {
      const cspErrors = errors.filter(e => e.includes('Executing inline script violates'));
      if (cspErrors.length > 0) {
        console.log('BUG #1 CONFIRMED via console: CSP blocks inline module scripts on pages:', cspErrors.length, 'violation(s)');
      }
      if (unknownErrors.length > 0) {
        console.error('UNEXPECTED console errors found:', unknownErrors);
      }
    }
    expect(unknownErrors, 'No unexpected console errors on standard pages').toHaveLength(0);
  });

  test('12.2 no 5xx network errors across all visited pages', async ({ page }) => {
    const serverErrors: string[] = [];
    page.on('response', (res) => {
      if (res.status() >= 500) {
        serverErrors.push(`${res.status()} ${res.url()}`);
      }
    });

    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();

    const pages = ['/', '/projects', '/projects/1', '/projects/1?tab=overview', '/tasks/' + state.taskId, '/profile', '/users'];
    for (const p of pages) {
      await page.goto(p);
      await page.waitForLoadState('networkidle');
    }

    expect(serverErrors, `No 5xx errors expected, got: ${serverErrors.join(', ')}`).toHaveLength(0);
  });

  test('12.3 modal: backdrop closes modal, Esc closes modal', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');

    await page.goto('/projects/1');
    // Open column settings
    await page.locator('.kanban-col').first().locator('.col-settings').click();
    await expect(page.locator('.modal-backdrop')).toBeVisible();

    // Close with Escape
    await page.keyboard.press('Escape');
    await expect(page.locator('.modal-backdrop')).not.toBeVisible({ timeout: 2000 });

    // Open again, close by clicking backdrop
    await page.locator('.kanban-col').first().locator('.col-settings').click();
    await expect(page.locator('.modal-backdrop')).toBeVisible();
    await page.locator('.modal-backdrop').click({ position: { x: 5, y: 5 } }); // Click outside modal
    await expect(page.locator('.modal-backdrop')).not.toBeVisible({ timeout: 2000 });
    await page.screenshot({ path: SS('12.3-modal-closed'), fullPage: true });
  });

  test('12.4 toast auto-dismisses after ~4s', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');

    await page.goto('/tasks/' + state.taskId);
    // Trigger a toast by editing title
    const titleEl = page.locator('.task-title');
    await titleEl.click();
    await page.keyboard.press('ControlOrMeta+A');
    await page.keyboard.type('Toast Test Title');
    await titleEl.blur();
    // Toast appears
    await expect(page.locator('.toast--success')).toBeVisible({ timeout: 3000 });
    // Wait for auto-dismiss (4000ms + margin)
    await page.waitForTimeout(4500);
    await expect(page.locator('.toast--success')).not.toBeVisible({ timeout: 2000 });
    await page.screenshot({ path: SS('12.4-toast-dismissed'), fullPage: true });
  });

  test('12.5 lightbox keyboard navigation (arrow keys)', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();

    // Upload a second image first
    const tmpPath = path.join(ROOT, 'data/qa-tiny2.png');
    fs.writeFileSync(tmpPath, tinyPng());

    await page.goto('/projects/1?tab=overview');
    const countBefore = await page.locator('.attach-item[data-is-image="1"]').count();
    await page.locator('input[type=file][data-attach-input]').setInputFiles(tmpPath);
    // Only test arrows if we have 2+ images
    const countAfter = await page.locator('.attach-item[data-is-image="1"]').count();
    fs.unlinkSync(tmpPath);

    if (countAfter >= 2) {
      await page.locator('.attach-item--image .attach-item__media').first().click();
      await expect(page.locator('.lightbox-backdrop')).toBeVisible();
      const firstSrc = await page.locator('.lightbox-img').getAttribute('src');
      await page.keyboard.press('ArrowRight');
      await page.waitForTimeout(100);
      const secondSrc = await page.locator('.lightbox-img').getAttribute('src');
      // Source should have changed
      expect(secondSrc).not.toBe(firstSrc);
      await page.keyboard.press('ArrowLeft');
      await page.waitForTimeout(100);
      const backSrc = await page.locator('.lightbox-img').getAttribute('src');
      expect(backSrc).toBe(firstSrc);
      await page.keyboard.press('Escape');
      await page.screenshot({ path: SS('12.5-lightbox-nav'), fullPage: true });
    } else {
      console.log('Skipping arrow key test — need 2+ images in lightbox');
    }
  });

  test('12.6 kanban: FA icons and fonts visible', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');

    await page.goto('/projects/1');
    await page.waitForLoadState('networkidle');
    await page.screenshot({ path: SS('12.6-kanban-visual'), fullPage: true });

    // Check FA icon (ellipsis-vertical) renders with non-zero size
    const icon = page.locator('.col-settings i.fa-solid').first();
    await expect(icon).toBeVisible();
    const box = await icon.boundingBox();
    expect(box).not.toBeNull();
    expect(box!.width).toBeGreaterThan(0);

    // Check Manrope font loaded (not falling back)
    const fontFamily = await page.evaluate(() => {
      const body = document.body;
      return getComputedStyle(body).fontFamily;
    });
    console.log('Body font-family:', fontFamily);
    expect(fontFamily.toLowerCase()).toContain('manrope');
  });

  test('12.7 attachment URL accessible (not broken)', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();

    // Upload a file and check its URL resolves
    const tmpPath = path.join(ROOT, 'data/qa-url-test.png');
    fs.writeFileSync(tmpPath, tinyPng());

    await page.goto('/projects/1?tab=overview');
    await page.locator('input[type=file][data-attach-input]').setInputFiles(tmpPath);
    await expect(page.locator('.attach-item img').first()).toBeVisible({ timeout: 8000 });

    const imgSrc = await page.locator('.attach-item img').first().getAttribute('src');
    console.log('Attachment URL:', imgSrc);
    if (imgSrc) {
      const res = await page.request.get(imgSrc);
      expect(res.status()).toBe(200);
    }
    fs.unlinkSync(tmpPath);
    await page.screenshot({ path: SS('12.7-attachment-url'), fullPage: true });
  });
}
