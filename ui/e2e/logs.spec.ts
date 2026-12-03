import { expect, test } from '@playwright/test';

import { LOG_ROWS, mockPanel } from './fixtures';

const SUPERADMIN = {
  role: 'superadmin',
  rank: 4,
  can_write: true,
  can_admin: true,
  can_superadmin: true,
};

/**
 * Audit log screen.
 *
 * Two things are worth pinning: the row renders the change the API returns
 * (`field: old → new`, not a JSON blob) and the purge card exists only for a
 * superadmin — deleting history is instance-wide, so an admin must not see a
 * button that would answer 403.
 */
test.describe('audit log', () => {
  test('lists the events with actor, entity and the changed field', async ({ page }) => {
    await mockPanel(page);

    await page.goto('/app/logs');

    await expect(page.getByRole('heading', { name: 'Audit log' })).toBeVisible();
    await expect(page.getByText('admin@example.com')).toBeVisible();
    await expect(page.getByText('Status: In Use → In Stock')).toBeVisible();
    await expect(page.getByText('SN-0007')).toBeVisible();
    await expect(page.getByText(/Keeping 180 days of history/)).toBeVisible();
    await expect(page.getByText(/The log has never been trimmed/)).toBeVisible();
  });

  test('is reachable from the shell for an admin', async ({ page }) => {
    await mockPanel(page);

    await page.goto('/app/devices');
    await page.getByRole('link', { name: 'Audit log' }).click();

    await expect(page.getByRole('heading', { name: 'Audit log' })).toBeVisible();
  });

  test('filters by action and keeps the selected value', async ({ page }) => {
    await mockPanel(page);

    await page.goto('/app/logs');
    await page.locator('#logs-action').selectOption('update');

    await expect(page.locator('#logs-action')).toHaveValue('update');
    await expect(page.getByText('Status: In Use → In Stock')).toBeVisible();
  });

  test('offers the purge card to a superadmin, after a numbered confirmation', async ({ page }) => {
    await mockPanel(page, { session: { capabilities: SUPERADMIN } });
    const dialogs: string[] = [];
    page.on('dialog', (dialog) => {
      dialogs.push(dialog.message());
      void dialog.accept();
    });

    await page.goto('/app/logs');
    await expect(page.getByRole('heading', { name: 'Purge history' })).toBeVisible();

    await page.locator('#logs-purge-before').fill('2026-01-01');
    await page.getByRole('button', { name: 'Delete older events' }).click();

    await expect.poll(() => dialogs.length).toBeGreaterThan(0);
    expect(dialogs[0]).toContain('2 event(s) older than 2026-01-01');
    await expect(page.getByText('2 event(s) deleted.').first()).toBeVisible();
  });

  test('hides the purge card from a plain admin', async ({ page }) => {
    await mockPanel(page);

    await page.goto('/app/logs');

    await expect(page.getByRole('heading', { name: 'Audit log' })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Purge history' })).toHaveCount(0);
  });

  /**
   * `asset_events.changes` is free-form JSON. A row stored as `{"Status": null}`
   * used to make the cell read `pair[0]` of `null` while React rendered, and the
   * route ErrorBoundary replaced the whole screen with "Something went wrong!" —
   * one legacy field hid every event. The row now renders, with the side that was
   * not recorded marked (`—`), and a lone value reads as the new side.
   */
  test('renders a row whose stored change is not a pair', async ({ page }) => {
    const failures: string[] = [];
    page.on('console', (message) => {
      if (message.type() === 'error') {
        failures.push(message.text());
      }
    });
    page.on('pageerror', (error) => failures.push(error.message));

    await mockPanel(page, {
      logRows: [
        { ...LOG_ROWS[0], changes: { Status: null } },
        { ...LOG_ROWS[1], changes: { 'general.default_theme': 'dark' } },
      ],
    });

    await page.goto('/app/logs');

    await expect(page.getByRole('heading', { name: 'Audit log' })).toBeVisible();
    await expect(page.getByText('Status: — → —')).toBeVisible();
    await expect(page.getByText('general.default_theme: — → dark')).toBeVisible();
    expect(failures).toEqual([]);
  });
});
