// Helpers and shared state of the QA walk (see ../qa-walk.spec.ts).
import { Page } from '@playwright/test';
import path from 'path';

export const ROOT = path.resolve(__dirname, '../../..');

export const SS = (name: string) => `test-results/qa-${name}.png`;

// Set by 4.0, read by the later sections.
export const state: { taskId: string | null } = { taskId: null };

let consoleErrors: string[] = [];
let networkErrors: string[] = [];

export function attachMonitors(page: Page) {
  page.on('console', (msg) => {
    if (msg.type() === 'error') {
      const text = msg.text();
      // Filter out known third-party noise
      if (!text.includes('favicon') && !text.includes('FontAwesome')) {
        consoleErrors.push(text);
      }
    }
  });
  page.on('response', (res) => {
    const status = res.status();
    const url = res.url();
    if (status >= 500) {
      networkErrors.push(`${status} ${url}`);
    }
  });
}

export function resetMonitors() {
  consoleErrors = [];
  networkErrors = [];
}

export function tinyPng(): Buffer {
  return Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=',
    'base64'
  );
}
