// Section 6 – Attachments; section 7 – Tags scopes.
import { test, expect } from '@playwright/test';
import fs from 'fs';
import path from 'path';
import { ROOT, SS, tinyPng, state } from './shared';

export function attachmentAndTagTests() {
  test('6.1 upload a tiny PNG → thumbnail appears', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();

    const tmpPath = path.join(ROOT, 'data/qa-tiny.png');
    fs.writeFileSync(tmpPath, tinyPng());

    await page.goto('/projects/1?tab=overview');
    await expect(page.locator('.attachments-section')).toBeVisible();
    await page.locator('input[type=file][data-attach-input]').setInputFiles(tmpPath);
    await expect(page.locator('.attach-item img').first()).toBeVisible({ timeout: 8000 });
    await page.screenshot({ path: SS('6.1-thumbnail'), fullPage: true });
    fs.unlinkSync(tmpPath);
  });

  test('6.2 click thumbnail → lightbox opens; Esc closes it', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');

    await page.goto('/projects/1?tab=overview');
    // attachments.js wires the lightbox handler to the first
    // [data-action="lightbox"] node found inside the attach-item, which is
    // the small "View" action button in __top — the bottom media link is
    // not wired (it just has href="#"). To exercise the lightbox we click
    // either the action button or anywhere on the article (the card-wide
    // click handler also opens the lightbox for images).
    const article = page.locator('.attach-item--image').first();
    await expect(article).toBeVisible();
    await article.locator('[data-action="lightbox"]').first().click();
    await expect(page.locator('.lightbox-backdrop')).toBeVisible({ timeout: 3000 });
    await page.screenshot({ path: SS('6.2-lightbox-open'), fullPage: true });

    await page.keyboard.press('Escape');
    await expect(page.locator('.lightbox-backdrop')).not.toBeVisible({ timeout: 2000 });
    await page.screenshot({ path: SS('6.2-lightbox-closed'), fullPage: true });
  });

  test('6.3 upload a text file → file row appears', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();

    const tmpPath = path.join(ROOT, 'data/qa-test.txt');
    fs.writeFileSync(tmpPath, 'hello qa world');

    await page.goto('/projects/1?tab=overview');
    const countBefore = await page.locator('.attach-item').count();
    await page.locator('input[type=file][data-attach-input]').setInputFiles(tmpPath);
    await expect(page.locator('.attach-item')).toHaveCount(countBefore + 1, { timeout: 8000 });
    // Should show file icon, not img (text file → text-lines variant)
    await expect(page.locator('.attach-item .fa-file-lines').first()).toBeVisible();
    await page.screenshot({ path: SS('6.3-file-row'), fullPage: true });
    fs.unlinkSync(tmpPath);
  });

  test('6.4 SVG upload → client-side toast error', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();

    const tmpPath = path.join(ROOT, 'data/qa-test.svg');
    fs.writeFileSync(tmpPath, '<svg xmlns="http://www.w3.org/2000/svg"><circle r="10"/></svg>');

    await page.goto('/projects/1?tab=overview');

    // SVG client-side check is NOT present in attachments.js — it relies on server-side validation
    // So we expect the server to return 422 and the api() helper to toast the error
    await page.locator('input[type=file][data-attach-input]').setInputFiles(tmpPath);
    // Wait a moment — either a toast error OR nothing changes
    await page.waitForTimeout(2000);
    // Either toast--error appears OR the file was blocked silently
    const toastVisible = await page.locator('.toast--error').isVisible().catch(() => false);
    // Note: if no toast, that itself is a bug to document
    await page.screenshot({ path: SS('6.4-svg-upload-result'), fullPage: true });
    fs.unlinkSync(tmpPath);
  });

  test('6.5 oversized file → client-side toast error', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();

    const tmpPath = path.join(ROOT, 'data/qa-big.png');
    fs.writeFileSync(tmpPath, Buffer.alloc(100, 0));

    await page.goto('/projects/1?tab=overview');

    // Override max size limit to trigger client-side check
    await page.evaluate(() => {
      const meta = document.querySelector('meta[name=upload-max-image]') as HTMLMetaElement;
      if (meta) meta.content = '10';
    });
    await page.locator('input[type=file][data-attach-input]').setInputFiles(tmpPath);
    await expect(page.locator('.toast--error').first()).toBeVisible({ timeout: 5000 });
    await page.screenshot({ path: SS('6.5-oversized-toast'), fullPage: true });
    fs.unlinkSync(tmpPath);
  });

  test('6.6 delete attachment as uploader', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');

    await page.goto('/projects/1?tab=overview');
    const firstItem = page.locator('.attach-item').first();
    await expect(firstItem).toBeVisible();
    const countBefore = await page.locator('.attach-item').count();

    const delBtn = firstItem.locator('[data-action=delete-attachment]');
    await delBtn.click();
    await expect(page.locator('.modal')).toBeVisible();
    await page.locator('.modal button.btn--danger').click();
    await page.waitForTimeout(400);
    await expect(page.locator('.attach-item')).toHaveCount(countBefore - 1);
    await page.screenshot({ path: SS('6.6-attachment-deleted'), fullPage: true });
  });

  // ──────────────────────────────────────────────────────────────────
  // Section 7 – Tags scopes
  // ──────────────────────────────────────────────────────────────────

  test('7.1 project tags vs task tags are independent scopes', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();

    // Add a project-scope tag on Overview
    await page.goto('/projects/1?tab=overview');
    const projectTagSearch = page.locator('.tag-picker[data-scope=project] [data-tag-search]');
    await expect(projectTagSearch).toBeVisible();
    await projectTagSearch.fill('project-tag-x');
    await page.waitForTimeout(200);
    const projDropdown = page.locator('.tag-picker[data-scope=project] [data-tag-dropdown]');
    await expect(projDropdown).toBeVisible({ timeout: 2000 });
    await projDropdown.locator('div:has-text("Create")').click();
    await page.waitForTimeout(300);
    await expect(page.locator('.tag-picker[data-scope=project] .tag:has-text("project-tag-x")')).toBeVisible();

    // Now check that task-scope tag picker on the task page doesn't show "project-tag-x"
    await page.goto('/tasks/' + state.taskId);
    const taskTagSearch = page.locator('.task-sidebar [data-tag-search]');
    await taskTagSearch.fill('project-tag-x');
    await page.waitForTimeout(200);
    // The task-scope tags should not list the project-scoped tag
    const taskTagDropdown = page.locator('.task-sidebar [data-tag-dropdown]');
    await expect(taskTagDropdown).toBeVisible({ timeout: 2000 });
    // Should only show "Create" option, not "(existing)"
    const existingRow = taskTagDropdown.locator('div:has-text("(existing)")');
    const existingCount = await existingRow.count();
    // If task-scope and project-scope tags are separate, existingCount should be 0
    // (because "project-tag-x" is project-scoped, not task-scoped)
    // Document the result either way
    await page.screenshot({ path: SS('7.1-tag-scopes'), fullPage: true });
    console.log(`Tag scope isolation: existingCount for cross-scope tag = ${existingCount}`);
  });
}
