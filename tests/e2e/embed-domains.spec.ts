import { test, expect, Page } from '@playwright/test';
import fs from 'fs';
import http from 'http';
import path from 'path';

// Sites that may show a form / poll in an iframe, set in the builders. The
// "other site" is a tiny server on localhost: another port is another origin.
const ROOT = path.resolve(__dirname, '../..');
test.describe.configure({ mode: 'serial' });

let site: http.Server;
let siteUrl = '';
let framed = '';

test.beforeAll(async () => {
  fs.rmSync(path.join(ROOT, 'data/app.test.sqlite'), { force: true });
  fs.rmSync(path.join(ROOT, 'data/.schema.test'), { recursive: true, force: true });
  site = http.createServer((_, res) => {
    res.setHeader('Content-Type', 'text/html');
    res.end(`<iframe src="${framed}" width="700" height="700"></iframe>`);
  });
  await new Promise<void>(done => site.listen(0, 'localhost', done));
  siteUrl = `http://localhost:${(site.address() as { port: number }).port}/`;
});
test.afterAll(() => { site.close(); });

async function post(page: Page, url: string) {
  const status = await page.evaluate(async u => (await fetch(u, {
    method: 'POST', body: '{}',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': document.querySelector<HTMLMetaElement>('meta[name=csrf-token]')!.content },
  })).status, url);
  expect(status).toBe(200);
}

test('form: a bad domain is named at the field, a pasted link becomes a domain, a listed site shows the form', async ({ page }) => {
  await page.goto('/register');
  await page.fill('input[name=name]', 'Admin');
  await page.fill('input[name=email]', 'admin@panel.com');
  await page.fill('input[name=password]', 'password123');
  await page.click('button.submit[type=submit]');
  await expect(page).toHaveURL('/');

  await page.goto('/forms/new');
  await page.locator('[data-form-title], input[name=title]').first().fill('Embedded form');
  await page.locator('[data-action=add-field]:visible').click();
  await page.locator('.field-card input[type=text], [data-field-id] input[type=text]').first().fill('Name');
  const list = page.locator('[data-embed-domains]');
  await list.fill('com');
  await page.click('[data-action=save-form]');
  await expect(page.locator('.field__error')).toContainText('com');

  await list.fill('https://www.otack.com.ua/promo\nlocalhost');
  await page.click('[data-action=save-form]');
  await expect(page).toHaveURL(/\/forms\/\d+$/);
  await expect(page.locator('[data-embed-domains]')).toHaveValue('otack.com.ua\nlocalhost');

  await page.goto('/forms');
  framed = (await page.locator('[data-url*="/f/"]').first().getAttribute('data-url'))!;
  await page.goto(siteUrl);
  await expect(page.frameLocator('iframe').locator('form')).toBeVisible();
});

test('active poll: no site shows it until the list on its page allows one', async ({ page }) => {
  await page.goto('/login');
  await page.fill('input[name=email]', 'admin@panel.com');
  await page.fill('input[name=password]', 'password123');
  await page.click('button.submit[type=submit]');
  await expect(page).toHaveURL('/');

  await page.goto('/polls/new');
  await page.locator('[data-title], [data-poll-title], input[name=title]').first().fill('Embedded poll');
  await page.click('[data-action=save-poll], [data-action=save]');
  await expect(page).toHaveURL(/\/polls\/\d+$/);
  const show = page.url();
  await post(page, show + '/activate');
  await page.goto(show + '?tab=embed');
  framed = (await page.locator('[data-action=copy-url]').getAttribute('data-url'))!;
  const header = async () => (await page.request.get(framed)).headers()['content-security-policy'];
  expect(await header()).toContain("frame-ancestors 'self';");

  await page.fill('[data-embed-domains]', 'localhost');
  await page.click('[data-action=save-embed]');
  await expect(page.locator('.toast--success')).toBeVisible();
  expect(await header()).toContain("frame-ancestors 'self' http://localhost:* https://localhost:*;");
  await page.goto(siteUrl);
  await expect(page.frameLocator('iframe').locator('form')).toBeVisible();
});
