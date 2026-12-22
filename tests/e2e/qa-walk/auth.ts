// Section 1 – Auth flow.
import { test, expect, Browser } from '@playwright/test';
import { SS, attachMonitors } from './shared';

export function authTests() {
  test('1.1 register first user (admin) → redirects to dashboard', async ({ page }) => {
    attachMonitors(page);
    await page.goto('/register');
    await page.screenshot({ path: SS('1.1-register'), fullPage: true });
    await page.fill('input[name=name]', 'Admin User');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');
    await page.screenshot({ path: SS('1.1-dashboard'), fullPage: true });
  });

  test('1.2 logout', async ({ page }) => {
    // Login first
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');

    // Logout via avatar dropdown
    await page.locator('[data-user-menu-toggle]').click();
    await page.locator('.user-menu__item--form button[type=submit]').click();
    await expect(page).toHaveURL('/login');
  });

  test('1.3 wrong password 5x → throttled on 6th', async ({ page }) => {
    // Use a separate non-admin email so the DB-backed throttle row created
    // here (keyed on sha256(lowercased email) — see Wave-A S-1 fix) does NOT
    // block the real admin login in 1.4. The throttle still fires identically
    // for any 5+ failed attempts on the same address.
    const target = 'throttle-probe@qa.test';
    for (let i = 0; i < 5; i++) {
      await page.goto('/login');
      await page.fill('input[name=email]', target);
      await page.fill('input[name=password]', 'wrongpassword');
      await page.locator('button.submit[type=submit], button.submit').first().click();
      await expect(page).toHaveURL('/login');
    }
    // 6th attempt should be throttled
    await page.goto('/login');
    await page.fill('input[name=email]', target);
    await page.fill('input[name=password]', 'wrongpassword');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/login');
    const errorText = await page.locator('.toast--error').textContent();
    // Match the current en/uk/pl strings for the throttle message: en uses
    // "Too many failed attempts. Try again later.", uk uses "забагато",
    // pl uses "Za dużo".
    expect(errorText).toMatch(/спроб|throttle|too many|занадто|za dużo/i);
    await page.screenshot({ path: SS('1.3-throttled'), fullPage: true });
  });

  test('1.4 login with correct password after throttle', async ({ page }) => {
    // 1.3 throttled `throttle-probe@qa.test`, not the real admin, so this
    // login should sail through. (Pre-Wave-A this comment said "throttle is
    // session-based" — that was true until the DB-backed throttle landed in
    // S-1; 1.3's email switch is the new mitigation.)
    await page.goto('/login');
    await page.fill('input[name=email]', 'admin@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/');
  });

  test('1.5 register second user (separate browser context) → pending', async ({ browser }: { browser: Browser }) => {
    const ctx = await browser.newContext();
    const page = await ctx.newPage();
    await page.goto('/register');
    await page.fill('input[name=name]', 'Bob Member');
    await page.fill('input[name=email]', 'bob@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    await expect(page).toHaveURL('/pending');
    await page.screenshot({ path: SS('1.5-pending'), fullPage: true });
    // Verify FA icon renders (fa-hourglass-half)
    const icon = page.locator('i.fa-hourglass-half');
    await expect(icon).toBeVisible();
    await ctx.close();
  });

  test('1.6 pending user cannot access dashboard', async ({ browser }: { browser: Browser }) => {
    const ctx = await browser.newContext();
    const page = await ctx.newPage();
    // login as pending bob
    await page.goto('/login');
    await page.fill('input[name=email]', 'bob@qa.test');
    await page.fill('input[name=password]', 'password123');
    await page.locator('button.submit[type=submit], button.submit').first().click();
    // pending redirect
    await expect(page).toHaveURL('/pending');
    await ctx.close();
  });
}
