// Section 3 – Kanban.
import { test, expect } from '@playwright/test';
import { SS } from './shared';

export function kanbanTests() {
  test('3.1 quick-add 3 tasks in To Do', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');

    await page.goto('/projects/1');
    const firstCol = page.locator('.kanban-col').first();
    const trigger = firstCol.locator('[data-quickadd-trigger]');
    const todoInput = firstCol.locator('input[name=title]');

    // Quick-add folds back after each submit; re-trigger between adds.
    await trigger.click();
    await todoInput.fill('QA Task One');
    await todoInput.press('Enter');
    await expect(firstCol.locator('.kanban-card')).toHaveCount(1);

    await trigger.click();
    await todoInput.fill('QA Task Two');
    await todoInput.press('Enter');
    await expect(firstCol.locator('.kanban-card')).toHaveCount(2);

    await trigger.click();
    await todoInput.fill('QA Task Three');
    await todoInput.press('Enter');
    await expect(firstCol.locator('.kanban-card')).toHaveCount(3);

    await page.screenshot({ path: SS('3.1-tasks-added'), fullPage: true });
  });

  test('3.2 drag task from To Do to In Progress (and verify reload persistence)', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');

    await page.goto('/projects/1');
    const card = page.locator('.kanban-card', { hasText: 'QA Task One' });
    // In Progress is empty, so it is a narrow strip: drop onto the column itself.
    const inProgressCol = page.locator('.kanban-col').nth(1);
    await expect(inProgressCol).toHaveClass(/is-strip/);

    const cardBox = await card.boundingBox();
    const targetBox = await inProgressCol.boundingBox();

    if (cardBox && targetBox) {
      const startX = cardBox.x + cardBox.width / 2;
      const startY = cardBox.y + cardBox.height / 2;
      const endX = targetBox.x + targetBox.width / 2;
      const endY = targetBox.y + 30;

      await page.mouse.move(startX, startY);
      await page.mouse.down();
      await page.mouse.move(startX + 5, startY + 2);
      await page.mouse.move(startX + 20, startY + 5);
      await page.mouse.move((startX + endX) / 2, (startY + endY) / 2);
      await page.mouse.move(endX - 20, endY - 5);
      await page.mouse.move(endX, endY);
      await page.mouse.up();
    }

    await page.waitForTimeout(600);
    await page.screenshot({ path: SS('3.2-after-drag'), fullPage: true });

    // Reload and verify persistence
    await page.reload();
    await page.screenshot({ path: SS('3.2-after-reload'), fullPage: true });
    const inProgressCards = page.locator('.kanban-col').nth(1).locator('.kanban-card');
    await expect(inProgressCards).toHaveCount(1);
    await expect(inProgressCards.first()).toContainText('QA Task One');
  });

  test('3.3 click a kanban card navigates to its task page', async ({ page }) => {
    // Behavior change: a plain click on a kanban card now navigates the
    // current tab (location.href = task URL). Middle-click (auxclick) still
    // opens in a new tab, but we exercise the primary click path here.
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');

    await page.goto('/projects/1');
    const card = page.locator('.kanban-card', { hasText: 'QA Task Two' });

    // pointerdown + pointerup with no movement triggers the navigation.
    const cardBox = await card.boundingBox();
    if (cardBox) {
      const cx = cardBox.x + cardBox.width / 2;
      const cy = cardBox.y + cardBox.height / 2;
      await page.mouse.move(cx, cy);
      await page.mouse.down();
      await page.mouse.up();
      await page.waitForURL(/\/tasks\/\d+/);
      await expect(page).toHaveURL(/\/tasks\/\d+/);
      await page.screenshot({ path: SS('3.3-task-page'), fullPage: true });
    }
  });

  test('3.4 rename column via column settings modal', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');

    await page.goto('/projects/1');
    // Open settings for the first column (To Do)
    await page.locator('.kanban-col').first().locator('.col-settings').click();
    await expect(page.locator('.modal')).toBeVisible();
    await page.screenshot({ path: SS('3.4-col-settings-modal'), fullPage: true });

    const nameInput = page.locator('.modal input.input').first();
    await nameInput.fill('Backlog');
    await page.locator('.modal .submit').click();
    await page.waitForTimeout(800);
    await page.screenshot({ path: SS('3.4-after-rename'), fullPage: true });
    await expect(page.locator('.kanban-col').first().locator('.kanban-col-head .name')).toHaveText('Backlog');
  });

  test('3.5 add a new column via "+ Column" button', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');

    await page.goto('/projects/1');
    const colsBefore = await page.locator('.kanban-col').count();

    // The "+ Column" button uses UI.prompt (a modal), not native prompt
    const addColBtn = page.locator('.add-column');
    await addColBtn.click();

    // The prompt modal should appear
    await expect(page.locator('.modal')).toBeVisible({ timeout: 3000 });
    await page.screenshot({ path: SS('3.5-add-col-prompt'), fullPage: true });

    const promptInput = page.locator('.modal input.input').first();
    await promptInput.fill('Review');
    await page.locator('.modal .submit').click();
    await page.waitForTimeout(800);
    await page.screenshot({ path: SS('3.5-new-col-added'), fullPage: true });
    const colsAfter = await page.locator('.kanban-col').count();
    expect(colsAfter).toBe(colsBefore + 1);
    await expect(page.locator('.kanban-col:has-text("Review")')).toBeVisible();
  });

  test('3.6 delete a column with tasks → prompts move-to', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');

    await page.goto('/projects/1');
    // Open settings of the Backlog column (first col, has tasks)
    await page.locator('.kanban-col').first().locator('.col-settings').click();
    await expect(page.locator('.modal')).toBeVisible();

    // Click Delete button
    await page.locator('.modal button.btn--danger:has-text("Delete")').click();

    // Confirm "Delete this column?" dialog. The settings dialog is still fading
    // out, so address the confirmation by its own class.
    const confirm = page.locator('.modal--ask');
    await expect(confirm).toBeVisible({ timeout: 3000 });
    await expect(confirm.locator('.modal-head h2')).toContainText('Delete this column?');
    await confirm.locator('button.btn--danger').click();

    // Should now show "Move tasks to" modal (because column has tasks)
    const move = page.locator('.modal:has-text("Move tasks")');
    await expect(move).toBeVisible({ timeout: 3000 });
    await page.screenshot({ path: SS('3.6-move-tasks-modal'), fullPage: true });

    // Select destination and confirm
    await move.locator('button.btn--danger').click();
    await expect(move).toHaveCount(0);
    await page.waitForTimeout(600);
    await page.screenshot({ path: SS('3.6-after-delete-col'), fullPage: true });
    // Old column count - 1
  });
}
