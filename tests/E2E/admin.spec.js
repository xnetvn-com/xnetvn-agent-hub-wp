/**
 * Admin profile smoke tests: secret clearing, keyboard safety and accessibility checks.
 */

const { test, expect } = require('@playwright/test');
const AxeBuilder = require('@axe-core/playwright').default;
const { installSecretCleanup } = require('./ui-helpers');

const ADMIN_LOGIN = process.env.XNETVN_TEST_LOGIN || 'admin';
const EDITOR_LOGIN = process.env.XNETVN_TEST_EDITOR_LOGIN || 'xnetvn_ui_editor';

async function signIn(page, login) {
	await page.goto('/wp-login.php');
	await page.locator('#user_login').fill(login);
	await page.locator('#user_pass').fill(process.env.XNETVN_TEST_PASSWORD || 'password');
	await page.locator('#wp-submit').click();
	await expect(page).toHaveURL(/wp-admin/);
}

test.afterEach(async ({ page }) => {
	// Playwright writes an accessibility snapshot on failures even with traces disabled.
	// Clear credential fields, React state and the Modal overlay before fixture teardown can collect it.
	await installSecretCleanup(page);
});

test('create, dismiss, reload, rotate and revoke with keyboard-safe secret clearing', async ({ page }) => {
	await signIn(page, EDITOR_LOGIN);
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));
	await page.goto('/wp-admin/profile.php');
	const hub = page.locator('.xnetvn-agent-hub[data-view="keys"]');
	await expect(hub).toBeVisible();
	const name = `Browser fixture ${Date.now()}`;
	await hub.locator('[data-field="name"]').fill(name);
	await hub.locator('[data-field="expires_in_days"]').fill('2');
	await hub.locator('[data-create]').click();
	// The key dialog is the WordPress Modal rendered in a body-level portal.
	const dialog = page.locator('[data-secret-dialog]');
	await expect(dialog).toBeVisible();
	const input = dialog.locator('[data-secret]');
	// Do not include credential values in assertion failure output or saved artifacts.
	expect(await input.evaluate(node => /^xnv_[a-z2-7]{12}_[A-Za-z0-9_-]{43}$/.test(node.value))).toBe(true);
	await expect(input).toBeFocused();
	await page.keyboard.press('Tab');
	await expect(dialog.locator('[data-copy]')).toBeFocused();
	await page.keyboard.press('Tab');
	await expect(dialog.locator('[data-saved]')).toBeFocused();
	await page.keyboard.press('Enter');
	await expect(dialog).not.toBeVisible();
	await expect(page.locator('[data-secret]')).toHaveCount(0);
	await expect(hub.locator('[data-create]')).toBeFocused();
	await page.reload();
	await expect(dialog).not.toBeVisible();
	await expect(page.locator('[data-secret-dialog]')).toHaveCount(0);
	await expect(page.locator('[data-secret]')).toHaveCount(0);
	const row = hub.locator('[data-keys] tr').filter({ hasText: name });
	await expect(row).toBeVisible();
	await row.getByRole('button', { name: 'Rotate key' }).click();
	const action = hub.locator('[data-action-dialog]');
	await expect(action).toBeVisible();
	await action.getByRole('button', { name: 'Confirm', exact: true }).click();
	await expect(dialog).toBeVisible();
	// Deliberately changed Escape row (old admin.spec.js:63-64): Escape no longer closes the key dialog.
	await page.keyboard.press('Escape');
	await expect(dialog).toBeVisible();
	expect(await input.evaluate(node => node.value.length > 0)).toBe(true);
	// The value clears only after the explicit "I have saved the key" control closes the dialog.
	await dialog.locator('[data-saved]').click();
	await expect(dialog).not.toBeVisible();
	await expect(page.locator('[data-secret]')).toHaveCount(0);
	await expect(page.locator('[data-secret-dialog]')).toHaveCount(0);
	const rows = hub.locator('[data-keys] tr').filter({ hasText: name });
	await expect(rows).toHaveCount(2);
	for (let index = 0; index < 2; index += 1) {
		await rows.nth(index).getByRole('button', { name: 'Revoke key' }).click();
		await action.getByRole('button', { name: 'Confirm', exact: true }).click();
		await expect(rows.nth(index)).toContainText('revoked');
	}
	expect(errors).toEqual([]);
});

test('plugin profile controls have no automated WCAG A/AA violations', async ({ page }) => {
	await signIn(page, EDITOR_LOGIN);
	await page.goto('/wp-admin/profile.php');
	await expect(page.locator('[data-create]')).toBeEnabled();
	const results = await new AxeBuilder({ page }).include('.xnetvn-agent-hub').withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
	expect(results.violations.map(violation => ({ id: violation.id, impact: violation.impact }))).toEqual([]);
});

test('administrator profile shows the refusal reason and the user-new.php link only with create_users', async ({ page }) => {
	await signIn(page, ADMIN_LOGIN);
	await page.goto('/wp-admin/profile.php');
	const notice = page.locator('[data-protected-personal-notice]');
	await expect(notice).toBeVisible();
	await expect(notice).toContainText('Administrators cannot hold a key');
	const link = notice.locator('a[href*="user-new.php"]');
	await expect(link).toHaveCount(1);
	await expect(link).toHaveAttribute('href', /user-new\.php/);
	await expect(page.locator('.xnetvn-agent-hub[data-view="keys"]')).toHaveCount(0);

	// An Editor lacks create_users: the account link is absent and no protected notice renders.
	await page.context().clearCookies();
	await signIn(page, EDITOR_LOGIN);
	await page.goto('/wp-admin/profile.php');
	await expect(page.locator('.xnetvn-agent-hub[data-view="keys"]')).toBeVisible();
	await expect(page.locator('[data-protected-personal-notice]')).toHaveCount(0);
	await expect(page.locator('.xnetvn-agent-hub a[href*="user-new.php"]')).toHaveCount(0);
});

test('overview, tools, keys, activity, settings and help load without console exceptions', async ({ page }) => {
	await signIn(page, ADMIN_LOGIN);
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));
	for (const view of ['', '-keys', '-tools', '-activity', '-settings', '-help']) {
		await page.goto(`/wp-admin/admin.php?page=xnetvn-agent-hub-wp${view}`);
		await expect(page.locator('#wpbody-content h1')).toBeVisible();
	}
	await page.goto('/wp-admin/admin.php?page=xnetvn-agent-hub-wp');
	await page.locator('[data-check-header]').click();
	await expect(page.locator('[data-header-result]')).toContainText('received');
	expect(errors).toEqual([]);
});

test('media settings expose bounded inputs and accessible labels', async ({ page }) => {
	await signIn(page, ADMIN_LOGIN);
	await page.goto('/wp-admin/admin.php?page=xnetvn-agent-hub-wp-settings');
	const root = page.locator('.xnetvn-agent-hub[data-view="settings"]');
	await expect(root).toBeVisible();
	for (const [name, min, max] of [
		['Data upload maximum bytes', '1024', '8388608'],
		['Maximum image pixels', '1000000', '100000000'],
	]) {
		const field = root.getByLabel(name, { exact: true });
		await expect(field).toHaveAttribute('min', min);
		await expect(field).toHaveAttribute('max', max);
	}
	const results = await new AxeBuilder({ page }).include('.xnetvn-agent-hub[data-view="settings"]').withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
	expect(results.violations).toEqual([]);
});
