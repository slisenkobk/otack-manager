/**
 * Visual Audit — full-page screenshots + behavioral checks
 * for the Otack Manager design refresh.
 *
 * Run:
 *   npx playwright test tests/e2e/visual-audit.spec.ts --reporter=list
 *
 * The tests live in ./visual-audit/*.ts and are registered here: they share one
 * database and run as one serial file, in the order below.
 */

import { test } from '@playwright/test';
import fs from 'fs';
import path from 'path';
import { ROOT } from './visual-audit/shared';
import { setupScreenTests } from './visual-audit/setup-screens';
import { projectScreenTests } from './visual-audit/project-screens';
import { adminScreenTests } from './visual-audit/admin-screens';
import { behaviourTests } from './visual-audit/behaviour';

test.describe.configure({ mode: 'serial' });

// ── Setup: wipe DB ────────────────────────────────────────────────

test.beforeAll(() => {
  fs.rmSync(path.join(ROOT, 'data/app.test.sqlite'), { force: true });
  fs.rmSync(path.join(ROOT, 'data/.schema.test'), { recursive: true, force: true });
  const uploadDir = path.join(ROOT, 'public/uploads-test');
  if (fs.existsSync(uploadDir)) {
    fs.readdirSync(uploadDir).forEach((f) => {
      const fp = path.join(uploadDir, f);
      if (fs.statSync(fp).isDirectory()) fs.rmSync(fp, { recursive: true });
      else fs.unlinkSync(fp);
    });
  }
});

setupScreenTests();
projectScreenTests();
adminScreenTests();
behaviourTests();
