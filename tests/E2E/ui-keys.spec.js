/**
 * UI-KY management coverage: owner-scoped listing, overlapping actions, secret dialogs
 * and current-password checks for destructive tiers.
 */

const { test, expect } = require('@playwright/test');
const { loginAs, loginFresh, LOGINS, installSecretCleanup } = require('./ui-helpers');
const { selectRevocableLeftovers } = require('./p13-fixtures');

const KEYS_URL = '/wp-admin/admin.php?page=xnetvn-agent-hub-wp-keys';
const RUN_TAG = 'run-' + process.pid + '-' + Date.now();
const UNCERTAIN_RESULT = 'The result is uncertain: the request may have completed. Reload the list, and if the new key appears, revoke it. Do not create a replacement before checking.';

test.afterEach(async ({ page }) => {
	await installSecretCleanup(page);
});

/** Synthetic key metadata for deterministic mutation tests. Never a secret. */
function syntheticRows(tag, count, ownerId) {
	const rows = [];
	for (let index = 0; index < count; index += 1) {
		rows.push({
			id: 7000 + index,
			name: `${tag} row ${index}`,
			key_id: `kid-${tag}-${index}`,
			user_id: ownerId,
			tier_max: 'read',
			toolsets: ['system'],
			created_at: '2026-10-01T00:00:00',
			last_used_at: null,
			expires_at: '2026-11-01T00:00:00',
			status: 'active',
		});
	}
	return rows;
}

function syntheticResult(tag) {
	return {
		key: {
			id: 7001,
			name: `${tag} synthetic`,
			key_id: `kid-${tag}-synthetic`,
			user_id: 2,
			tier_max: 'read',
			toolsets: ['system'],
			status: 'active',
		},
		secret: `SYNTHETIC-${tag}-VALUE`,
	};
}

/** Revoke the actor's own stale test keys from this run. Counts only, never secrets. */
async function revokeOwnLeftovers(page) {
	const actorId = await myId(page);
	const list = await page.evaluate(async () => {
		const nonce = window.xnetvnAgentHubConfig.nonce;
		const response = await fetch('/wp-json/xnetvn-agent-hub-wp/v1/keys?per_page=100', { headers: { 'X-WP-Nonce': nonce } });
		return response.json();
	});
	const revocable = selectRevocableLeftovers(list, actorId, RUN_TAG);
	let revoked = 0;
	for (const entry of revocable) {
		const status = await page.evaluate(async id => {
			const nonce = window.xnetvnAgentHubConfig.nonce;
			const response = await fetch(`/wp-json/xnetvn-agent-hub-wp/v1/keys/${Number(id)}`, { method: 'DELETE', headers: { 'X-WP-Nonce': nonce } });
			return response.status;
		}, Number(entry.id));
		if (status === 200) {
			revoked += 1;
		}
	}
	return revoked;
}

/** Current fixture user id. Numbers only, never credentials. */
async function myId(page) {
	return page.evaluate(async () => {
		const response = await fetch('/wp-json/wp/v2/users/me', {
			headers: { 'X-WP-Nonce': window.xnetvnAgentHubConfig.nonce },
		});
		const body = await response.json();
		return Number(body.id);
	});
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

/** Whether the live page DOM or browser storage carries anything shaped like a key. */
async function pageHoldsKeyMaterial(page) {
	return page.evaluate(() => {
		const pattern = /xnv_[a-z2-7]{12}_[A-Za-z0-9_-]{43}/;
		if (pattern.test(document.documentElement.outerHTML)) {
			return true;
		}
		const storage = [];
		for (let index = 0; index < localStorage.length; index += 1) {
			storage.push(localStorage.key(index), localStorage.getItem(localStorage.key(index)));
		}
		for (let index = 0; index < sessionStorage.length; index += 1) {
			storage.push(sessionStorage.key(index), sessionStorage.getItem(sessionStorage.key(index)));
		}
		return pattern.test(storage.join(' ')) || pattern.test(window.location.href);
	});
}

test('UI-KY-01 management filters scope the listing and profiles lock the owner', async ({ page }) => {
	const seen = [];
	await page.route('**/xnetvn-agent-hub-wp/v1/keys**', async route => {
		if (route.request().method() !== 'GET') {
			await route.continue();
			return;
		}
		seen.push(Object.fromEntries(new URL(route.request().url()).searchParams.entries()));
		await route.continue();
	});
	await loginAs(page, 'administrator');
	await page.goto(KEYS_URL);
	const root = page.locator('.xnetvn-agent-hub[data-view="keys"]');
	await expect(root).toBeVisible();

	const state = root.locator('[data-filter="state"]');
	await expect(state).toBeVisible();
	expect(await state.evaluate(node => Array.from(node.options).map(option => option.value))).toEqual(['all', 'active', 'expired', 'revoked']);
	const stateResponse = page.waitForResponse(response => response.url().includes('state=revoked') && response.request().method() === 'GET');
	await state.selectOption('revoked');
	await stateResponse;
	const byState = seen[seen.length - 1];
	expect(byState.state).toBe('revoked');
	expect(byState.page).toBe('1');
	expect(byState.per_page).toBe('20');

	const me = await myId(page);
	const owner = root.locator('[data-filter="owner"]');
	await expect(owner).toBeVisible();
	await owner.fill(String(me));
	const ownerResponse = page.waitForResponse(response => response.url().includes(`user_id=${me}`) && response.request().method() === 'GET');
	await root.locator('[data-apply]').click();
	await ownerResponse;
	const byOwner = seen[seen.length - 1];
	expect(byOwner.user_id).toBe(String(me));
	expect(byOwner.all).toBeUndefined();
	const clearResponse = page.waitForResponse(response => response.url().includes('all=true') && !response.url().includes('user_id') && response.request().method() === 'GET');
	await root.locator('[data-clear]').click();
	await clearResponse;
	expect(seen[seen.length - 1].all).toBe('true');

	const clean = await page.evaluate(async () => {
		const response = await fetch('/wp-json/xnetvn-agent-hub-wp/v1/keys?all=true&per_page=5', {
			headers: { 'X-WP-Nonce': window.xnetvnAgentHubConfig.nonce },
		});
		const text = await response.text();
		return !text.includes('"secret"');
	});
	expect(clean).toBe(true);

	await page.goto('/wp-admin/profile.php');
	await expect(page.locator('[data-protected-personal-notice]')).toBeVisible();
	await expect(page.locator('.xnetvn-agent-hub[data-view="keys"]')).toHaveCount(0);
	const editorId = await userIdByLogin(page, LOGINS.editor);
	expect(editorId).toBeGreaterThan(0);
	await page.goto(`/wp-admin/user-edit.php?user_id=${editorId}`);
	const edit = page.locator('.xnetvn-agent-hub[data-view="keys"]');
	await expect(edit).toBeVisible();
	await expect(edit.locator('[data-filter]')).toHaveCount(0);
	expect(await edit.getAttribute('data-all')).toBe('0');
	expect(await edit.getAttribute('data-user-id')).toBe(String(editorId));
	await page.unroute('**/xnetvn-agent-hub-wp/v1/keys**');
});

test('UI-KY-01 cross-owner keys stay denied while managers revoke scoped rows', async ({ page }) => {
	const name = `UI-KY cross ${Date.now()} ${RUN_TAG}`;
	await loginAs(page, 'editor');
	await page.goto('/wp-admin/profile.php');
	const hub = page.locator('.xnetvn-agent-hub[data-view="keys"]');
	await expect(hub).toBeVisible();
	await expect(hub.locator('[data-filter]')).toHaveCount(0);
	await revokeOwnLeftovers(page);
	await hub.locator('[data-field="name"]').fill(name);
	await hub.locator('[data-create]').click();
	const dialog = page.locator('[data-secret-dialog]');
	await expect(dialog).toBeVisible();
	expect(await dialog.locator('[data-secret]').evaluate(node => node.value.length > 0)).toBe(true);
	await dialog.locator('[data-saved]').click();
	await expect(dialog).not.toBeVisible();
	const owned = await page.evaluate(async wanted => {
		const nonce = window.xnetvnAgentHubConfig.nonce;
		const list = await (await fetch('/wp-json/xnetvn-agent-hub-wp/v1/keys?per_page=100', { headers: { 'X-WP-Nonce': nonce } })).json();
		const found = list.find(entry => entry.name === wanted);
		const me = await (await fetch('/wp-json/wp/v2/users/me', { headers: { 'X-WP-Nonce': nonce } })).json();
		return { id: found ? Number(found.id) : -1, me: Number(me.id) };
	}, name);
	expect(owned.id > 0).toBe(true);

	await loginFresh(page, 'editor_b');
	await page.goto('/wp-admin/profile.php');
	const other = page.locator('.xnetvn-agent-hub[data-view="keys"]');
	await expect(other).toBeVisible();
	await expect(other.locator('[data-keys]')).not.toContainText(name);
	const denied = await page.evaluate(async id => {
		const nonce = window.xnetvnAgentHubConfig.nonce;
		const get = await fetch(`/wp-json/xnetvn-agent-hub-wp/v1/keys/${id}`, { headers: { 'X-WP-Nonce': nonce } });
		const rotate = await fetch(`/wp-json/xnetvn-agent-hub-wp/v1/keys/${id}/rotate`, {
			method: 'POST',
			headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' },
			body: '{}',
		});
		const remove = await fetch(`/wp-json/xnetvn-agent-hub-wp/v1/keys/${id}`, { method: 'DELETE', headers: { 'X-WP-Nonce': nonce } });
		return { get: get.status, rotate: rotate.status, remove: remove.status };
	}, owned.id);
	expect(denied).toEqual({ get: 404, rotate: 404, remove: 404 });

	await loginFresh(page, 'administrator');
	await page.goto(KEYS_URL);
	const admin = page.locator('.xnetvn-agent-hub[data-view="keys"]');
	await expect(admin).toBeVisible();
	await admin.locator('[data-filter="owner"]').fill(String(owned.me));
	await admin.locator('[data-apply]').click();
	const row = admin.locator('[data-keys] tr').filter({ hasText: name });
	await expect(row).toBeVisible();
	await row.getByRole('button', { name: 'Revoke key' }).click();
	await admin.locator('[data-action-dialog]').getByRole('button', { name: 'Confirm', exact: true }).click();
	await expect(row).toContainText('revoked');
});

test('UI-KY-02 overlapping key actions send at most one mutation', async ({ page }) => {
	const mutations = [];
	await loginAs(page, 'editor');
	await page.goto('/wp-admin/profile.php');
	const ownerId = await myId(page);
	await page.route('**/xnetvn-agent-hub-wp/v1/keys**', async route => {
		const method = route.request().method();
		if (method !== 'GET') {
			mutations.push(`${method} ${new URL(route.request().url()).pathname}`);
		}
		if (method === 'POST' && route.request().url().includes('/rotate')) {
			await new Promise(resolve => setTimeout(resolve, 900));
			await route.fulfill({
				status: 201,
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify(syntheticResult('single')),
			});
			return;
		}
		if (method === 'GET') {
			await route.fulfill({
				status: 200,
				headers: { 'Content-Type': 'application/json', 'X-WP-Total': '2' },
				body: JSON.stringify(syntheticRows('UI-KY single', 2, ownerId)),
			});
			return;
		}
		await route.fulfill({
			status: 201,
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify(syntheticResult('single-create')),
		});
	});
	await page.goto('/wp-admin/profile.php');
	const root = page.locator('.xnetvn-agent-hub[data-view="keys"]');
	await expect(root).toBeVisible();
	await expect(root.locator('[data-keys] tr').first()).toContainText('UI-KY single row 0');

	await root.locator('[data-field="name"]').fill('UI-KY single create');
	// Wait before clicking: the fulfilled route can answer before a later listener.
	const createdResponse = page.waitForResponse(response => response.request().method() === 'POST' && response.url().includes('/v1/keys'));
	await root.locator('[data-create]').evaluate(node => { node.click(); node.click(); });
	await createdResponse;
	const created = page.locator('[data-secret-dialog]');
	await expect(created).toBeVisible();
	await created.locator('[data-saved]').click();
	await expect(created).not.toBeVisible();
	expect(mutations.filter(entry => entry === 'POST /wp-json/xnetvn-agent-hub-wp/v1/keys').length).toBe(1);

	const rows = root.locator('[data-keys] tr');
	await rows.nth(0).getByRole('button', { name: 'Rotate key' }).click();
	const action = root.locator('[data-action-dialog]');
	await expect(action).toBeVisible();
	await action.getByRole('button', { name: 'Confirm', exact: true }).click();
	await rows.nth(1).getByRole('button', { name: 'Revoke key' }).evaluate(node => node.click());
	await root.locator('[data-create]').evaluate(node => node.click());
	if (await action.isVisible()) {
		await action.getByRole('button', { name: 'Confirm', exact: true }).click();
	}
	await expect(page.locator('[data-secret-dialog]')).toBeVisible();
	expect(mutations.length).toBe(2);
	await page.locator('[data-secret-dialog]').locator('[data-saved]').click();
	await expect(page.locator('[data-create]')).toBeEnabled();
	await page.unroute('**/xnetvn-agent-hub-wp/v1/keys**');
});

test('UI-KY-02 lost responses stay uncertain and failed refreshes keep the secret', async ({ page }) => {
	let posts = 0;
	let gets = 0;
	await page.route('**/xnetvn-agent-hub-wp/v1/keys**', async route => {
		if (route.request().method() === 'POST') {
			posts += 1;
			await route.abort('failed');
			return;
		}
		if (route.request().method() === 'GET') {
			gets += 1;
		}
		await route.continue();
	});
	await loginAs(page, 'editor');
	await page.goto('/wp-admin/profile.php');
	const root = page.locator('.xnetvn-agent-hub[data-view="keys"]');
	await expect(root).toBeVisible();
	const baseline = gets;
	await root.locator('[data-field="name"]').fill('UI-KY uncertain');
	await root.locator('[data-create]').click();
	const status = root.locator('.xnetvn-status');
	await expect(status).toContainText(/uncertain/i);
	expect(posts).toBe(1);
	await expect(page.locator('[data-secret-dialog]')).not.toBeVisible();
	await expect.poll(() => Promise.resolve(gets > baseline ? 1 : 0), { timeout: 10000 }).toBe(1);
	await expect.poll(() => Promise.resolve(posts), { timeout: 3000 }).toBe(1);

	await page.unroute('**/xnetvn-agent-hub-wp/v1/keys**');
	await page.route('**/xnetvn-agent-hub-wp/v1/keys**', async route => {
		if (route.request().method() === 'POST') {
			await route.fulfill({
				status: 201,
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify(syntheticResult('refresh')),
			});
			return;
		}
		if (route.request().method() === 'GET') {
			await route.fulfill({
				status: 500,
				headers: { 'Content-Type': 'application/json' },
				body: '{}',
			});
			return;
		}
		await route.continue();
	});
	await root.locator('[data-field="name"]').fill('UI-KY refresh');
	await root.locator('[data-create]').click();
	const secret = page.locator('[data-secret-dialog]');
	await expect(secret).toBeVisible();
	await expect(status).toContainText(/refresh/i);
	expect(await status.textContent()).not.toContain('could not complete');
	expect(await secret.locator('[data-secret]').evaluate(node => node.value.length > 0)).toBe(true);
	await secret.locator('[data-saved]').click();
	await expect(secret).not.toBeVisible();
	await expect(page.locator('[data-secret-dialog]')).toHaveCount(0);
	await expect(page.locator('[data-secret]')).toHaveCount(0);
	await page.unroute('**/xnetvn-agent-hub-wp/v1/keys**');
});

test('UI-KY-03 secret dialogs keep focus and clear on close', async ({ page }) => {
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));
	await loginAs(page, 'editor');
	await page.goto('/wp-admin/profile.php');
	const root = page.locator('.xnetvn-agent-hub[data-view="keys"]');
	await expect(root).toBeVisible();
	const name = `UI-KY focus ${Date.now()} ${RUN_TAG}`;
	await revokeOwnLeftovers(page);
	await root.locator('[data-field="name"]').fill(name);
	await root.locator('[data-create]').click();
	const dialog = page.locator('[data-secret-dialog]');
	await expect(dialog).toBeVisible();
	const input = dialog.locator('[data-secret]');
	expect(await input.evaluate(node => node.value.length > 0)).toBe(true);
	await expect(input).toBeFocused();
	await page.keyboard.press('Tab');
	await expect(dialog.locator('[data-copy]')).toBeFocused();
	await page.keyboard.press('Shift+Tab');
	await expect(input).toBeFocused();
	await page.keyboard.press('Tab');
	await expect(dialog.locator('[data-copy]')).toBeFocused();
	await page.keyboard.press('Tab');
	await expect(dialog.locator('[data-saved]')).toBeFocused();
	await page.keyboard.press('Tab');
	// The WordPress Modal focus trap wraps focus back into the dialog; it never reaches a control outside the modal.
	expect(await dialog.evaluate(node => node.contains(document.activeElement))).toBe(true);
	await expect(input).toBeFocused();
	// Closing with "I have saved the key" clears the key from state and DOM and returns focus to Create.
	await dialog.locator('[data-saved]').click();
	await expect(dialog).not.toBeVisible();
	await expect(page.locator('[data-secret]')).toHaveCount(0);
	await expect(root.locator('[data-create]')).toBeFocused();
	await page.reload();
	await expect(page.locator('[data-secret-dialog]')).toHaveCount(0);
	await expect(page.locator('[data-secret]')).toHaveCount(0);
	const row = root.locator('[data-keys] tr').filter({ hasText: name });
	await expect(row).toBeVisible();
	await row.getByRole('button', { name: 'Rotate key' }).click();
	const action = root.locator('[data-action-dialog]');
	await expect(action).toBeVisible();
	await action.getByRole('button', { name: 'Confirm', exact: true }).click();
	await expect(dialog).toBeVisible();
	// Deliberately changed Escape row (old ui-keys.spec.js:392-393): Escape keeps the key dialog open.
	await page.keyboard.press('Escape');
	await expect(dialog).toBeVisible();
	expect(await input.evaluate(node => node.value.length > 0)).toBe(true);
	// Closing with "I have saved the key" clears the value from state and DOM.
	await dialog.locator('[data-saved]').click();
	await expect(dialog).not.toBeVisible();
	await expect(page.locator('[data-secret-dialog]')).toHaveCount(0);
	await expect(page.locator('[data-secret]')).toHaveCount(0);
	const rows = root.locator('[data-keys] tr').filter({ hasText: name });
	await expect(rows).toHaveCount(2);
	for (let index = 0; index < 2; index += 1) {
		await rows.nth(index).getByRole('button', { name: 'Revoke key' }).click();
		await action.getByRole('button', { name: 'Confirm', exact: true }).click();
		await expect(rows.nth(index)).toContainText('revoked');
	}
	expect(errors).toEqual([]);
});

test('UI-KY-04 destructive tiers require the current password and strangers are denied', async ({ page }) => {
	await loginAs(page, 'editor');
	await page.goto('/wp-admin/profile.php');
	const root = page.locator('.xnetvn-agent-hub[data-view="keys"]');
	await expect(root).toBeVisible();
	const password = process.env.XNETVN_TEST_PASSWORD;
	expect(typeof password === 'string' && password.length > 0).toBe(true);
	await revokeOwnLeftovers(page);
	const tier = root.locator('[data-field="tier_max"]');
	const group = root.locator('[data-password-group]');
	const current = root.locator('[data-field="current_password"]');
	expect(await group.evaluate(node => {
		const details = document.querySelector('details[data-group-advanced]');
		return Boolean(details) && !details.contains(node);
	})).toBe(true);
	await tier.selectOption('destructive');
	await expect(group).toBeVisible();
	expect(await current.evaluate(node => node.required)).toBe(true);
	await tier.selectOption('read');
	await expect(group).not.toBeVisible();
	expect(await current.evaluate(node => node.value.length)).toBe(0);
	await tier.selectOption('destructive');
	await root.locator('[data-field="name"]').fill(`UI-KY tier ${Date.now()} ${RUN_TAG}`);
	await current.fill(password);
	await root.locator('[data-create]').click();
	const dialog = page.locator('[data-secret-dialog]');
	await expect(dialog).toBeVisible();
	expect(await current.evaluate(node => node.value.length)).toBe(0);
	await dialog.locator('[data-saved]').click();
	await expect(dialog).not.toBeVisible();
	const created = root.locator('[data-keys] tr').filter({ hasText: 'UI-KY tier ' }).first();
	await expect(created).toBeVisible();
	// Rotating a destructive key asks for the current password in the confirmation dialog.
	const action = root.locator('[data-action-dialog]');
	await created.getByRole('button', { name: 'Rotate key' }).click();
	await expect(action).toBeVisible();
	await expect(action.locator('[data-action-password-group]')).toBeVisible();
	expect(await action.locator('#xnetvn-action-password').evaluate(node => node.required)).toBe(true);
	await action.getByRole('button', { name: 'Cancel', exact: true }).click();
	await expect(action).not.toBeVisible();
	await created.getByRole('button', { name: 'Revoke key' }).click();
	await action.getByRole('button', { name: 'Confirm', exact: true }).click();
	await expect(created).toContainText('revoked');

	await loginFresh(page, 'subscriber');
	await page.goto(KEYS_URL);
	// WordPress refuses the screen before the plugin renders it: no hub markup and a denial.
	await expect(page.locator('.xnetvn-agent-hub')).toHaveCount(0);
	await expect(page.locator('body')).toContainText(/not allowed to access this page|You cannot manage Agent Hub/);
	await page.goto('/wp-admin/profile.php');
	await expect(page.locator('.xnetvn-agent-hub')).toHaveCount(0);
});

test('UI-KY-05 markup in a key name stays text and a refused creation clears the password', async ({ page }) => {
	const markup = '<img src="x" onerror="window.__uiKeyMarkup = 1"><b>UI-KY markup</b>';
	let posts = 0;
	await loginAs(page, 'editor');
	await page.goto('/wp-admin/profile.php');
	const ownerId = await myId(page);
	await page.route('**/xnetvn-agent-hub-wp/v1/keys**', async route => {
		if (route.request().method() === 'GET') {
			const rows = syntheticRows('UI-KY markup', 1, ownerId);
			rows[0].name = markup;
			await route.fulfill({
				status: 200,
				headers: { 'Content-Type': 'application/json', 'X-WP-Total': '1' },
				body: JSON.stringify(rows),
			});
			return;
		}
		posts += 1;
		await route.fulfill({
			status: 403,
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify({ code: 'xnetvn_agent_hub_wp_reauthentication_required', message: 'Refused', data: { status: 403 } }),
		});
	});
	await page.goto('/wp-admin/profile.php');
	const root = page.locator('.xnetvn-agent-hub[data-view="keys"]');
	const row = root.locator('[data-keys] tr').first();
	await expect(row).toContainText(markup);
	await row.getByRole('button', { name: 'Revoke key' }).click();
	const message = root.locator('[data-action-message]');
	await expect(message).toContainText(markup);
	expect(await root.locator('[data-keys] img, [data-keys] b, [data-action-message] img, [data-action-message] b').count()).toBe(0);
	expect(await page.evaluate(() => window.__uiKeyMarkup)).toBeUndefined();
	await page.keyboard.press('Escape');

	const password = root.locator('[data-field="current_password"]');
	await root.locator('[data-field="tier_max"]').selectOption('destructive');
	await root.locator('[data-field="name"]').fill('UI-KY refused');
	await password.fill('UI-KY-unused-password');
	await root.locator('[data-create]').click();
	await expect.poll(() => posts).toBe(1);
	await expect.poll(() => password.evaluate(node => node.value.length)).toBe(0);
	await expect(page.locator('[data-secret-dialog]')).not.toBeVisible();
	expect(posts).toBe(1);
	await page.unroute('**/xnetvn-agent-hub-wp/v1/keys**');
});

test('UI-KY-06 the key dialog ignores Escape and outside clicks and closes only through "I have saved the key"', async ({ page }) => {
	await loginAs(page, 'editor');
	await page.goto('/wp-admin/profile.php');
	const root = page.locator('.xnetvn-agent-hub[data-view="keys"]');
	await expect(root).toBeVisible();
	await revokeOwnLeftovers(page);
	await root.locator('[data-field="name"]').fill(`UI-KY dialog ${Date.now()} ${RUN_TAG}`);
	await root.locator('[data-create]').click();
	const dialog = page.locator('[data-secret-dialog]');
	await expect(dialog).toBeVisible();
	const secret = dialog.locator('[data-secret]');
	expect(await secret.evaluate(node => node.value.length > 0)).toBe(true);

	await page.keyboard.press('Escape');
	await expect(dialog).toBeVisible();
	expect(await secret.evaluate(node => node.value.length > 0)).toBe(true);

	const overlay = page.locator('.xnetvn-secret-overlay');
	await expect(overlay).toBeVisible();
	await page.mouse.click(2, 2);
	await expect(dialog).toBeVisible();
	expect(await secret.evaluate(node => node.value.length > 0)).toBe(true);

	await expect(dialog.getByRole('button', { name: 'Close' })).toHaveCount(0);
	await dialog.getByRole('button', { name: 'I have saved the key', exact: true }).click();
	await expect(dialog).not.toBeVisible();
	await expect(page.locator('[data-secret-dialog]')).toHaveCount(0);
	await expect(page.locator('[data-secret]')).toHaveCount(0);
	expect(await pageHoldsKeyMaterial(page)).toBe(false);
});

test('UI-KY-07 a lost create answer shows the exact uncertain-result copy and sends no second request', async ({ page }) => {
	let posts = 0;
	let gets = 0;
	await page.route('**/xnetvn-agent-hub-wp/v1/keys**', async route => {
		if (route.request().method() === 'POST') {
			posts += 1;
			await route.abort('failed');
			return;
		}
		if (route.request().method() === 'GET') {
			gets += 1;
		}
		await route.continue();
	});
	await loginAs(page, 'editor');
	await page.goto('/wp-admin/profile.php');
	const root = page.locator('.xnetvn-agent-hub[data-view="keys"]');
	await expect(root).toBeVisible();
	const status = root.locator('.xnetvn-status');
	const baselineGets = gets;
	await root.locator('[data-field="name"]').fill(`UI-KY uncertain ${Date.now()} ${RUN_TAG}`);
	await root.locator('[data-create]').click();
	await expect(status).toHaveText(UNCERTAIN_RESULT);
	expect(posts).toBe(1);
	await expect.poll(() => Promise.resolve(gets > baselineGets ? 1 : 0), { timeout: 10000 }).toBe(1);
	await expect(page.locator('[data-secret-dialog]')).not.toBeVisible();
	expect(posts).toBe(1);
	await page.unroute('**/xnetvn-agent-hub-wp/v1/keys**');
});

test('UI-KY-07 a lost rotate answer shows the exact uncertain-result copy and sends no second request', async ({ page }) => {
	await loginAs(page, 'editor');
	await page.goto('/wp-admin/profile.php');
	const ownerId = await myId(page);
	let rotatePosts = 0;
	let reloads = 0;
	await page.route('**/xnetvn-agent-hub-wp/v1/keys**', async route => {
		const method = route.request().method();
		if (method === 'GET') {
			reloads += 1;
			await route.fulfill({
				status: 200,
				headers: { 'Content-Type': 'application/json', 'X-WP-Total': '1' },
				body: JSON.stringify(syntheticRows('UI-KY rotate lost', 1, ownerId)),
			});
			return;
		}
		if (method === 'POST' && new URL(route.request().url()).pathname.endsWith('/rotate')) {
			rotatePosts += 1;
			await route.abort('failed');
			return;
		}
		await route.continue();
	});
	await page.reload();
	const root = page.locator('.xnetvn-agent-hub[data-view="keys"]');
	await expect(root.locator('[data-keys] tr').first()).toContainText('UI-KY rotate lost row 0');
	const status = root.locator('.xnetvn-status');
	const baselineReloads = reloads;
	await root.locator('[data-keys] tr').first().getByRole('button', { name: 'Rotate key' }).click();
	const action = root.locator('[data-action-dialog]');
	await action.getByRole('button', { name: 'Confirm', exact: true }).click();
	await expect(status).toHaveText(UNCERTAIN_RESULT);
	expect(rotatePosts).toBe(1);
	await expect.poll(() => Promise.resolve(reloads > baselineReloads ? 1 : 0), { timeout: 10000 }).toBe(1);
	await expect.poll(() => Promise.resolve(rotatePosts), { timeout: 3000 }).toBe(1);
	await expect(page.locator('[data-secret-dialog]')).not.toBeVisible();
	expect(rotatePosts).toBe(1);
	await page.unroute('**/xnetvn-agent-hub-wp/v1/keys**');
});

test('UI-KY-08 pagehide, Back and a failed request leave no key material behind', async ({ page }) => {
	await loginAs(page, 'editor');
	await page.goto('/wp-admin/profile.php');
	const root = page.locator('.xnetvn-agent-hub[data-view="keys"]');
	await expect(root).toBeVisible();
	await revokeOwnLeftovers(page);
	await root.locator('[data-field="name"]').fill(`UI-KY back ${Date.now()} ${RUN_TAG}`);
	await root.locator('[data-create]').click();
	const dialog = page.locator('[data-secret-dialog]');
	await expect(dialog).toBeVisible();
	const secret = dialog.locator('[data-secret]');
	expect(await secret.evaluate(node => node.value.length > 0)).toBe(true);
	await page.evaluate(() => window.dispatchEvent(new Event('pagehide')));
	// pagehide clears secret state and unmounts the Modal through React, leaving no key in the DOM.
	await expect(dialog).not.toBeVisible();
	await expect(page.locator('[data-secret-dialog]')).toHaveCount(0);
	await expect(page.locator('[data-secret]')).toHaveCount(0);
	expect(await pageHoldsKeyMaterial(page)).toBe(false);

	await page.goto('/wp-admin/admin.php?page=xnetvn-agent-hub-wp-help');
	await page.goBack();
	await expect(page.locator('.xnetvn-agent-hub[data-view="keys"]')).toBeVisible();
	expect(await pageHoldsKeyMaterial(page)).toBe(false);

	await page.route('**/xnetvn-agent-hub-wp/v1/keys', async route => {
		if (route.request().method() === 'POST') {
			await route.fulfill({ status: 500, headers: { 'Content-Type': 'application/json' }, body: '{}' });
			return;
		}
		await route.continue();
	});
	await root.locator('[data-field="name"]').fill(`UI-KY failed ${Date.now()} ${RUN_TAG}`);
	await root.locator('[data-create]').click();
	await expect(page.locator('[data-secret-dialog]')).not.toBeVisible();
	expect(await pageHoldsKeyMaterial(page)).toBe(false);
	await page.unroute('**/xnetvn-agent-hub-wp/v1/keys');
});

test('UI-KY-09 Enter in the key section does not submit the profile form and every button is type button', async ({ page }) => {
	await loginAs(page, 'editor');
	await page.goto('/wp-admin/profile.php');
	const root = page.locator('.xnetvn-agent-hub[data-view="keys"]');
	await expect(root).toBeVisible();
	await expect(root.locator('form')).toHaveCount(0);
	expect(await root.evaluate(node => Boolean(node.closest('form#your-profile')))).toBe(true);
	const types = await root.locator('button').evaluateAll(nodes => nodes.map(node => node.getAttribute('type')));
	expect(types.length).toBeGreaterThan(0);
	expect(types.every(type => type === 'button')).toBe(true);

	const requests = [];
	const navigations = [];
	page.on('request', request => {
		if (request.method() !== 'GET') {
			requests.push(`${request.method()} ${new URL(request.url()).pathname}`);
		}
	});
	page.on('framenavigated', frame => {
		if (frame === page.mainFrame()) {
			navigations.push(frame.url());
		}
	});
	await root.locator('[data-field="name"]').fill(`UI-KY enter ${Date.now()}`);
	await root.locator('[data-field="name"]').press('Enter');
	await page.waitForTimeout(400);
	expect(navigations).toEqual([]);
	expect(requests).toEqual([]);
	await expect(page).toHaveURL(/\/wp-admin\/profile\.php$/);
	await expect(root.locator('[data-field="expires_in_days"]')).toBeVisible();
});

test('UI-KY-10 rotation and revocation ask for confirmation before any mutation', async ({ page }) => {
	await loginAs(page, 'editor');
	await page.goto('/wp-admin/profile.php');
	const root = page.locator('.xnetvn-agent-hub[data-view="keys"]');
	await expect(root).toBeVisible();
	await revokeOwnLeftovers(page);
	const name = `UI-KY confirm ${Date.now()} ${RUN_TAG}`;
	await root.locator('[data-field="name"]').fill(name);
	await root.locator('[data-create]').click();
	const dialog = page.locator('[data-secret-dialog]');
	await expect(dialog).toBeVisible();
	await dialog.locator('[data-saved]').click();
	await expect(dialog).not.toBeVisible();

	const row = root.locator('[data-keys] tr').filter({ hasText: name });
	await expect(row).toBeVisible();
	const mutations = [];
	page.on('request', request => {
		const path = new URL(request.url()).pathname;
		if (request.method() !== 'GET' && path.includes('/v1/keys/')) {
			mutations.push(`${request.method()} ${path}`);
		}
	});
	const action = root.locator('[data-action-dialog]');
	await row.getByRole('button', { name: 'Rotate key' }).click();
	await expect(action).toBeVisible();
	await expect(action.locator('[data-action-message]')).toContainText(`Rotate "${name}"?`);
	expect(mutations).toEqual([]);
	await action.getByRole('button', { name: 'Cancel', exact: true }).click();
	await expect(action).not.toBeVisible();
	expect(mutations).toEqual([]);

	await row.getByRole('button', { name: 'Revoke key' }).click();
	await expect(action).toBeVisible();
	await expect(action.locator('[data-action-message]')).toContainText(`Revoke "${name}"?`);
	expect(mutations).toEqual([]);
	await action.getByRole('button', { name: 'Cancel', exact: true }).click();
	await expect(action).not.toBeVisible();
	expect(mutations).toEqual([]);

	await row.getByRole('button', { name: 'Revoke key' }).click();
	await action.getByRole('button', { name: 'Confirm', exact: true }).click();
	await expect(row).toContainText('revoked');
});

test('UI-KY-11 the protected notice keeps its refusal reason and links to user-new.php only with create_users', async ({ page }) => {
	await loginFresh(page, 'administrator');
	await page.goto('/wp-admin/profile.php');
	const notice = page.locator('[data-protected-personal-notice]');
	await expect(notice).toBeVisible();
	await expect(notice).toContainText('MCP keys are not available for this account.');
	await expect(notice).toContainText('Administrators cannot hold a key');
	const link = notice.locator('a[href*="user-new.php"]');
	await expect(link).toHaveCount(1);
	await expect(link).toHaveAttribute('href', /\/wp-admin\/user-new\.php$/);
	await expect(page.locator('.xnetvn-agent-hub[data-view="keys"]')).toHaveCount(0);

	await loginFresh(page, 'editor');
	await page.goto('/wp-admin/profile.php');
	await expect(page.locator('.xnetvn-agent-hub[data-view="keys"]')).toBeVisible();
	await expect(page.locator('[data-protected-personal-notice]')).toHaveCount(0);
	await expect(page.locator('.xnetvn-agent-hub a[href*="user-new.php"], [data-protected-personal-notice] a[href*="user-new.php"]')).toHaveCount(0);
});

test('UI-KY-12 the key dialog shows the baseline warning and the sentence that the key is never shown again', async ({ page }) => {
	await loginAs(page, 'editor');
	await page.goto('/wp-admin/profile.php');
	const root = page.locator('.xnetvn-agent-hub[data-view="keys"]');
	await expect(root).toBeVisible();
	await root.locator('[data-field="name"]').fill(`UI-KY copy ${Date.now()} ${RUN_TAG}`);
	await root.locator('[data-create]').click();
	const dialog = page.locator('[data-secret-dialog]');
	await expect(dialog).toBeVisible();
	// Assert on the copy nodes only: a dialog snapshot would carry the visible key value.
	await expect(dialog.locator('#xnetvn-secret-title')).toHaveText('Save your new key now');
	const help = dialog.locator('#xnetvn-secret-help');
	await expect(help).toContainText('This key is shown once. Closing this window clears it. Copy it now and store it securely.');
	await expect(help).toContainText('This key cannot be shown again: the key is never shown again after the dialog closes.');
	await expect(dialog.getByRole('button', { name: 'Copy key', exact: true })).toHaveCount(1);
	await expect(dialog.getByRole('button', { name: 'I have saved the key', exact: true })).toHaveCount(1);
	await dialog.getByRole('button', { name: 'I have saved the key', exact: true }).click();
	await expect(dialog).not.toBeVisible();
	await revokeOwnLeftovers(page);
});

test('UI-KY-13 the profile create form shows the default expiry min(90, max_key_lifetime_days)', async ({ page }) => {
	await loginAs(page, 'administrator');
	await page.goto('/wp-admin/admin.php?page=xnetvn-agent-hub-wp-settings');
	const root = page.locator('.xnetvn-agent-hub[data-view="settings"]');
	await expect(root).toBeVisible();
	const maxDays = await page.evaluate(async () => {
		const response = await fetch('/wp-json/xnetvn-agent-hub-wp/v1/settings', {
			headers: { 'X-WP-Nonce': window.xnetvnAgentHubConfig.nonce },
		});
		const body = await response.json();
		return Number(body.max_key_lifetime_days);
	});
	expect(Number.isInteger(maxDays) && maxDays > 0).toBe(true);

	await loginFresh(page, 'editor');
	await page.goto('/wp-admin/profile.php');
	const hub = page.locator('.xnetvn-agent-hub[data-view="keys"]');
	await expect(hub).toBeVisible();
	const expected = Math.min(90, maxDays);
	const days = hub.locator('[data-field="expires_in_days"]');
	await expect(days).toHaveValue(String(expected));
	await expect(days).toHaveAttribute('max', String(maxDays));
	await expect(hub.locator('[data-default-expiry]')).toContainText(`Keys expire after ${expected} days by default`);
	await expect(hub.locator('[data-default-expiry]')).toContainText(`the longest allowed lifetime is ${maxDays} days`);
});

/** One visible field error: exact text, link to its control and optionally the focus. */
async function expectFieldError(root, control, id, text, { focused = true } = {}) {
	await expect(root.locator(`#${id}`)).toHaveText(text);
	await expect(root.locator(`#${id}`)).toHaveAttribute('role', 'alert');
	await expect(control).toHaveAttribute('aria-invalid', 'true');
	expect((await control.getAttribute('aria-describedby') || '').split(' ')).toContain(id);
	if (focused) {
		await expect(control).toBeFocused();
	}
}

/** No field error is left and the control is not marked. */
async function expectNoFieldError(root, control, id) {
	await expect(root.locator(`#${id}`)).toHaveCount(0);
	await expect(control).not.toHaveAttribute('aria-invalid', /.*/);
	expect((await control.getAttribute('aria-describedby') || '').split(' ')).not.toContain(id);
}

test('UI-KY-14 key errors name the password, the limit and the network', async ({ page }) => {
	const IP_TEXT = 'Enter one network per line with its prefix length, for example 203.0.113.0/24.';
	const PASSWORD_TEXT = 'The current password is not correct. Enter it again.';
	let posts = 0;
	page.on('request', request => {
		if (request.method() === 'POST' && request.url().includes('/v1/keys')) {
			posts += 1;
		}
	});
	await loginAs(page, 'editor');
	await page.goto('/wp-admin/profile.php');
	const root = page.locator('.xnetvn-agent-hub[data-view="keys"]');
	await expect(root).toBeVisible();
	const name = root.locator('[data-field="name"]');
	const tier = root.locator('[data-field="tier_max"]');
	const password = root.locator('[data-field="current_password"]');
	const network = root.locator('[data-field="ip_allowlist"]');
	const create = root.locator('[data-create]');
	const status = root.locator('.xnetvn-status');

	// The browser answers these without a request.
	for (const value of ['', '   ']) {
		await name.fill(value);
		await create.click();
		await expectFieldError(root, name, 'xnetvn-key-name-error', 'Enter a key name.');
	}
	await name.fill('UI-KY errors');
	await expectNoFieldError(root, name, 'xnetvn-key-name-error');
	await root.locator('[data-group-advanced] summary').click();
	await network.fill('203.0.113.0/24\nnot-a-network');
	await root.locator('[data-group-advanced] summary').click();
	await expect(network).toBeHidden();
	await create.click();
	await expect(network).toBeVisible();
	await expectFieldError(root, network, 'xnetvn-key-ip-error', IP_TEXT);
	expect((await network.getAttribute('aria-describedby')).split(' ')).toContain('xnetvn-ip-help');
	await network.fill('');
	await expectNoFieldError(root, network, 'xnetvn-key-ip-error');
	expect(posts).toBe(0);

	// The real server refuses a wrong password.
	await tier.selectOption('destructive');
	await password.fill('deliberately-wrong');
	const refused = page.waitForResponse(response => response.request().method() === 'POST' && response.url().includes('/v1/keys'));
	await create.click();
	expect((await refused).status()).toBe(403);
	await expectFieldError(root, password, 'xnetvn-key-password-error', PASSWORD_TEXT);
	expect(await password.evaluate(node => node.value.length)).toBe(0);
	await expect(status).toHaveText('');
	await password.press('a');
	await expectNoFieldError(root, password, 'xnetvn-key-password-error');
	expect(posts).toBe(1);

	// The remaining answers are synthetic.
	const ownerId = await myId(page);
	let answer = { status: 403, code: 'xnetvn_agent_hub_wp_reauthentication_required' };
	await page.route('**/xnetvn-agent-hub-wp/v1/keys**', async route => {
		const list = route.request().method() === 'GET';
		await route.fulfill({
			status: list ? 200 : answer.status,
			headers: { 'Content-Type': 'application/json', 'X-WP-Total': '1' },
			body: JSON.stringify(list ? syntheticRows('UI-KY errors', 1, ownerId) : { code: answer.code, message: 'Refused', data: { status: answer.status } }),
		});
	});
	await page.reload();
	await name.fill('UI-KY errors');
	await tier.selectOption('destructive');
	await password.fill('deliberately-wrong');
	await create.click();
	await expectFieldError(root, password, 'xnetvn-key-password-error', PASSWORD_TEXT);
	await tier.selectOption('read');
	await expect(root.locator('#xnetvn-key-password-error')).toHaveCount(0);

	answer = { status: 429, code: 'xnetvn_agent_hub_wp_rate_limited' };
	await create.click();
	await expect(status).toHaveText('Too many attempts. Wait two minutes and try again.');
	answer = { status: 409, code: 'xnetvn_agent_hub_wp_key_limit' };
	await create.click();
	await expect(status).toHaveText('This account already has the highest number of active keys allowed. Revoke a key first.');
	answer = { status: 400, code: 'xnetvn_agent_hub_wp_invalid_key' };
	await create.click();
	await expect(status).toHaveText('The key was not created. Check the key name, the expiry and the blocked abilities.');
	await expect(root.locator('.xnetvn-field-error')).toHaveCount(0);
	await root.locator('[data-group-advanced] summary').click();
	await network.fill('203.0.113.0/24');
	await create.click();
	await expectFieldError(root, network, 'xnetvn-key-ip-error', IP_TEXT);
	await expect(status).toHaveText('');

	answer = { status: 403, code: 'xnetvn_agent_hub_wp_reauthentication_required' };
	await root.locator('[data-keys] tr').first().getByRole('button', { name: 'Rotate key' }).click();
	await root.locator('[data-action-dialog]').getByRole('button', { name: 'Confirm', exact: true }).click();
	await expect(status).toHaveText('The key was not rotated because the current password is not correct. Choose Rotate key to try again.');
	answer = { status: 403, code: 'xnetvn_agent_hub_wp_forbidden' };
	await network.fill('');
	await create.click();
	await expect(status).toHaveText('Your session may have expired. Reload the page and log in again.');
	await page.unroute('**/xnetvn-agent-hub-wp/v1/keys**');
});

test('UI-KY-15 a malformed owner filter is reported and not sent', async ({ page }) => {
	const OWNER_TEXT = 'Enter a whole number of 1 or more.';
	let reads = 0;
	page.on('request', request => {
		if (request.method() === 'GET' && request.url().includes('/v1/keys')) {
			reads += 1;
		}
	});
	await loginAs(page, 'administrator');
	await page.goto(KEYS_URL);
	const root = page.locator('.xnetvn-agent-hub[data-view="keys"]');
	const rows = root.locator('[data-keys] tr');
	await expect(rows.nth(1)).toBeVisible();
	const shown = await rows.count();
	const owner = root.locator('[data-filter="owner"]');
	const state = root.locator('[data-filter="state"]');
	const baseline = reads;
	for (const value of ['-5', '0', '1.5']) {
		await owner.fill(value);
		await expectNoFieldError(root, owner, 'xnetvn-key-owner-error');
		await root.locator('[data-apply]').click();
		await expectFieldError(root, owner, 'xnetvn-key-owner-error', OWNER_TEXT);
	}
	// A half-typed number reads as an empty string, so only validity.badInput shows it.
	await owner.fill('');
	await owner.pressSequentially('-');
	if (await owner.evaluate(node => node.validity.badInput)) {
		await root.locator('[data-apply]').click();
		await expectFieldError(root, owner, 'xnetvn-key-owner-error', OWNER_TEXT);
	}
	await owner.fill('-5');
	await state.focus();
	await state.selectOption('revoked');
	await expectFieldError(root, owner, 'xnetvn-key-owner-error', OWNER_TEXT, { focused: false });
	await expect(state).toBeFocused();
	await page.waitForTimeout(400);
	expect(reads, 'a malformed filter sends no request').toBe(baseline);
	expect(await rows.count(), 'the rows stay').toBe(shown);

	const cleared = page.waitForRequest(request => request.method() === 'GET' && request.url().includes('/v1/keys'));
	await root.locator('[data-clear]').click();
	const query = new URL((await cleared).url()).searchParams;
	expect([query.get('all'), query.get('state'), query.get('user_id')]).toEqual(['true', 'all', null]);
	await expectNoFieldError(root, owner, 'xnetvn-key-owner-error');
	expect(await owner.evaluate(node => [node.value, node.validity.badInput])).toEqual(['', false]);
	expect(reads).toBe(baseline + 1);
});

/** What one element, held since before an action, now shows: [still on the page, role, text]. */
function liveState(handle) {
	return handle.evaluate(node => [node.isConnected, node.getAttribute('role'), node.textContent]);
}

test('UI-KY-16 an empty key list is announced', async ({ page }) => {
	await loginAs(page, 'administrator');
	await page.goto(KEYS_URL);
	const root = page.locator('.xnetvn-agent-hub[data-view="keys"]');
	await expect(root.locator('[data-keys] tr').nth(1)).toBeVisible();
	// The live region must be on the page, empty, before the text arrives.
	const empty = await root.locator('[data-empty]').elementHandle();
	expect(await liveState(empty)).toEqual([true, 'status', '']);
	await root.locator('[data-filter="owner"]').fill('999999');
	await root.locator('[data-apply]').click();
	await expect.poll(() => liveState(empty)).toEqual([true, 'status', 'No keys found.']);
	await expect(root.locator('[data-empty]')).toBeVisible();

	// The same result again is a new text change: cleared while loading, then written.
	await page.route('**/xnetvn-agent-hub-wp/v1/keys*', async route => {
		await new Promise(resolve => setTimeout(resolve, 1000));
		await route.continue();
	});
	await root.locator('[data-apply]').click();
	await expect(root.locator('[data-loading]')).toBeVisible();
	expect(await liveState(empty)).toEqual([true, 'status', '']);
	await expect.poll(() => liveState(empty)).toEqual([true, 'status', 'No keys found.']);
	await page.unroute('**/xnetvn-agent-hub-wp/v1/keys*');
});

test('UI-KY-17 focus survives revoke, a refused rotate and paging', async ({ page }) => {
	test.slow();
	await loginAs(page, 'editor');
	await page.goto('/wp-admin/profile.php');
	const ownerId = await myId(page);
	const keys = syntheticRows('UI-KY focus kept', 25, ownerId);
	let reads = 0;
	let loseAnswer = false;
	await page.route('**/xnetvn-agent-hub-wp/v1/keys**', async route => {
		const request = route.request();
		const url = new URL(request.url());
		const removal = request.method() === 'DELETE' || request.headers()['x-http-method-override'] === 'DELETE';
		if (request.method() === 'GET') {
			reads += 1;
		}
		await new Promise(resolve => setTimeout(resolve, 1000));
		if (removal) {
			const id = Number(url.pathname.split('/').pop());
			keys.find(entry => entry.id === id).status = 'revoked';
			await (loseAnswer ? route.abort('failed') : route.fulfill({ status: 200, contentType: 'application/json', body: '{}' }));
			return;
		}
		if (request.method() !== 'GET') {
			await route.fulfill({ status: 429, contentType: 'application/json', body: JSON.stringify({ code: 'xnetvn_agent_hub_wp_rate_limited', message: 'Refused', data: { status: 429 } }) });
			return;
		}
		const wanted = Number(url.searchParams.get('page') || '1');
		await route.fulfill({
			status: 200,
			headers: { 'Content-Type': 'application/json', 'X-WP-Total': String(keys.length) },
			body: JSON.stringify(keys.slice((wanted - 1) * 20, wanted * 20)),
		});
	});
	await page.reload();
	const root = page.locator('.xnetvn-agent-hub[data-view="keys"]');
	const region = root.getByRole('region', { name: 'Agent Hub API keys', exact: true });
	const row = index => root.locator('[data-keys] tr').nth(index);
	await expect(row(0)).toContainText('UI-KY focus kept row 0');
	const settled = () => expect(root).toHaveAttribute('aria-busy', 'false');
	/** Open the dialog of one row and confirm it, by keyboard only. */
	const confirm = async (index, name) => {
		await row(index).getByRole('button', { name }).focus();
		await page.keyboard.press('Enter');
		await expect(root.locator('[data-confirm]')).toBeFocused();
		await page.keyboard.press('Enter');
		await expect(root).toHaveAttribute('aria-busy', 'true');
	};

	// The button that opened the dialog is gone after a revoke.
	await confirm(0, 'Revoke key');
	await expect(row(0).getByRole('button')).toHaveCount(0);
	await settled();
	await expect(region).toBeFocused();

	// The same when the answer is lost and only the reload shows the revoked key.
	loseAnswer = true;
	await confirm(1, 'Revoke key');
	await expect(row(1).getByRole('button')).toHaveCount(0);
	await settled();
	await expect(region).toBeFocused();
	loseAnswer = false;

	// A user who has moved on keeps the focus.
	await confirm(2, 'Revoke key');
	await root.locator('[data-field="name"]').focus();
	await expect(row(2).getByRole('button')).toHaveCount(0);
	await settled();
	await expect(root.locator('[data-field="name"]')).toBeFocused();

	await confirm(3, 'Rotate key');
	await settled();
	await expect(row(3).getByRole('button', { name: 'Rotate key' })).toBeFocused();

	/** Press one paging button and press it again while it loads and once it is unavailable. */
	const turn = async (button, label) => {
		const baseline = reads;
		await button.focus();
		await page.keyboard.press('Enter');
		await expect(root.locator('[data-loading]')).toBeVisible();
		await expect(button).toBeFocused();
		await page.keyboard.press('Enter');
		await expect(root.locator('[data-page]')).toHaveText(label);
		await settled();
		await expect(button).toBeFocused();
		await expect(button).toHaveAttribute('aria-disabled', 'true');
		await page.keyboard.press('Enter');
		await page.waitForTimeout(400);
		expect(reads, 'an unavailable button sends no request').toBe(baseline + 1);
	};
	await turn(root.locator('[data-next]'), 'Page 2');
	await turn(root.locator('[data-prev]'), 'Page 1');
	await page.unroute('**/xnetvn-agent-hub-wp/v1/keys**');
});
