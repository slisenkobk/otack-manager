// Auth pages, registration, dashboard and the projects setup.
import { test, expect, Page } from '@playwright/test';
import { ss, registerAdmin, loginAs, createProject, quickAddTaskInCol } from './shared';

export function setupScreenTests() {
  // ═══════════════════════════════════════════════════════════════
  // BLOCK A — Auth pages (no session needed)
  // ═══════════════════════════════════════════════════════════════

  test('01-login.png', async ({ page }) => {
    await page.goto('/login');
    await ss(page, '01-login.png');

    // Bucket 1 checks on login page
    const heading = await page.locator('h1, .auth-title, [class*="title"]').first().textContent();
    console.log('Login heading:', heading);
  });

  test('02-register.png', async ({ page }) => {
    await page.goto('/register');
    await ss(page, '02-register.png');
  });

  // ═══════════════════════════════════════════════════════════════
  // BLOCK B — Register admin + second user (pending)
  // ═══════════════════════════════════════════════════════════════

  test('03-pending.png — register admin first, then second user', async ({ browser }) => {
    // Admin registration
    const adminCtx = await browser.newContext();
    const adminPage = await adminCtx.newPage();
    await registerAdmin(adminPage);
    await adminPage.close();
    await adminCtx.close();

    // Second user: goes pending
    const ctx2 = await browser.newContext();
    const page2 = await ctx2.newPage();
    await page2.goto('/register');
    await page2.fill('input[name=name]', 'Bob Member');
    await page2.fill('input[name=email]', 'bob@u.com');
    await page2.fill('input[name=password]', 'password123');
    await page2.locator('button.submit[type=submit], button.submit').first().click();
    await page2.waitForURL('/pending');
    await ss(page2, '03-pending.png');
    await page2.close();
    await ctx2.close();
  });

  // ═══════════════════════════════════════════════════════════════
  // BLOCK C — Admin session: dashboard + projects
  // ═══════════════════════════════════════════════════════════════

  test('04-dashboard-empty.png', async ({ page }) => {
    await loginAs(page, 'alice@u.com', 'password123');
    await page.waitForURL('/');
    await ss(page, '04-dashboard-empty.png');

    // ── Bucket 1: topbar avatar on right, no PRO badge ──
    // Avatar markup is `.user-avatar` (rendered by user_avatar_html).
    const avatar = page.locator('.topbar .user-avatar').first();
    await expect(avatar).toBeVisible();

    // Avatar should be in topbar__rhs
    const rhs = page.locator('.topbar__rhs').first();
    const avatarInRhs = rhs.locator('.user-avatar').first();
    await expect(avatarInRhs).toBeVisible();

    // No PRO badge (check computed style of ::after pseudo or check avatar has no text "PRO")
    const avatarText = await avatar.textContent();
    console.log('Avatar text:', avatarText?.trim());
    expect(avatarText?.trim()).not.toContain('PRO');

    // Page title in topbar
    const title = page.locator('.topbar__title').first();
    const titleText = await title.textContent();
    console.log('Topbar title text:', titleText?.trim());
    expect(titleText?.trim()).toBeTruthy();

    // Sidebar brand "Otack Manager"
    const brandWord = page.locator('.brand__word, .brand .word').first();
    const brandText = await brandWord.textContent();
    console.log('Brand word text:', brandText?.trim());
    expect(brandText?.trim()).toContain('Otack');

    // Body-wrap top padding: check it's reasonable
    const bodyWrap = page.locator('.body-wrap').first();
    const paddingTop = await bodyWrap.evaluate((el) => {
      return window.getComputedStyle(el).paddingTop;
    });
    console.log('body-wrap padding-top:', paddingTop);

    // Favicon
    const faviconHref = await page.evaluate(() => {
      const link = document.querySelector('link[rel="icon"]') as HTMLLinkElement | null;
      return link ? link.href : null;
    });
    console.log('Favicon href:', faviconHref);
    expect(faviconHref).toBeTruthy();

    // overscroll-behavior-y none
    const overscroll = await page.evaluate(() =>
      getComputedStyle(document.body).overscrollBehaviorY
    );
    console.log('overscroll-behavior-y:', overscroll);
    expect(overscroll).toBe('none');
  });

  // ── Create 3 projects + tasks ──────────────────────────────────

  test('05-06-07 setup: create projects and tasks', async ({ page }) => {
    await loginAs(page, 'alice@u.com', 'password123');

    // 06-projects-empty.png FIRST (before creating projects)
    await page.goto('/projects');
    await ss(page, '06-projects-empty.png');

    // Create Project 1
    const p1Id = await createProject(page, 'Alpha Project', 'The main Alpha project');
    console.log('Project 1 ID:', p1Id);

    // Quick-add tasks to project 1
    await page.goto(`/projects/${p1Id}`);
    await page.waitForLoadState('networkidle');
    const todoCol = page.locator('.kanban-col').nth(0);
    const inProgressCol = page.locator('.kanban-col').nth(1);
    const doneCol = page.locator('.kanban-col').nth(2);

    await quickAddTaskInCol(todoCol, 'Task One');
    await quickAddTaskInCol(todoCol, 'Task Two');
    await quickAddTaskInCol(todoCol, 'Task Three');
    await quickAddTaskInCol(inProgressCol, 'Task Four In Progress');
    await quickAddTaskInCol(doneCol, 'Task Five Done');

    // Create Project 2 + 3
    await createProject(page, 'Beta Project');
    await createProject(page, 'Gamma Project');

    // 07-projects-list.png
    await page.goto('/projects');
    await ss(page, '07-projects-list.png');

    // 05-dashboard-populated.png
    await page.goto('/');
    await ss(page, '05-dashboard-populated.png');
  });
}
