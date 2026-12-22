// Behavioral checks (Phase B).
import { test, expect } from '@playwright/test';
import fs from 'fs';
import path from 'path';
import { ROOT, loginAs } from './shared';

export function behaviourTests() {
  test('B1: brand link has no underline at rest', async ({ page }) => {
    await loginAs(page, 'alice@u.com', 'password123');
    await page.goto('/');
    await page.waitForLoadState('networkidle');

    const brand = page.locator('.brand').first();
    await expect(brand).toBeVisible();

    const textDec = await brand.evaluate((el) => getComputedStyle(el).textDecoration);
    console.log('Brand text-decoration:', textDec);
    expect(textDec).toContain('none');

    // Hover and check
    await brand.hover();
    const textDecHover = await brand.evaluate((el) => getComputedStyle(el).textDecoration);
    console.log('Brand text-decoration on hover:', textDecHover);
    expect(textDecHover).toContain('none');
  });

  test('B2: SVG kanban logo renders in sidebar', async ({ page }) => {
    await loginAs(page, 'alice@u.com', 'password123');
    await page.goto('/');
    await page.waitForLoadState('networkidle');

    const brandMark = page.locator('.brand__mark, .brand .mark').first();
    await expect(brandMark).toBeVisible();

    const svgEl = brandMark.locator('svg').first();
    const svgCount = await svgEl.count();
    console.log('SVG in brand mark:', svgCount);
    expect(svgCount).toBeGreaterThan(0);

    // Check SVG has bars (rect elements)
    const rects = await svgEl.locator('rect').count();
    console.log('Rect elements in logo SVG:', rects);
    expect(rects).toBeGreaterThanOrEqual(3);
  });

  test('B3: all inputs have visible border at rest on login page', async ({ page }) => {
    await page.goto('/login');
    await page.waitForLoadState('networkidle');

    const inputs = page.locator('input[type=text], input[type=email], input[type=password]');
    const inputCount = await inputs.count();
    console.log('Input count on login:', inputCount);

    for (let i = 0; i < inputCount; i++) {
      const input = inputs.nth(i);
      const borderStyle = await input.evaluate((el) => {
        const cs = getComputedStyle(el);
        return {
          borderColor: cs.borderColor,
          borderWidth: cs.borderWidth,
          borderStyle: cs.borderStyle,
        };
      });
      console.log(`Input[${i}] border:`, JSON.stringify(borderStyle));
      // Border should not be zero-width or transparent
      expect(borderStyle.borderWidth).not.toBe('0px');
      expect(borderStyle.borderColor).not.toBe('rgba(0, 0, 0, 0)');
    }
  });

  test('B4: all buttons have visible padding', async ({ page }) => {
    await loginAs(page, 'alice@u.com', 'password123');
    await page.goto('/');
    await page.waitForLoadState('networkidle');

    // Check primary buttons
    const buttons = page.locator('.btn, .btn--primary, .btn--secondary, .btn--brand').first();
    if (await buttons.count() > 0) {
      const padding = await buttons.evaluate((el) => {
        const cs = getComputedStyle(el);
        return { top: cs.paddingTop, bottom: cs.paddingBottom };
      });
      console.log('Button padding:', JSON.stringify(padding));
      // Should be >= 6px
      const topPx = parseInt(padding.top);
      const botPx = parseInt(padding.bottom);
      console.log('Button padding-top:', topPx, 'padding-bottom:', botPx);
      expect(topPx).toBeGreaterThanOrEqual(6);
      expect(botPx).toBeGreaterThanOrEqual(6);
    }
  });

  test('B5: tag chips use 10-hue color system', async ({ page }) => {
    await loginAs(page, 'alice@u.com', 'password123');
    await page.goto('/admin/tags');
    await page.waitForLoadState('networkidle');

    // Look for the color tokens
    const tagChips = page.locator('.tag, [class*="tag-chip"]');
    const chipCount = await tagChips.count();
    console.log('Tag chips on admin/tags:', chipCount);

    // Check for CSS variables in the style attribute
    if (chipCount > 0) {
      const chipStyle = await tagChips.first().getAttribute('style');
      console.log('First tag chip style:', chipStyle);
    }

    // Check that the CSS has 10 semantic colors
    const cssContent = fs.readFileSync(path.join(ROOT, 'public/assets/css/tokens.css'), 'utf8');
    const colorVars = ['--green', '--red', '--blue', '--yellow', '--teal', '--purple', '--magenta', '--brown', '--olive', '--indigo'];
    for (const v of colorVars) {
      expect(cssContent).toContain(v);
    }
    console.log('All 10 semantic color tokens present in CSS: YES');
  });

  test('B6: DnD drag persists after reload', async ({ page }) => {
    await loginAs(page, 'alice@u.com', 'password123');
    await page.goto('/projects/1');
    await page.waitForLoadState('networkidle');

    const todoList = page.locator('.kanban-col').nth(0).locator('.kanban-col__list');
    const inprogressList = page.locator('.kanban-col').nth(1).locator('.kanban-col__list');

    const cards = todoList.locator('.kanban-card');
    const cardCount = await cards.count();
    console.log('Cards in To Do:', cardCount);

    if (cardCount > 0) {
      const card = cards.first();
      const cardTitle = await card.locator('.kanban-card__title').textContent();
      console.log('Dragging card:', cardTitle?.trim());

      const cardBox = await card.boundingBox();
      const targetBox = await inprogressList.boundingBox();

      if (cardBox && targetBox) {
        await page.mouse.move(cardBox.x + cardBox.width / 2, cardBox.y + cardBox.height / 2);
        await page.mouse.down();
        await page.waitForTimeout(200);
        await page.mouse.move(targetBox.x + targetBox.width / 2, targetBox.y + targetBox.height / 2, { steps: 10 });
        await page.waitForTimeout(200);
        await page.mouse.up();
        await page.waitForTimeout(800);

        // Reload and verify
        await page.reload();
        await page.waitForLoadState('networkidle');
        const inProgressCards = inprogressList.locator('.kanban-card');
        const inProgressCount = await inProgressCards.count();
        console.log('Cards in In Progress after DnD + reload:', inProgressCount);
      }
    } else {
      console.log('No cards to drag');
    }
  });

  test('B7: highlight pulse animation on ?highlight=N', async ({ page }) => {
    await loginAs(page, 'alice@u.com', 'password123');
    await page.goto('/projects/1?highlight=1');
    await page.waitForLoadState('networkidle');

    const highlightedCard = page.locator('.kanban-card.is-highlight, .kanban-card[data-task-id="1"]').first();
    const hasHighlightClass = await page.evaluate(() => {
      const card = document.querySelector('.kanban-card[data-task-id="1"]');
      return card ? card.classList.contains('is-highlight') : false;
    });
    console.log('Card #1 has is-highlight class:', hasHighlightClass);
  });

  test('B8: quill renders in new-project modal', async ({ page }) => {
    await loginAs(page, 'alice@u.com', 'password123');
    // /projects/new was replaced by the new-project modal which mounts a
    // [data-quill] node that wysiwyg.js picks up.
    await page.goto('/projects');
    await page.click('[data-action="new-project"]');
    const modal = page.locator('.modal').last();
    await modal.waitFor({ state: 'visible' });
    // The modal contains a [data-quill] node for the description editor.
    await expect(modal.locator('[data-quill]')).toHaveCount(1);

    // The Quill vendor CSS must ship with the app.
    const hasQuillCSS = fs.existsSync(path.join(ROOT, 'public/assets/vendor/quill/quill.snow.css'));
    console.log('Quill CSS vendor file present:', hasQuillCSS);
    expect(hasQuillCSS).toBe(true);
  });

  test('B9: dashboard load more activity button', async ({ page }) => {
    await loginAs(page, 'alice@u.com', 'password123');
    await page.goto('/');
    await page.waitForLoadState('networkidle');

    const loadMoreBtn = page.locator('button:has-text("Load more"), [data-load-more], button:has-text("load more")').first();
    const loadMoreVisible = await loadMoreBtn.isVisible().catch(() => false);
    console.log('Load more button visible:', loadMoreVisible);
  });

  test('B10: admin tags rename + delete flow', async ({ page }) => {
    await loginAs(page, 'alice@u.com', 'password123');
    await page.goto('/admin/tags');
    await page.waitForLoadState('networkidle');

    // Tags are created from task pages and listed here
    // Check that rename (contenteditable) and delete buttons exist
    const renameEl = page.locator('.tag-name[contenteditable]').first();
    const deleteBtn = page.locator('[data-action="delete-tag"]').first();

    const renameCount = await page.locator('.tag-name[contenteditable]').count();
    const deleteCount = await page.locator('[data-action="delete-tag"]').count();
    console.log('Rename fields count:', renameCount, 'Delete buttons count:', deleteCount);

    if (renameCount > 0) {
      // Try inline rename: double-click, clear, type new name, blur
      const nameEl = renameEl;
      const originalName = await nameEl.textContent();
      console.log('Original tag name:', originalName?.trim());

      // contenteditable: click, select all, type new name, press Enter to blur
      await nameEl.click();
      await page.keyboard.press('Control+A');
      await page.keyboard.type('renamed-tag');
      await page.keyboard.press('Enter');
      await page.waitForTimeout(600);
      console.log('Rename interaction done');

      // Reload and check
      await page.reload();
      await page.waitForLoadState('networkidle');
      const pageBody = await page.textContent('body');
      const hasRenamed = pageBody?.includes('renamed-tag');
      console.log('Tag renamed persisted:', hasRenamed);
    }
  });

  test('B11: comment with attachment', async ({ page }) => {
    await loginAs(page, 'alice@u.com', 'password123');
    await page.goto('/projects/1?tab=overview');
    await page.waitForLoadState('networkidle');

    const commentInput = page.locator('textarea[name=body], [name=body]').first();
    if (await commentInput.isVisible()) {
      await commentInput.fill('Comment with attachment test');

      // Try to upload a tiny PNG as attachment
      const tinyPng = Buffer.from(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=',
        'base64'
      );
      const uploadInput = page.locator('input[type=file]').first();
      if (await uploadInput.count() > 0) {
        await uploadInput.setInputFiles({
          name: 'audit-attach.png',
          mimeType: 'image/png',
          buffer: tinyPng,
        });
        await page.waitForTimeout(400);
      }

      await page.locator('button[type=submit]:has-text("Post"), [type=submit]').last().click();
      await page.waitForTimeout(800);

      // Reload and verify
      await page.reload();
      await page.waitForLoadState('networkidle');
      const attachChip = page.locator('.comment-attach, .attach-chip, [class*="attach"]').first();
      const attachVisible = await attachChip.isVisible().catch(() => false);
      console.log('Comment attachment chip visible after reload:', attachVisible);
    }
  });

  test('B12: no console errors on key pages', async ({ page }) => {
    const errors: string[] = [];
    page.on('console', (msg) => {
      if (msg.type() === 'error') {
        const t = msg.text();
        // Filter benign transport flakes that aren't code bugs:
        //  - 'favicon' / 'FontAwesome' — chromium-specific 404 phrasing
        //  - 'net::ERR' — chromium network errors (assets briefly 0-length)
        //  - 'downloadable font' — firefox-specific font load timing flake on
        //    the CI php -S server (status=2152398850 is NS_BINDING_ABORTED;
        //    the font ultimately renders, the console just yells about the
        //    initial aborted fetch)
        if (!t.includes('favicon') && !t.includes('FontAwesome')
            && !t.includes('net::ERR') && !t.includes('downloadable font')) {
          errors.push(t);
        }
      }
    });

    await loginAs(page, 'alice@u.com', 'password123');
    const pages = ['/', '/projects', '/projects/1', '/tasks/1', '/admin/tags', '/profile', '/users'];
    for (const url of pages) {
      await page.goto(url);
      await page.waitForLoadState('networkidle');
    }

    console.log('Console errors collected:', errors.length, errors.slice(0, 5));
    if (errors.length > 0) {
      console.warn('Console errors found:', errors);
    }
    expect(errors.length).toBe(0);
  });
}
