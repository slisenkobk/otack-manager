import { test, expect } from '@playwright/test';
import fs from 'fs';
import path from 'path';
import { createProject } from './helpers/projects';
const ROOT = path.resolve(__dirname, '../..');
test.describe.configure({ mode: 'serial' });
test.beforeAll(() => {
  fs.rmSync(path.join(ROOT, 'data/app.test.sqlite'), { force: true });
  fs.rmSync(path.join(ROOT, 'data/.schema.test'), { recursive: true, force: true });
});

test('quick-add then drag from To Do to Done', async ({ page }) => {
  // Register admin and create project
  await page.goto('/register');
  await page.fill('input[name=name]', 'Admin');
  await page.fill('input[name=email]', 'a@k.com');
  await page.fill('input[name=password]', 'password123');
  await page.click('button.submit[type=submit]');
  await expect(page).toHaveURL('/');

  await createProject(page, 'Kanban Test', { gotoBoard: true });
  await expect(page).toHaveURL(/\/projects\/\d+$/);

  // Quick-add two tasks into "To Do" (first column) via fold pattern.
  // Note: each successful submit folds the form back; we re-trigger before
  // each add.
  const firstCol = page.locator('.kanban-col').first();
  const trigger = firstCol.locator('[data-quickadd-trigger]');
  const todoInput = firstCol.locator('input[name=title]');

  await trigger.click();
  await todoInput.fill('First task');
  await todoInput.press('Enter');
  await expect(firstCol.locator('.kanban-card')).toHaveCount(1);

  await trigger.click();
  await todoInput.fill('Second task');
  await todoInput.press('Enter');
  await expect(firstCol.locator('.kanban-card')).toHaveCount(2);

  // Drag "First task" from To Do to Done (third column)
  const card = page.locator('.kanban-card', { hasText: 'First task' });
  // Done is empty, so it is a narrow strip: drop onto the column itself.
  const doneColumn = page.locator('.kanban-col').nth(2);
  await expect(doneColumn).toHaveClass(/is-strip/);
  await page.waitForTimeout(400); // the strip width transition

  // Try dragTo first; SortableJS uses pointer events which Playwright simulates
  const cardBox = await card.boundingBox();
  const doneBox = await doneColumn.boundingBox();

  if (cardBox && doneBox) {
    // Use manual mouse drag sequence for reliable SortableJS triggering
    const startX = cardBox.x + cardBox.width / 2;
    const startY = cardBox.y + cardBox.height / 2;
    const endX = doneBox.x + doneBox.width / 2;
    const endY = doneBox.y + doneBox.height / 2;

    await page.mouse.move(startX, startY);
    await page.mouse.down();
    // Move in small increments to trigger SortableJS drag detection
    await page.mouse.move(startX + 5, startY + 2);
    await page.mouse.move(startX + 20, startY + 5);
    // The strip takes drops only once the board is in drag mode, and native
    // drag needs a stream of dragover events rather than a few big jumps.
    await expect(page.locator('.kanban')).toHaveClass(/is-card-drag/);
    await page.mouse.move(endX, endY, { steps: 20 });
    await expect(async () => {
      await page.mouse.move(endX, endY + 4, { steps: 2 });
      await page.mouse.move(endX, endY, { steps: 2 });
      await expect(doneColumn).toHaveClass(/is-over/, { timeout: 200 });
    }).toPass({ timeout: 5000 });
    await page.mouse.up();
  } else {
    // Fallback to dragTo
    await card.dragTo(doneColumn);
  }

  // Wait for AJAX to finish
  await page.waitForTimeout(500);

  // Reload and verify persistence
  await page.reload();
  const doneCards = page.locator('.kanban-col').nth(2).locator('.kanban-card');
  await expect(doneCards).toHaveCount(1);
  await expect(doneCards.first()).toContainText('First task');
});
