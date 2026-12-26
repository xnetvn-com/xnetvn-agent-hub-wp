const { test, expect } = require('@playwright/test');
const { loginAs, loginFresh, LOGINS, hubFor, installSecretCleanup, assertSafeArtifacts, isPutRequest } = require('./ui-helpers');

const EXPECTED_ROWS = Number(process.env.UI_FIXTURE_ROWS || '21');
const ARTIFACTS_DIR = process.env.RTL_ARTIFACTS_DIR;
// Resolve the lab site name from the configured base URL so a missing
// prerequisite message names the exact site this suite ran against.
const LAB_SITE = (() => {
	const match = /-(wp[0-9]+)\./.exec(new URL(process.env.BASE_URL || 'https://xnetvn-agent-hub-wp-wp69.vm-2-215.local').hostname);
	return match ? match[1] : 'wp69';
})();

test.afterEach(async ({ page }) => {
	await installSecretCleanup(page);
});

/**
 * Query owned key metadata through the published management API with the page
 * nonce. Only fixture-owned rows (by name marker) are counted, so parallel
 * suites on the shared lab cannot pollute the assertions. Never returns
 * secrets: only totals and per-owner active counts.
 */
async function keyTotals(page, query) {
	return page.evaluate(async search => {
		const response = await fetch(`/wp-json/xnetvn-agent-hub-wp/v1/keys?${search}`, {
			headers: { 'X-WP-Nonce': window.xnetvnAgentHubConfig.nonce },
		});
		const body = await response.json();
		const owned = body.filter(item => typeof item.name === 'string' && item.name.startsWith('xnetvn-ui-fx-'));
		const activeByOwner = {};
		for (const item of owned) {
			if (item.status === 'active') {
				activeByOwner[item.user_id] = (activeByOwner[item.user_id] || 0) + 1;
			}
		}
		return { status: response.status, total: owned.length, activeByOwner };
	}, query);
}

/** Numeric id of one exact fixture login. Numbers only, never credentials. */
async function userIdByLogin(page, login) {
	return page.evaluate(async wanted => {
		const response = await fetch(`/wp-json/wp/v2/users?search=${encodeURIComponent(wanted)}&per_page=100&context=edit&_fields=id,username`, {
			headers: { 'X-WP-Nonce': window.xnetvnAgentHubConfig.nonce },
		});
		if (!response.ok) {
			return -1;
		}
		const body = await response.json();
		if (!Array.isArray(body)) {
			return -1;
		}
		const ids = body
			.filter(entry => entry && entry.username === wanted)
			.map(entry => Number(entry.id));
		return ids.length === 1 && Number.isInteger(ids[0]) && ids[0] > 0 ? ids[0] : -1;
	}, login);
}

test('UI-FX-01 fixture actors log in with separate ownership and quota', async ({ page }) => {
	await loginAs(page, 'administrator');
	const hub = await hubFor(page, 'keys');
	await expect(hub.locator('[data-create]')).toHaveCount(0);
	await expect(hub.locator('[data-protected-personal-notice]')).toBeVisible();
	// The Keys view uses the same P08 shell tab bar; no tab roles and no personal site-keys strip exist.
	const nav = page.locator('nav.xnetvn-tabs');
	await expect(nav, 'section navigation on keys').toBeVisible();
	await expect(nav.locator('a'), 'section links on keys').toHaveCount(6);
	await expect(page.locator('[role="tablist"], [role="tab"]')).toHaveCount(0);
	await expect(page.locator('[data-view="site-keys"]')).toHaveCount(0);
	const totals = await keyTotals(page, 'all=true&per_page=100&state=all');
	expect(totals.status).toBe(200);
	expect(totals.total).toBe(EXPECTED_ROWS);
	for (const [owner, active] of Object.entries(totals.activeByOwner)) {
		expect(active, `active keys for owner ${owner}`).toBeLessThanOrEqual(10);
	}
	// The shell section navigation is one labelled nav with six links on every management view.
	for (const url of [
		'/wp-admin/admin.php?page=xnetvn-agent-hub-wp',
		'/wp-admin/admin.php?page=xnetvn-agent-hub-wp-keys',
		'/wp-admin/admin.php?page=xnetvn-agent-hub-wp-activity',
		'/wp-admin/admin.php?page=xnetvn-agent-hub-wp-tools',
		'/wp-admin/admin.php?page=xnetvn-agent-hub-wp-settings',
		'/wp-admin/admin.php?page=xnetvn-agent-hub-wp-help',
	]) {
		await page.goto(url);
		const nav = page.locator('nav.xnetvn-tabs');
		await expect(nav, `section navigation on ${url}`).toHaveCount(1);
		await expect(nav, `visible section navigation on ${url}`).toBeVisible();
		await expect(nav, `navigation label on ${url}`).toHaveAttribute('aria-label', 'Agent Hub sections');
		await expect(nav.locator('a'), `section links on ${url}`).toHaveCount(6);
		await expect(nav.locator('a[aria-current="page"]'), `current section link on ${url}`).toHaveCount(1);
		await expect(page.locator('[role="tablist"], [role="tab"]'), `no tab roles on ${url}`).toHaveCount(0);
	}

	await loginFresh(page, 'editor');
	await page.goto('/wp-admin/profile.php');
	await expect(page.locator('#user_login')).toHaveValue('xnetvn_ui_editor');
	const profile = await hubFor(page, 'profile');
	await expect(profile).toBeVisible();
	await expect(profile.locator('[data-create]')).toBeVisible();
	await page.goto('/wp-admin/admin.php?page=xnetvn-agent-hub-wp');
	await expect(page.locator('body')).toContainText('Sorry, you are not allowed to access this page.');

	await loginFresh(page, 'editor_b');
	await page.goto('/wp-admin/profile.php');
	await expect(page.locator('#user_login')).toHaveValue('xnetvn_ui_editor_b');
	await expect(await hubFor(page, 'profile')).toBeVisible();

	await loginFresh(page, 'subscriber');
	await expect(page.locator('#wp-admin-bar-my-account')).toContainText('xnetvn_ui_subscriber');
	await page.goto('/wp-admin/profile.php');
	await expect(page.locator('.xnetvn-agent-hub')).toHaveCount(0);
});

test('UI-FX-02 settings change restores the exact prior value', async ({ page }) => {
	await loginAs(page, 'administrator');
	const form = await hubFor(page, 'settings');
	const field = form.locator('#xnetvn-setting-rate_limit_key_per_min');
	const original = await field.inputValue();
	const next = original === '29' ? '28' : '29';
	await field.fill(next);
	const firstSave = page.waitForResponse(response => response.url().includes('/wp-json/xnetvn-agent-hub-wp/v1/settings') && isPutRequest(response.request()), { timeout: 15000 });
	await form.getByRole('button', { name: 'Save settings' }).click();
	expect((await firstSave).status()).toBe(200);
	await expect(field).toHaveValue(next);
	await page.reload();
	await expect(page.locator('#xnetvn-setting-rate_limit_key_per_min')).toHaveValue(next);
	const restoredForm = await hubFor(page, 'settings');
	await restoredForm.locator('#xnetvn-setting-rate_limit_key_per_min').fill(original);
	const secondSave = page.waitForResponse(response => response.url().includes('/wp-json/xnetvn-agent-hub-wp/v1/settings') && isPutRequest(response.request()), { timeout: 15000 });
	await restoredForm.getByRole('button', { name: 'Save settings' }).click();
	expect((await secondSave).status()).toBe(200);
	await expect(page.locator('#xnetvn-setting-rate_limit_key_per_min')).toHaveValue(original);

	await loginFresh(page, 'subscriber');
	await page.goto('/wp-admin/admin.php?page=xnetvn-agent-hub-wp-settings');
	await expect(page.locator('body')).toContainText('Sorry, you are not allowed to access this page.');

	await loginFresh(page, 'administrator');
	const restored = await hubFor(page, 'settings');
	await expect(restored.locator('#xnetvn-setting-rate_limit_key_per_min')).toHaveValue(original);
});

test.describe('UI-FX-03 hub views load on this lab site without console errors', () => {
	test.use({ viewport: { width: 1440, height: 900 } });
	for (const view of ['overview', 'keys', 'activity', 'tools', 'settings', 'help', 'profile', 'user-edit']) {
		test(`view ${view}`, async ({ page }) => {
			const errors = [];
			page.on('pageerror', error => errors.push(error.message));
			if (view === 'profile') {
				await loginAs(page, 'editor');
				await hubFor(page, 'profile');
			} else if (view === 'user-edit') {
				await loginAs(page, 'administrator');
				await page.goto('/wp-admin/profile.php');
				const editorId = await userIdByLogin(page, LOGINS.editor);
				expect(editorId).toBeGreaterThan(0);
				await page.goto(`/wp-admin/user-edit.php?user_id=${editorId}`);
				await expect(page.locator('.xnetvn-agent-hub[data-view="keys"]')).toBeVisible();
			} else {
				await loginAs(page, 'administrator');
				await hubFor(page, view);
			}
			expect(errors).toEqual([]);
		});
	}
});

test.describe('UI-FX-03 overview reflows at 390px', () => {
	test.use({ viewport: { width: 390, height: 844 } });
	test('overview reflows at 390px', async ({ page }) => {
		const errors = [];
		page.on('pageerror', error => errors.push(error.message));
		await loginAs(page, 'administrator');
		const hub = await hubFor(page, 'overview');
		await expect(hub.locator('[data-check-header]')).toBeVisible();
		expect(errors).toEqual([]);
	});
});

test('UI-FX-04 dataset rows match the prepared scenario and artifacts stay safe', async ({ page }) => {
	await loginAs(page, 'administrator');
	await hubFor(page, 'keys');
	const all = await keyTotals(page, 'all=true&per_page=100&state=all');
	// Runner flow is snapshot, pagination 21, seed, notice, e2e, restore: only
	// `pagination 21` creates the 21 owned rows, so fail fast when it is missing.
	if (all.status !== 200 || all.total === 0) {
		throw new Error(`UI fixture dataset missing (expected 21 owned rows, found ${all.total}). Run the fixture scenarios first: RTL_AGENT=codex python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" exec --dir /home/udev/xdev/projects/githubcom/wordpress/xnetvn-agent-hub-wp --name xnetvn-agent-hub-wp toolbox -- bash /work/infra/remote/run-wp.sh ${LAB_SITE} eval-file /work/tests/E2E/ui-fixture.php snapshot --use-include then the same command with pagination 21`);
	}
	const active = await keyTotals(page, 'all=true&per_page=100&state=active');
	const expired = await keyTotals(page, 'all=true&per_page=100&state=expired');
	const revoked = await keyTotals(page, 'all=true&per_page=100&state=revoked');
	expect(all.status).toBe(200);
	expect(all.total).toBe(EXPECTED_ROWS);
	expect(active.total + expired.total + revoked.total).toBe(EXPECTED_ROWS);
	if (ARTIFACTS_DIR) {
		await assertSafeArtifacts(ARTIFACTS_DIR);
	}
});
