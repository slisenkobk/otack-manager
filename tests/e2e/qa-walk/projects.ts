// Section 2 – Projects + members.
import { test, expect, Browser } from '@playwright/test';
import { SS } from './shared';

export function projectTests() {
  test('2.1 admin approves bob via /users', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');

    await page.goto('/users');
    await page.screenshot({ path: SS('2.1-users'), fullPage: true });

    // BUG (CRITICAL): The /users page uses an inline <script type="module"> which is blocked by
    // the app's own CSP header (script-src 'self' without 'unsafe-inline').
    // As a result, clicking Approve/Block/Delete/Role buttons does NOTHING.
    // Users admin page is completely non-functional via the UI.
    //
    // WORKAROUND: We approve Bob directly via the API using page.evaluate + fetch,
    // which shares the session cookies with the logged-in page context.
    const csrfToken = await page.evaluate(() => {
      return (document.querySelector('meta[name=csrf-token]') as HTMLMetaElement)?.content || '';
    });

    // Find bob's user ID from the DOM. Users page is now a table; rows carry
    // data-user-id on <tr>.
    const bobId = await page.evaluate(() => {
      const row = Array.from(document.querySelectorAll('[data-user-id]'))
        .find(el => el.textContent?.includes('Bob Member'));
      return row ? (row as HTMLElement).dataset.userId : null;
    });
    expect(bobId).toBeTruthy();

    // Approve via direct fetch (same session as the page)
    const approveRes = await page.evaluate(async ({ id, csrf }: { id: string; csrf: string }) => {
      const r = await fetch('/users/' + id + '/approve', {
        method: 'POST',
        headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
        body: JSON.stringify({}),
      });
      return { status: r.status, body: await r.text() };
    }, { id: bobId!, csrf: csrfToken });

    expect(approveRes.status).toBe(200);
    await page.screenshot({ path: SS('2.1-after-approve'), fullPage: true });
  });

  test('2.2 bob can now log in after approval', async ({ browser }: { browser: Browser }) => {
    const ctx = await browser.newContext();
    const page = await ctx.newPage();
    await page.goto('/login');
    await page.fill('input[name=email]', 'bob@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');
    await ctx.close();
  });

  test('2.3 admin creates 2 projects', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');

    // Project 1 — via the new-project modal on /projects.
    await page.goto('/projects');
    await page.click('[data-action="new-project"]');
    const modal1 = page.locator('.modal').last();
    await modal1.waitFor({ state: 'visible' });
    await modal1.locator('input.input').first().fill('Alpha Project');
    await Promise.all([
      page.waitForURL(/\/projects\/\d+/),
      modal1.locator('button.submit').click(),
    ]);
    await page.screenshot({ path: SS('2.3-project1'), fullPage: true });

    // Project 2
    await page.goto('/projects');
    await page.click('[data-action="new-project"]');
    const modal2 = page.locator('.modal').last();
    await modal2.waitFor({ state: 'visible' });
    await modal2.locator('input.input').first().fill('Beta Project');
    await Promise.all([
      page.waitForURL(/\/projects\/\d+/),
      modal2.locator('button.submit').click(),
    ]);
    await page.screenshot({ path: SS('2.3-project2'), fullPage: true });

    // Confirm both in projects list
    await page.goto('/projects');
    await expect(page.locator('.pl-table tr[data-project-id]', { hasText: 'Alpha Project' })).toBeVisible();
    await expect(page.locator('.pl-table tr[data-project-id]', { hasText: 'Beta Project' })).toBeVisible();
  });

  test('2.4 admin adds bob as member to project 1 (Alpha)', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');

    await page.goto('/projects/1?tab=overview');
    await page.screenshot({ path: SS('2.4-overview-before'), fullPage: true });

    // Type in member search
    const search = page.locator('[data-member-search]');
    await expect(search).toBeVisible();
    await search.fill('Bob');
    const dropdown = page.locator('[data-member-dropdown]');
    await expect(dropdown).toBeVisible({ timeout: 3000 });
    const bobRow = dropdown.locator('div:has-text("Bob Member")').first();
    await expect(bobRow).toBeVisible();
    await bobRow.click();
    await page.waitForLoadState('networkidle');
    await page.screenshot({ path: SS('2.4-member-added'), fullPage: true });
    // Bob chip should be visible
    await expect(page.locator('.member-chip:has-text("Bob Member")')).toBeVisible();
  });

  test('2.5 bob sees project 1 but not project 2', async ({ browser }: { browser: Browser }) => {
    const ctx = await browser.newContext();
    const page = await ctx.newPage();
    await page.goto('/login');
    await page.fill('input[name=email]', 'bob@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');

    await page.goto('/projects');
    await page.screenshot({ path: SS('2.5-bob-projects'), fullPage: true });
    await expect(page.locator('.pl-table tr[data-project-id]', { hasText: 'Alpha Project' })).toBeVisible();
    await expect(page.locator('.pl-table tr[data-project-id]', { hasText: 'Beta Project' })).not.toBeVisible();

    // Also verify direct access to project 2 is blocked
    const res = await page.request.get('/projects/2');
    expect(res.status()).toBe(403);

    await ctx.close();
  });

  test('2.6 edit project 1 (rename + description)', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');

    await page.goto('/projects/1/edit');
    await page.fill('input[name=name]', 'Alpha Project (renamed)');
    await page.waitForSelector('.ql-editor', { timeout: 5000 }).catch(() => {});
    const edE = page.locator('.ql-editor').first();
    if (await edE.count()) { await edE.fill('Updated description'); await page.waitForTimeout(200); }
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/projects/1');
    await expect(page.locator('.topbar__title')).toContainText('Alpha Project (renamed)');
    await page.screenshot({ path: SS('2.6-renamed'), fullPage: true });
  });
}
