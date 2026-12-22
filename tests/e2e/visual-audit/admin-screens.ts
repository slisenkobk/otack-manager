// Users, tags, profile, 404, modal and toast.
import { test, expect, Page } from '@playwright/test';
import fs from 'fs';
import path from 'path';
import { SS_DIR, ss, loginAs } from './shared';

export function adminScreenTests() {
  // ── Users page ─────────────────────────────────────────────────

  test('15-users-admin.png', async ({ page }) => {
    await loginAs(page, 'alice@u.com', 'password123');
    await page.goto('/users');
    await page.waitForLoadState('networkidle');
    await ss(page, '15-users-admin.png');

    // Check for pending user (Bob) in the list
    const pageContent = await page.textContent('body');
    const hasBob = pageContent?.includes('Bob') || pageContent?.includes('bob@u.com');
    console.log('Bob visible in users list:', hasBob);
  });

  // ── Admin tags ─────────────────────────────────────────────────

  test('16-admin-tags.png', async ({ page }) => {
    await loginAs(page, 'alice@u.com', 'password123');
    await page.goto('/admin/tags');
    await page.waitForLoadState('networkidle');
    await ss(page, '16-admin-tags.png');

    // Tag counts
    const tagItems = page.locator('[data-tag-id]');
    const tagCount = await tagItems.count();
    console.log('Tags visible in admin:', tagCount);

    // Rename uses contenteditable .tag-name
    const renameEl = page.locator('.tag-name[contenteditable]').first();
    const renameVisible = await renameEl.isVisible().catch(() => false);
    console.log('Contenteditable rename field visible:', renameVisible);

    // Delete button
    const deleteBtn = page.locator('[data-action="delete-tag"]').first();
    const deleteBtnVisible = await deleteBtn.isVisible().catch(() => false);
    console.log('Delete tag button visible:', deleteBtnVisible);
  });

  // ── Profile ────────────────────────────────────────────────────

  test('17-profile.png', async ({ page }) => {
    await loginAs(page, 'alice@u.com', 'password123');
    await page.goto('/profile');
    await page.waitForLoadState('networkidle');
    await ss(page, '17-profile.png');

    // Bucket 1: avatar opens dropdown with /profile link
    await page.goto('/');
    await page.waitForLoadState('networkidle');
    await page.locator('[data-user-menu-toggle]').click();
    const profileLink = page.locator('.user-menu__item[href="/profile"]');
    await expect(profileLink).toBeVisible();
    const href = await profileLink.getAttribute('href');
    console.log('Profile link href:', href);
    expect(href).toBe('/profile');
  });

  // ── 404 ────────────────────────────────────────────────────────

  test('18-404.png', async ({ page }) => {
    await loginAs(page, 'alice@u.com', 'password123');
    await page.goto('/projects/99999');
    await page.waitForLoadState('networkidle');
    await ss(page, '18-404.png');

    // Should show styled 404 page, not a raw error
    const body = await page.textContent('body');
    const hasNotFound = body?.includes('404') || body?.includes('not found') || body?.includes('Not Found');
    console.log('404 page rendered:', hasNotFound);
    expect(hasNotFound).toBe(true);
  });

  // ── Modal confirm ───────────────────────────────────────────────

  test('19-modal-confirm.png', async ({ page }) => {
    await loginAs(page, 'alice@u.com', 'password123');
    await page.goto('/users');
    await page.waitForLoadState('networkidle');

    // Approve Bob first (if pending) and wait for the automatic page reload (600ms timer)
    const approveBtns = page.locator('[data-action="approve"]');
    if (await approveBtns.count() > 0) {
      await approveBtns.first().click();
      // users.js calls location.reload() after 600ms — wait for navigation event
      await page.waitForNavigation({ timeout: 3000 }).catch(() => {});
      await page.waitForLoadState('networkidle');
      await page.waitForTimeout(300); // settle DOM
    }

    // Now trigger a confirm modal via Delete button — no pending reload timer.
    // Delete lives in the row's "…" menu, so open it first.
    const deleteRow = page.locator('tr[data-user-id]').filter({ has: page.locator('[data-action="delete"]') }).first();
    if (await deleteRow.count()) await deleteRow.locator('[data-row-menu] summary').click();
    const deleteBtn = page.locator('[data-action="delete"]').first();

    if (await deleteBtn.isVisible()) {
      // Click delete — triggers UI.confirm which opens .modal-backdrop
      await deleteBtn.click();
      const modal = page.locator('.modal-backdrop').first();
      await modal.waitFor({ state: 'visible', timeout: 3000 }).catch(() => {});
      // Wait for fade-in animation to complete (--duration: 150ms)
      await page.waitForTimeout(300);
      const modalVisible = await modal.isVisible().catch(() => false);
      console.log('Confirm modal visible after delete click:', modalVisible);
      fs.mkdirSync(SS_DIR, { recursive: true });
      await page.screenshot({ path: path.join(SS_DIR, '19-modal-confirm.png'), fullPage: false });
      // Close modal without confirming (Esc)
      await page.keyboard.press('Escape');
      await page.waitForTimeout(200);
    } else {
      console.log('No delete button found (Bob may be self), capturing users page');
      await ss(page, '19-modal-confirm.png');
    }
  });

  // ── Toast success ───────────────────────────────────────────────

  test('20-toast-success.png — trigger a success toast', async ({ page }) => {
    await loginAs(page, 'alice@u.com', 'password123');
    await page.goto('/profile');
    await page.waitForLoadState('networkidle');

    // Change name to trigger a save+toast (inline flash, not JS toast)
    const nameInput = page.locator('input[name=name]').first();
    await nameInput.fill('Alice Updated');
    // Use the specific submit inside the name form
    const nameForm = page.locator('form[action="/profile"]').first();
    await nameForm.locator('button.submit[type=submit]').first().click();
    // Wait for redirect back to /profile
    await page.waitForURL('/profile', { timeout: 5000 }).catch(() => {});
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(300);

    // Look for inline success toast or JS toast
    const toast = page.locator('.toast--success, .toast, [role="status"]').first();
    const toastVisible = await toast.isVisible().catch(() => false);
    console.log('Toast/success visible after save:', toastVisible);
    const pageBody = await page.textContent('body').catch(() => '');
    console.log('Page has "Name updated":', pageBody?.includes('Name updated'));
    await ss(page, '20-toast-success.png');
  });
}
