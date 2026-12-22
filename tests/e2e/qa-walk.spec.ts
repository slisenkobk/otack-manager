/**
 * QA Walk — comprehensive UI walkthrough.
 * Exercises every major feature end-to-end and captures bugs.
 *
 * Run:
 *   npx playwright test tests/e2e/qa-walk.spec.ts --reporter=list
 *
 * State: serial, DB reset in beforeAll.
 *
 * The sections live in ./qa-walk/*.ts and are registered here: the whole walk
 * shares one database and runs as one serial file, in the order below.
 */

import { test } from '@playwright/test';
import fs from 'fs';
import path from 'path';
import { ROOT, resetMonitors } from './qa-walk/shared';
import { authTests } from './qa-walk/auth';
import { projectTests } from './qa-walk/projects';
import { kanbanTests } from './qa-walk/kanban';
import { taskPageTests } from './qa-walk/task-page';
import { commentTests } from './qa-walk/comments';
import { attachmentAndTagTests } from './qa-walk/attachments';
import { adminPageTests } from './qa-walk/admin';
import { errorAndUxTests } from './qa-walk/checks';

test.describe.configure({ mode: 'serial' });

// ──────────────────────────────────────────────────────────────────
// Bootstrap DB
// ──────────────────────────────────────────────────────────────────

test.beforeAll(() => {
  fs.rmSync(path.join(ROOT, 'data/app.test.sqlite'), { force: true });
  fs.rmSync(path.join(ROOT, 'data/.schema.test'), { recursive: true, force: true });
  // wipe uploads
  const uploadDir = path.join(ROOT, 'public/uploads-test');
  if (fs.existsSync(uploadDir)) {
    fs.readdirSync(uploadDir).forEach((f) => {
      const fp = path.join(uploadDir, f);
      if (fs.statSync(fp).isDirectory()) fs.rmSync(fp, { recursive: true });
      else fs.unlinkSync(fp);
    });
  }
  resetMonitors();
});

authTests();
projectTests();
kanbanTests();
taskPageTests();
commentTests();
attachmentAndTagTests();
adminPageTests();
errorAndUxTests();
