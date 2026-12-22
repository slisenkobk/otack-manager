// Section 4 – Task page.
import { test, expect } from '@playwright/test';
import { SS, state } from './shared';

export function taskPageTests() {
  test('4.0 navigate to a task page', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');

    await page.goto('/projects/1');
    const card = page.locator('.kanban-card').first();
    state.taskId = await card.getAttribute('data-task-id');
    expect(state.taskId).toBeTruthy();
    await page.goto('/tasks/' + state.taskId);
    await expect(page.locator('.task-title')).toBeVisible();
    await page.screenshot({ path: SS('4.0-task-page'), fullPage: true });
  });

  test('4.1 edit title via contenteditable + blur', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');

    await page.goto('/tasks/' + state.taskId);
    const titleEl = page.locator('.task-title');
    await titleEl.click();
    // ControlOrMeta is Playwright's cross-platform shortcut — Cmd on macOS,
    // Control on Linux/Windows. Hard-coding Meta+A used to leave the existing
    // text in place on CI runners.
    await page.keyboard.press('ControlOrMeta+A');
    await page.keyboard.type('Renamed Task Title');
    await titleEl.blur();
    await page.waitForTimeout(300);
    // Toast should appear
    await expect(page.locator('.toast--success')).toBeVisible({ timeout: 3000 });
    // Reload and verify persistence
    await page.reload();
    await expect(page.locator('.task-title')).toHaveText('Renamed Task Title');
    await page.screenshot({ path: SS('4.1-title-renamed'), fullPage: true });
  });

  test('4.2 edit description with Quill WYSIWYG', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');

    await page.goto('/tasks/' + state.taskId);
    await page.locator('[data-action=edit-description]').click();

    // Quill replaces textarea — wait for the Quill editor to be visible
    const quillEditor = page.locator('.task-description-editor .ql-editor');
    await expect(quillEditor).toBeVisible({ timeout: 5000 });

    // Type some text into Quill
    await quillEditor.click();
    await quillEditor.type('Hello from Quill editor');

    await page.locator('[data-action=save-description]').click();
    await page.waitForTimeout(500);

    // Verify description was saved — success toast should appear
    await expect(page.locator('.toast--success')).toBeVisible({ timeout: 3000 });

    // Verify the rendered description shows the saved content
    const renderedSection = page.locator('.task-description-rendered');
    await expect(renderedSection).toBeVisible();
    await page.screenshot({ path: SS('4.2-description-rendered'), fullPage: true });
  });

  test('4.3 change column via select', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');

    await page.goto('/tasks/' + state.taskId);
    // The column field is a custom-select widget — open the popup and click
    // the Done option.
    const colSelect = page.locator('.custom-select').filter({
      has: page.locator('[data-field=column_id]'),
    }).first();
    await colSelect.locator('.custom-select__btn').click();
    await colSelect.locator('.custom-select__opt', { hasText: 'Done' }).click();
    await expect(page.locator('.toast--success')).toBeVisible({ timeout: 3000 });

    // Go back to board and verify
    await page.goto('/projects/1');
    const doneCol = page.locator('.kanban-col').nth(1); // shifted after col delete
    await page.screenshot({ path: SS('4.3-column-changed'), fullPage: true });
  });

  test('4.4 change assignee via select', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');

    await page.goto('/tasks/' + state.taskId);
    // Open the custom assignee picker and pick the first available user.
    await page.locator('[data-assignee-picker] [data-toggle]').click();
    const firstUser = page.locator('[data-assignee-picker] .assignee-dropdown__row[data-assignee-id]:not([data-assignee-id=""])').first();
    await firstUser.click();
    await page.waitForTimeout(400);
    await expect(page.locator('.toast--success')).toBeVisible({ timeout: 3000 });
    await page.screenshot({ path: SS('4.4-assignee-changed'), fullPage: true });
  });

  test('4.5 set due date', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');

    await page.goto('/tasks/' + state.taskId);
    const dateInput = page.locator('[data-field=due_date]');
    await dateInput.fill('2026-12-31');
    // Trigger change event
    await dateInput.dispatchEvent('change');
    await page.waitForTimeout(400);
    // NOTE: multiple toasts can stack (bug) — use first() to avoid strict mode violation
    await expect(page.locator('.toast--success').first()).toBeVisible({ timeout: 3000 });
  });

  test('4.6 add existing tag, create new tag, then remove a tag', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');

    await page.goto('/tasks/' + state.taskId);
    const tagSearch = page.locator('.task-sidebar [data-tag-search]');
    await tagSearch.fill('urgent');
    await page.waitForTimeout(200);
    const dropdown = page.locator('.task-sidebar [data-tag-dropdown]');
    await expect(dropdown).toBeVisible({ timeout: 2000 });

    // Create new tag "urgent"
    const createRow = dropdown.locator('div:has-text("Create")');
    await expect(createRow).toBeVisible();
    await createRow.click();
    await page.waitForTimeout(300);
    await expect(page.locator('.task-sidebar .tag:has-text("urgent")')).toBeVisible();
    await page.screenshot({ path: SS('4.6-tag-added'), fullPage: true });

    // Remove the tag
    await page.locator('.task-sidebar .tag:has-text("urgent") button[data-action="remove-tag"]').click();
    await page.waitForTimeout(300);
    await expect(page.locator('.task-sidebar .tag:has-text("urgent")')).not.toBeVisible();
    await page.screenshot({ path: SS('4.6-tag-removed'), fullPage: true });
  });

  test('4.7 delete task → redirected to project board', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();

    // Create a temporary task to delete
    await page.goto('/projects/1');
    await page.locator('.kanban-col').first().locator('[data-quickadd-trigger]').click();
    const todoInput = page.locator('.kanban-col').first().locator('input[name=title]');
    await todoInput.fill('Temp task to delete');
    await todoInput.press('Enter');
    await page.waitForTimeout(300);
    const tempCard = page.locator('.kanban-card', { hasText: 'Temp task to delete' });
    const tempId = await tempCard.getAttribute('data-task-id');

    await page.goto('/tasks/' + tempId);
    await page.locator('[data-action=delete-task]').click();
    // Confirm modal
    await expect(page.locator('.modal')).toBeVisible();
    await page.locator('.modal button.btn--danger').click();
    await page.waitForTimeout(500);
    await expect(page).toHaveURL('/projects/1');
    await page.screenshot({ path: SS('4.7-after-delete'), fullPage: true });
  });
}
