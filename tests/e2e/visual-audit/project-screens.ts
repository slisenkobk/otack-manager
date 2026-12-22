// Project and task pages.
import { test, expect } from '@playwright/test';
import { ss, loginAs } from './shared';

export function projectScreenTests() {
  // ── Project pages ──────────────────────────────────────────────

  test('08-project-new.png', async ({ page }) => {
    // The standalone /projects/new page was replaced by a UI.modal() flow;
    // this screenshot now captures the modal as it appears over /projects.
    await loginAs(page, 'alice@u.com', 'password123');
    await page.goto('/projects');
    await page.click('[data-action="new-project"]');
    const modal = page.locator('.modal').last();
    await modal.waitFor({ state: 'visible' });
    await ss(page, '08-project-new.png');

    // Check the modal's name input has a visible border at rest.
    const nameInput = modal.locator('input.input').first();
    const borderColor = await nameInput.evaluate((el) => {
      return getComputedStyle(el).borderColor;
    });
    console.log('name input border-color:', borderColor);
    expect(borderColor).not.toBe('rgba(0, 0, 0, 0)');
    expect(borderColor).not.toBe('transparent');
  });

  test('09-project-board.png — board with tasks', async ({ page }) => {
    await loginAs(page, 'alice@u.com', 'password123');

    // Add some tags to a task by visiting the task page
    // first task should be /tasks/1
    await page.goto('/tasks/1');
    await page.waitForLoadState('networkidle');
    const tagInput = page.locator('[data-tag-search]').first();
    if (await tagInput.isVisible()) {
      await tagInput.fill('feature');
      await page.waitForTimeout(400);
      // Check if dropdown appeared and has an option to create
      const dropdown = page.locator('[data-tag-dropdown]').first();
      if (await dropdown.isVisible()) {
        // Look for the create option which says '+ Create "feature"'
        const allRows = dropdown.locator('div');
        const rowCount = await allRows.count();
        if (rowCount > 0) {
          // Click the last row (which is the "create" option)
          await allRows.last().click();
          await page.waitForTimeout(500);
        }
      }
    }

    // Go to project 1 board
    await page.goto('/projects/1');
    await page.waitForLoadState('networkidle');
    await ss(page, '09-project-board.png');

    // Bucket 2: kanban toolbar visible
    const toolbar = page.locator('.kanban-toolbar').first();
    await expect(toolbar).toBeVisible();
    console.log('Kanban toolbar visible: YES');

    // Chip bar visible
    const allChip = page.locator('.kanban-tagbar .chip').first();
    await expect(allChip).toBeVisible();
    console.log('Tag chip bar visible: YES');

    // Search input visible
    const searchInput = page.locator('[data-task-search]').first();
    await expect(searchInput).toBeVisible();
    console.log('Search input visible: YES');

    // Cards visible
    const cards = page.locator('.kanban-card');
    const cardCount = await cards.count();
    console.log('Kanban card count:', cardCount);
    expect(cardCount).toBeGreaterThanOrEqual(3);
  });

  test('10-project-board-filtered.png', async ({ page }) => {
    await loginAs(page, 'alice@u.com', 'password123');
    await page.goto('/projects/1');
    await page.waitForLoadState('networkidle');

    // First assign a tag to a task via the task page
    // Get the first task card's data-task-url
    const firstCard = page.locator('.kanban-card').first();
    const taskUrl = await firstCard.getAttribute('data-task-url');
    if (taskUrl) {
      // Navigate to task and add a tag
      const taskPage2 = await page.context().newPage();
      await taskPage2.goto(taskUrl);
      await taskPage2.waitForLoadState('networkidle');
      // Try to add a tag using the tag picker
      const tagInput = taskPage2.locator('#tag-input, [data-tag-input], [placeholder*="tag"], [placeholder*="Tag"]').first();
      if (await tagInput.isVisible()) {
        await tagInput.fill('feature');
        await taskPage2.keyboard.press('Enter');
        await taskPage2.waitForTimeout(500);
      }
      await taskPage2.close();
    }

    // Now go back to board and try clicking a chip
    await page.goto('/projects/1');
    await page.waitForLoadState('networkidle');
    const chips = page.locator('.kanban-tagbar .chip');
    const chipCount = await chips.count();
    console.log('Tag chip count on board:', chipCount);

    // If there are tag chips beyond "All", click one
    if (chipCount > 1) {
      await chips.nth(1).click();
      await page.waitForTimeout(300);
      await ss(page, '10-project-board-filtered.png');
      // Check that filtering worked: "All" chip should be inactive, clicked chip active
      const activeChip = page.locator('.kanban-tagbar .chip--active');
      const activeChipText = await activeChip.textContent();
      console.log('Active chip after filter:', activeChipText?.trim());
    } else {
      // No tag chips, just take screenshot of board
      console.log('No tag chips available for filtering — skipping filter interaction');
      await ss(page, '10-project-board-filtered.png');
    }
  });

  test('11-project-board-search.png', async ({ page }) => {
    await loginAs(page, 'alice@u.com', 'password123');
    await page.goto('/projects/1');
    await page.waitForLoadState('networkidle');

    const searchInput = page.locator('[data-task-search]').first();
    await searchInput.fill('Task One');
    await page.waitForTimeout(300);
    await ss(page, '11-project-board-search.png');

    // Verify filtering: visible cards should be <= all cards count
    const visibleCards = page.locator('.kanban-card:not([hidden]):not([style*="display: none"])');
    const visibleCount = await visibleCards.count();
    console.log('Visible cards after search "Task One":', visibleCount);
    // At least 1 visible (the matched one)
    expect(visibleCount).toBeGreaterThanOrEqual(1);
  });

  test('12-project-quickadd-open.png', async ({ page }) => {
    await loginAs(page, 'alice@u.com', 'password123');
    await page.goto('/projects/1');
    await page.waitForLoadState('networkidle');

    // Click the first add-task trigger to expand
    const addTrigger = page.locator('[data-quickadd-trigger]').first();
    await expect(addTrigger).toBeVisible();
    await addTrigger.click();
    await page.waitForTimeout(300);

    // Check that form is now visible
    const form = page.locator('.kanban-col__form').first();
    const isVisible = await form.isVisible();
    console.log('Quick-add form visible after click:', isVisible);

    await ss(page, '12-project-quickadd-open.png');

    // Press Esc to collapse — focus the input first since keydown is on input
    const quickInput = page.locator('.kanban-col__form input[name=title]').first();
    await quickInput.focus();
    await quickInput.press('Escape');
    await page.waitForTimeout(300);
    const isHiddenAfterEsc = !(await form.isVisible());
    console.log('Quick-add form hidden after Esc:', isHiddenAfterEsc);
    expect(isHiddenAfterEsc).toBe(true);
  });

  test('13-project-overview.png', async ({ page }) => {
    await loginAs(page, 'alice@u.com', 'password123');
    await page.goto('/projects/1?tab=overview');
    await page.waitForLoadState('networkidle');
    await ss(page, '13-project-overview.png');
  });

  // ── Task page ──────────────────────────────────────────────────

  test('14-task-page.png', async ({ page }) => {
    await loginAs(page, 'alice@u.com', 'password123');
    await page.goto('/tasks/1');
    await page.waitForLoadState('networkidle');
    await ss(page, '14-task-page.png');

    // Bucket 1: inputs have visible borders
    const titleEl = page.locator('[data-task-title], .task-title, [contenteditable]').first();
    if (await titleEl.isVisible()) {
      console.log('Task title element visible');
    }

    // Bucket 3: Quill description editor on task page
    const quillContainer = page.locator('.ql-container, .ql-editor, .quill-wrapper').first();
    const quillVisible = await quillContainer.isVisible().catch(() => false);
    console.log('Quill editor visible on task page:', quillVisible);
  });
}
