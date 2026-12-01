import { test, expect } from '@playwright/test';
import { login } from './helpers';

/** REQ-DEMO-013 — the bundle's own pages (0.2.0): read from the snapshot, deny by default, no token shown. */
test.describe('DNS Kit pages', () => {
  test('a guest is sent to sign in', async ({ page }) => {
    await page.goto('/dns');
    await expect(page.getByTestId('login-form')).toBeVisible();
  });

  test('the admin sees the connection, its refresh state and the add action', async ({ page }) => {
    await login(page, 'admin');
    await page.goto('/dns');
    const list = page.getByTestId('dns-connections');
    await expect(list).toContainText('Demo Cloudflare');
    await expect(list.getByTestId('dns-refresh-state').first()).toContainText(/Up to date|Never refreshed|Refresh requested/);
    await expect(page.getByRole('link', { name: 'Add connection' }).first()).toBeVisible();
    const html = await page.content();
    expect(html).not.toMatch(/demo_[0-9a-f]{40}/);
  });

  test('the admin opens the zones and a zone with its records', async ({ page }) => {
    await login(page, 'admin');
    await page.goto('/dns/zones');
    await expect(page.getByTestId('dns-zones')).toContainText('example.com');
    await page.getByTestId('dns-zone-row').filter({ hasText: 'example.com' }).first().getByRole('link').first().click();
    await expect(page.getByTestId('dns-zone-facts')).toBeVisible();
    await expect(page.getByTestId('dns-zone')).toContainText('www.example.com');
  });

  test('the viewer reads but cannot add a connection', async ({ page }) => {
    await login(page, 'viewer');
    await page.goto('/dns');
    await expect(page.getByTestId('dns-connections')).toContainText('Demo Cloudflare');
    await expect(page.getByRole('link', { name: 'Add connection' })).toHaveCount(0);
    const response = await page.goto('/dns/connections/new');
    expect(response?.status()).toBe(403);
  });
});
