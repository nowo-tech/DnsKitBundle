import { test, expect } from '@playwright/test';
import { mkdirSync } from 'node:fs';
import { resolve } from 'node:path';
import { login, waitForWebProfiler } from './helpers';

/** REQ-DEMO-013 — README screenshots (captured as PNG, converted to WebP by scripts/to-webp.mjs). */
const outDir = process.env.SCREENSHOT_DIR
  ? resolve(process.env.SCREENSHOT_DIR)
  : resolve(__dirname, '../../../../docs/images/demo');

test.beforeAll(() => {
  mkdirSync(outDir, { recursive: true });
});

test.describe('DNS Kit screenshots', () => {
  test.use({ viewport: { width: 1280, height: 1000 } });

  test('overview — the connection, its live zones and the console commands', async ({ page }) => {
    await login(page, 'admin');
    await page.goto('/');
    await expect(page.getByTestId('demo-connection').first()).toContainText('example.com');
    await waitForWebProfiler(page);
    await page.screenshot({ path: resolve(outDir, 'overview.png'), fullPage: true });
  });
});
