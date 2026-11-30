import { test, expect } from '@playwright/test';
import { login } from './helpers';

/** REQ-DEMO-013 — the main path of the demo: deny by default, the connection and its live zones, no token shown. */
test.describe('DNS Kit demo', () => {
  test('a guest sees the sign-in prompt and the console commands, no connection', async ({ page }) => {
    await page.goto('/');
    await expect(page.getByTestId('demo-login-link')).toBeVisible();
    await expect(page.getByTestId('demo-connections')).toHaveCount(0);
    await expect(page.getByTestId('demo-commands')).toContainText('nowo:dns-kit:connection:list');
  });

  test('the admin sees the demo connection, its last four characters and its zones', async ({ page }) => {
    await login(page, 'admin');
    const row = page.getByTestId('demo-connection').first();
    await expect(row).toContainText('Demo Cloudflare');
    await expect(row).toContainText('cloudflare');
    await expect(row).toContainText(/\*\*\*\*[0-9a-f]{4}/);
    await expect(row).toContainText('active / active');
    const zones = row.getByTestId('demo-zones');
    await expect(zones).toContainText('example.com');
    await expect(zones).toContainText('example.org');
    await expect(zones).toContainText('münchen.example');
    await expect(zones).toContainText('pending');
    // Never more than the last four characters of the token in the page.
    const html = await page.content();
    expect(html).not.toMatch(/demo_[0-9a-f]{40}/);
  });

  test('the viewer may read the connections too', async ({ page }) => {
    await login(page, 'viewer');
    await expect(page.getByTestId('demo-connection').first()).toContainText('Demo Cloudflare');
  });

  test('a wrong password is refused with an error', async ({ page }) => {
    await page.goto('/login');
    await page.getByLabel('Username').fill('admin');
    await page.getByLabel('Password').fill('wrong');
    await page.getByTestId('login-form').getByRole('button', { name: 'Sign in' }).click();
    await expect(page.getByRole('alert')).toContainText('incorrect');
  });
});
