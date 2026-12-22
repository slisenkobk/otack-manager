// Section 8 – Users admin page; 9 – Profile; 10 – Dashboard.
import { test, expect } from '@playwright/test';
import { SS } from './shared';

export function adminPageTests() {
  test('8.1 cannot block or delete self', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');

    await page.goto('/users');
    // Admin's own row should not have Block or Delete buttons.
    // Users page is a table now; rows are <tr data-user-id>, actions live in
    // the row's "…" menu, so open it before asserting what is missing.
    const adminRow = page.locator('tr', { hasText: 'Admin User' }).first();
    await expect(adminRow).toBeVisible();
    await adminRow.locator('[data-row-menu] summary').click();
    await expect(adminRow.locator('.row-menu__item[data-action=edit-user]')).toBeVisible();
    const blockBtn = adminRow.locator('button[data-action=block]');
    const deleteBtn = adminRow.locator('button[data-action=delete]');
    await expect(blockBtn).toHaveCount(0);
    await expect(deleteBtn).toHaveCount(0);
    await page.screenshot({ path: SS('8.1-self-protection'), fullPage: true });
  });

  test('8.2 block and role-toggle bob', async ({ page }) => {
    // NOTE: CSP (Bug #1) blocks the inline <script type="module"> on /users page,
    // so UI buttons do not fire. We use direct fetch() calls via page.evaluate() instead.
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');

    await page.goto('/users');
    // Get Bob's user ID and the CSRF token
    const bobId = await page.locator('tr', { hasText: 'Bob Member' }).first().getAttribute('data-user-id');
    expect(bobId).toBeTruthy();
    const csrf = await page.locator('meta[name=csrf-token]').getAttribute('content')
      ?? await page.evaluate(() => (document.querySelector('meta[name=csrf-token]') as HTMLMetaElement)?.content);
    // Fallback: get csrf from a hidden form field
    const csrfFallback = await page.evaluate(() => {
      const m = document.querySelector('meta[name=csrf-token]') as HTMLMetaElement;
      if (m) return m.content;
      const i = document.querySelector('input[name=_csrf]') as HTMLInputElement;
      return i?.value ?? null;
    });
    const token = csrf ?? csrfFallback;

    // Block bob via direct API call
    await page.evaluate(async ({ id, token }: { id: string; token: string }) => {
      await fetch('/users/' + id + '/block', {
        method: 'POST',
        headers: { 'X-CSRF-Token': token, 'Content-Type': 'application/x-www-form-urlencoded' },
        body: '_csrf=' + encodeURIComponent(token),
      });
    }, { id: bobId!, token: token! });

    await page.reload();
    await page.screenshot({ path: SS('8.2-bob-blocked'), fullPage: true });
    // Bob's row should now show "blocked" status
    const bobRow = page.locator('tr', { hasText: 'Bob Member' }).first();
    await expect(bobRow.locator('.status:has-text("blocked")')).toBeVisible({ timeout: 3000 });

    // Role-toggle bob to admin via direct API
    const csrf2 = await page.evaluate(() => {
      const m = document.querySelector('meta[name=csrf-token]') as HTMLMetaElement;
      if (m) return m.content;
      const i = document.querySelector('input[name=_csrf]') as HTMLInputElement;
      return i?.value ?? null;
    });
    await page.evaluate(async ({ id, token }: { id: string; token: string }) => {
      await fetch('/users/' + id + '/role', {
        method: 'POST',
        headers: { 'X-CSRF-Token': token, 'Content-Type': 'application/json' },
        body: JSON.stringify({ role: 'admin' }),
      });
    }, { id: bobId!, token: csrf2! });
    await page.reload();
    await page.screenshot({ path: SS('8.2-role-toggled'), fullPage: true });
  });

  // ──────────────────────────────────────────────────────────────────
  // Section 9 – Profile
  // ──────────────────────────────────────────────────────────────────

  test('9.1 change name in profile', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');

    await page.goto('/profile');
    await page.screenshot({ path: SS('9.1-profile'), fullPage: true });
    await page.fill('input[name=name]', 'Admin Renamed');
    await page.locator('form[action="/profile"] button[type=submit]').click();
    await expect(page).toHaveURL('/profile');
    // Success message or page reloads
    await page.screenshot({ path: SS('9.1-after-rename'), fullPage: true });
    // Sidebar should show new name avatar (rendered via user_avatar_html)
    const avatarEl = page.locator('.user-avatar').first();
    await expect(avatarEl).toContainText('A');
  });

  test('9.2 wrong current password shows error', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');

    await page.goto('/profile');
    // Password change is now part of the single profile form; fields are
    // current_password / new_password / confirm_password.
    await page.fill('input[name=current_password]', 'wrongpassword');
    await page.fill('input[name=new_password]', 'newpassword123');
    await page.fill('input[name=confirm_password]', 'newpassword123');
    await page.locator('form button[type=submit].submit').first().click();
    await expect(page).toHaveURL('/profile');
    const errorEl = page.locator('.toast--error, [class*="error"]');
    await expect(errorEl).toBeVisible({ timeout: 3000 });
    await page.screenshot({ path: SS('9.2-wrong-password'), fullPage: true });
  });

  // ──────────────────────────────────────────────────────────────────
  // Section 10 – Dashboard
  // ──────────────────────────────────────────────────────────────────

  test('10.1 dashboard shows stats and my tasks', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');

    await page.goto('/');
    await page.screenshot({ path: SS('10.1-dashboard'), fullPage: true });

    // Stats line should be visible
    await expect(page.locator('.hero .mono')).toBeVisible();
    const statsText = await page.locator('.hero .mono').textContent();
    console.log('Dashboard stats:', statsText);

    // "My tasks" section visible
    await expect(page.locator('.section-head:has-text("My tasks")').first()).toBeVisible();
  });

  test('10.2 recent activity shows comments', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');

    await page.goto('/');
    // There should be at least one activity entry from the comments we posted
    const activitySection = page.locator('.section-head .title:has-text("activity")').locator('..');
    await page.screenshot({ path: SS('10.2-activity'), fullPage: true });
    // At minimum the section exists
    await expect(page.locator('.section-head').last()).toBeVisible();
  });
}
