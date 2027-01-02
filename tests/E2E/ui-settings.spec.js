const { test, expect } = require('@playwright/test');
const { loginAs, installSecretCleanup, assertSafeArtifacts, isPutRequest } = require('./ui-helpers');
const { restoreSettingsForm } = require('./p13-fixtures');

/**
 * UI-ST Settings: grouped fields, the role override mode, REST saves and per-field errors.
 *
 * Runner flow (lab shell, not the browser): snapshot the fixture with
 * `wp eval-file tests/E2E/ui-fixture.php snapshot`, run this suite, then run the
 * `restore` scenario in a finally block so the site options return to their
 * pre-suite values. The browser saves through `PUT /wp-json/xnetvn-agent-hub-wp/v1/settings`
 * with the cookie nonce; there is no `options.php` form, no navigation and no retry.
 * Settings that cannot be read (corrupt stored value) are covered by AdminPagesTest.
 */

const SETTINGS_URL = '/wp-admin/admin.php?page=xnetvn-agent-hub-wp-settings';
const SETTINGS_ROUTE = /\/wp-json\/xnetvn-agent-hub-wp\/v1\/settings(?:\?|$)/;
const SETTINGS_ROOT = '.xnetvn-agent-hub[data-view="settings"]';
const ARTIFACTS_DIR = process.env.RTL_ARTIFACTS_DIR;
const TRANSLATED = process.env.UI_TRANSLATED === '1';

const GROUP_TITLES = ['Access', 'Network', 'Limits', 'Audit and data', 'Notifications', 'Media'];

const DEFAULT_RANGE = [1, 4194304];
const RANGES = {
	media_data_max_bytes: [1024, 8388608],
	media_pixels_max: [1000000, 100000000],
};

const BOOLEAN_FIELDS = [
	'enabled', 'fallback_header_enabled', 'anonymize_ip',
	'disable_adapter_default_server', 'notify_key_created', 'notify_key_revoked',
	'notify_key_expiring', 'notify_unusual_ip', 'delete_data_on_uninstall',
];

const INTEGER_FIELDS = [
	'max_keys_per_user', 'max_key_lifetime_days', 'rate_limit_key_per_min',
	'rate_limit_auth_fail_per_min_ip', 'output_max_bytes', 'audit_retention_days',
	'media_data_max_bytes', 'media_pixels_max',
];

const LIST_FIELDS = [
	'allowed_roles_override', 'allowed_origins', 'site_ip_allowlist', 'trusted_proxy_headers',
	'trusted_proxy_cidrs', 'media_mime_denylist',
];

test.afterEach(async ({ page }) => {
	await installSecretCleanup(page);
});

/**
 * Read validated settings through the existing cookie-authenticated management
 * API. Only the fields this suite asserts are returned; origins and IP lists
 * stay out of assertions so artifacts never carry raw network data.
 */
async function readStored(page, names) {
	return page.evaluate(async (requested) => {
		const response = await fetch('/wp-json/xnetvn-agent-hub-wp/v1/settings', {
			headers: { 'X-WP-Nonce': window.xnetvnAgentHubConfig.nonce },
		});
		if (!response.ok) {
			return { status: response.status };
		}
		const body = await response.json();
		const picked = {};
		requested.forEach(name => { picked[name] = body[name] === undefined ? null : body[name]; });
		return { status: response.status, settings: picked };
	}, names);
}

/** Save through the REST route and wait for the PUT answer and the re-enabled button. */
async function saveSettings(page) {
	const root = page.locator(SETTINGS_ROOT);
	const saveButton = root.getByRole('button', { name: 'Save settings', exact: true });
	const answered = page.waitForResponse(response => response.url().includes('/wp-json/xnetvn-agent-hub-wp/v1/settings') && isPutRequest(response.request()), { timeout: 15000 });
	await saveButton.click();
	const response = await answered;
	await expect(saveButton).toBeEnabled();
	return response;
}

/**
 * Record PUT settings requests only; a rejected or valid save must never post to options.php.
 */
async function recordSettingsPuts(page) {
	const submissions = [];
	const nonceHeaders = [];
	await page.route(SETTINGS_ROUTE, async route => {
		if (isPutRequest(route.request())) {
			// WordPress apiFetch sends PUT as POST with X-HTTP-Method-Override; record the REST method.
			submissions.push(`PUT ${new URL(route.request().url()).pathname}`);
			// Only a boolean: the nonce value never leaves the request.
			nonceHeaders.push(Boolean(route.request().headers()['x-wp-nonce']));
		}
		await route.continue();
	});
	return { submissions, nonceHeaders };
}

test('UI-ST-01 grouped settings keep every field, its bounds and one REST saving submit', async ({ page }) => {
	await loginAs(page, 'administrator');
	const { submissions, nonceHeaders } = await recordSettingsPuts(page);
	await page.goto(SETTINGS_URL);
	const form = page.locator(SETTINGS_ROOT);
	await expect(form).toBeVisible();
	await expect(page.locator('form.xnetvn-agent-hub')).toHaveCount(0);
	await expect(page.locator('form[action*="options.php"]')).toHaveCount(0);
	await expect(form.locator('input[name="_wpnonce"]')).toHaveCount(0);

	await expect(form.locator('.xnetvn-settings-group')).toHaveCount(6);
	await expect(form.locator('details')).toHaveCount(0);
	for (const title of GROUP_TITLES) {
		await expect(form.getByRole('heading', { name: title, exact: true })).toHaveCount(1);
	}

	for (const name of BOOLEAN_FIELDS) {
		const field = form.locator(`[data-field="${name}"]`);
		await expect(field).toHaveCount(1);
		await expect(field.locator('input[type="hidden"][value="0"]')).toHaveCount(0);
		await expect(field.locator('input[type="checkbox"]')).toHaveCount(1);
		await expect(field.locator('label[for]')).toHaveCount(1);
		expect(await field.locator('[aria-describedby]').first().getAttribute('aria-describedby'))
			.toContain(`xnetvn-help-${name}`);
	}
	for (const name of INTEGER_FIELDS) {
		const field = form.locator(`[data-field="${name}"]`);
		await expect(field).toHaveCount(1);
		const input = field.locator('input[type="number"]');
		await expect(input).toHaveCount(1);
		const range = RANGES[name] || DEFAULT_RANGE;
		expect(await input.getAttribute('min')).toBe(String(range[0]));
		expect(await input.getAttribute('max')).toBe(String(range[1]));
		expect(await field.locator(`#xnetvn-help-${name}`).count()).toBe(1);
	}
	await expect(form.locator('[data-field="tier_ceiling"] select')).toHaveCount(1);
	for (const name of LIST_FIELDS) {
		const field = form.locator(`[data-field="${name}"]`);
		await expect(field).toHaveCount(1);
		await expect(field.locator('textarea')).toHaveCount(1);
		await expect(field.locator(`#xnetvn-help-${name}`)).toHaveCount(1);
	}
	const mode = form.locator('[data-field="allowed_roles_override_mode"]');
	await expect(mode.locator('input[type="hidden"][value="0"]')).toHaveCount(0);
	await expect(mode.locator('input[type="checkbox"]')).toHaveCount(1);

	const watched = INTEGER_FIELDS.concat(['allowed_roles_override', 'tier_ceiling']);
	const before = await readStored(page, watched);
	expect(before.status).toBe(200);

	await form.locator('[data-field="max_keys_per_user"] input').fill('7');
	await form.locator('[data-field="rate_limit_key_per_min"] input').fill('45');
	await form.locator('[data-field="tier_ceiling"] select').selectOption('write');
	await form.locator('[data-field="allowed_roles_override_mode"] input[type="checkbox"]').check();
	await form.locator('[data-field="allowed_roles_override"] textarea').fill('editor');
	await saveSettings(page);

	const after = await readStored(page, watched);
	expect(after.status).toBe(200);
	expect(after.settings.max_keys_per_user).toBe(7);
	expect(after.settings.rate_limit_key_per_min).toBe(45);
	expect(after.settings.tier_ceiling).toBe('write');
	expect(after.settings.allowed_roles_override).toEqual(['editor']);
	// A field the actor never touched keeps the value the form sent back.
	expect(after.settings.media_pixels_max).toBe(before.settings.media_pixels_max);
	expect(after.settings.audit_retention_days).toBe(before.settings.audit_retention_days);
	await expect(form.locator('[data-field="max_keys_per_user"] input')).toHaveValue('7');
	await expect(form.locator('[data-field="allowed_roles_override"] textarea')).toHaveValue('editor');
	expect(submissions).toEqual(['PUT /wp-json/xnetvn-agent-hub-wp/v1/settings']);
	expect(nonceHeaders).toEqual([true]);

	// Restore the exact pre-test snapshot so other suites see the original site options.
	await restoreSettingsForm(form, before.settings);
	await saveSettings(page);
	expect(nonceHeaders).toEqual([true, true]);
	const restored = await readStored(page, watched);
	expect(restored.status).toBe(200);
	expect(restored.settings.max_keys_per_user).toBe(before.settings.max_keys_per_user);
	expect(restored.settings.rate_limit_key_per_min).toBe(before.settings.rate_limit_key_per_min);
	expect(restored.settings.tier_ceiling).toBe(before.settings.tier_ceiling);
	expect(restored.settings.allowed_roles_override).toEqual(before.settings.allowed_roles_override);
	await page.unroute(SETTINGS_ROUTE);
});

test('UI-ST-02 the role override mode stores null, deny-all and one list', async ({ page }) => {
	await loginAs(page, 'administrator');
	await page.goto(SETTINGS_URL);
	const form = page.locator(SETTINGS_ROOT);
	await expect(form).toBeVisible();
	const mode = form.locator('[data-field="allowed_roles_override_mode"] input[type="checkbox"]');
	const roles = form.locator('[data-field="allowed_roles_override"] textarea');
	const watching = ['allowed_roles_override', 'enabled', 'tier_ceiling', 'max_keys_per_user'];
	const start = await readStored(page, watching);
	expect(start.status).toBe(200);

	await mode.uncheck();
	await roles.fill('editor');
	await saveSettings(page);
	const off = await readStored(page, watching);
	expect(off.settings.allowed_roles_override).toBeNull();
	await expect(mode).not.toBeChecked();
	// With the mode off the typed list is not stored, so the field renders empty.
	await expect(roles).toHaveValue('');

	await mode.check();
	await roles.fill('');
	await saveSettings(page);
	const deny = await readStored(page, watching);
	expect(deny.settings.allowed_roles_override).toEqual([]);
	await expect(mode).toBeChecked();
	await expect(roles).toHaveValue('');
	expect(deny.settings.enabled).toBe(start.settings.enabled);
	expect(deny.settings.tier_ceiling).toBe(start.settings.tier_ceiling);

	await roles.fill('editor');
	await saveSettings(page);
	const listed = await readStored(page, watching);
	expect(listed.settings.allowed_roles_override).toEqual(['editor']);
	await expect(mode).toBeChecked();
	await expect(roles).toHaveValue('editor');

	await mode.uncheck();
	await saveSettings(page);
	const restored = await readStored(page, watching);
	expect(restored.settings.allowed_roles_override).toBeNull();
	await expect(mode).not.toBeChecked();
});

test('UI-ST-03 invalid input never submits and a rejected save stays readable', async ({ page }) => {
	await loginAs(page, 'administrator');
	const { submissions } = await recordSettingsPuts(page);
	await page.goto(SETTINGS_URL);
	const form = page.locator(SETTINGS_ROOT);
	await expect(form).toBeVisible();
	const save = form.getByRole('button', { name: 'Save settings', exact: true });
	await expect(save).toBeEnabled();

	const watched = ['max_keys_per_user', 'output_max_bytes'];
	const before = await readStored(page, watched);
	expect(before.status).toBe(200);

	// Below the documented minimum: the client blocks the PUT and keeps focus on the field.
	await form.locator('[data-field="max_keys_per_user"] input').fill('0');
	await save.click();
	await expect(form).toBeVisible();
	await expect.poll(async () => page.evaluate(() => {
		const active = document.activeElement;
		return active ? active.id : '';
	})).toBe('xnetvn-setting-max_keys_per_user');
	expect(submissions).toEqual([]);
	await expect(save).toBeEnabled();

	// A value the server rejects stores nothing and shows the error at the field.
	await form.locator('[data-field="max_keys_per_user"] input').fill('6');
	await form.locator('[data-field="allowed_origins"] textarea').fill('example.com');
	const rejectedResponse = await saveSettings(page);
	expect(rejectedResponse.status()).toBe(400);
	const rejected = await readStored(page, watched);
	expect(rejected.settings.max_keys_per_user).toBe(before.settings.max_keys_per_user);
	// Only a boolean is asserted: the stored origin list is never printed.
	expect(await page.evaluate(async () => {
		const response = await fetch('/wp-json/xnetvn-agent-hub-wp/v1/settings', {
			headers: { 'X-WP-Nonce': window.xnetvnAgentHubConfig.nonce },
		});
		const body = await response.json();
		return !(Array.isArray(body.allowed_origins) && body.allowed_origins.some((origin) => origin === 'example.com'));
	})).toBe(true);
	const fieldError = form.locator('[data-field="allowed_origins"] [data-field-error]');
	await expect(fieldError).toBeVisible();
	await expect(fieldError).toHaveAttribute('role', 'alert');
	await expect(fieldError).toContainText('Invalid allowed origin.');
	expect(await fieldError.textContent()).not.toContain('example.com');
	await expect.poll(async () => page.evaluate(() => {
		const active = document.activeElement;
		const field = active ? active.closest('[data-field]') : null;
		return field ? field.getAttribute('data-field') : '';
	})).toBe('allowed_origins');
	await expect(form.locator('[data-field="max_keys_per_user"] input')).toHaveValue('6');
	expect(submissions).toEqual(['PUT /wp-json/xnetvn-agent-hub-wp/v1/settings']);

	// A valid save after the failure works without a retry loop and without a reload.
	// The still-visible invalid value is cleared before the save (setup line, not an assertion).
	await form.locator('[data-field="allowed_origins"] textarea').fill('');
	// The rejected save keeps the typed 6, so put the stored value back before saving.
	await form.locator('[data-field="max_keys_per_user"] input').fill(String(before.settings.max_keys_per_user));
	await form.locator('[data-field="output_max_bytes"] input').fill(String(before.settings.output_max_bytes));
	const savedResponse = await saveSettings(page);
	expect(savedResponse.status()).toBe(200);
	const saved = await readStored(page, watched);
	// The rejected save changed nothing, so the value the form sent is the stored one.
	expect(saved.settings.output_max_bytes).toBe(before.settings.output_max_bytes);
	expect(saved.status).toBe(200);
	expect(submissions).toEqual([
		'PUT /wp-json/xnetvn-agent-hub-wp/v1/settings',
		'PUT /wp-json/xnetvn-agent-hub-wp/v1/settings',
	]);
	await page.unroute(SETTINGS_ROUTE);
});

test('UI-ST-04 an invalid setting shows its error at the field, keeps the typed value and stores nothing', async ({ page }) => {
	await loginAs(page, 'administrator');
	await page.goto(SETTINGS_URL);
	const form = page.locator(SETTINGS_ROOT);
	await expect(form).toBeVisible();
	const before = await readStored(page, ['max_keys_per_user']);
	expect(before.status).toBe(200);

	const roles = form.locator('[data-field="allowed_origins"] textarea');
	await roles.fill('example.com');
	await form.locator('[data-field="max_keys_per_user"] input').fill('6');
	const response = await saveSettings(page);
	expect(response.status()).toBe(400);
	const fieldError = form.locator('[data-field="allowed_origins"] [data-field-error]');
	await expect(fieldError).toBeVisible();
	await expect(fieldError).toHaveAttribute('role', 'alert');
	await expect(fieldError).toContainText('Invalid allowed origin.');
	expect(await fieldError.textContent()).not.toContain('example.com');
	// AC-006: the invalid field keeps its typed value; nothing is stored.
	await expect(roles).toHaveValue('example.com');
	expect(await page.evaluate(async () => {
		const response = await fetch('/wp-json/xnetvn-agent-hub-wp/v1/settings', {
			headers: { 'X-WP-Nonce': window.xnetvnAgentHubConfig.nonce },
		});
		const body = await response.json();
		return !(Array.isArray(body.allowed_origins) && body.allowed_origins.some((origin) => origin === 'example.com'));
	})).toBe(true);
	const after = await readStored(page, ['max_keys_per_user']);
	expect(after.settings.max_keys_per_user).toBe(before.settings.max_keys_per_user);
});

test('UI-ST-05 leaving with unsaved Settings warns before unload', async ({ page }, testInfo) => {
	await loginAs(page, 'administrator');
	await page.goto(SETTINGS_URL);
	const form = page.locator(SETTINGS_ROOT);
	await expect(form).toBeVisible();
	const before = await readStored(page, ['max_keys_per_user']);
	expect(before.status).toBe(200);
	const original = String(before.settings.max_keys_per_user);
	const next = String(Number(original) + 1 <= 4194304 ? Number(original) + 1 : Number(original) - 1);
	const input = form.locator('[data-field="max_keys_per_user"] input');
	const dispatchBeforeUnload = () => page.evaluate(() => {
		const event = new Event('beforeunload', { cancelable: true });
		window.dispatchEvent(event);
		return event.defaultPrevented;
	});
	expect(await dispatchBeforeUnload()).toBe(false);
	await input.fill(next);
	expect(await dispatchBeforeUnload()).toBe(true);

	// Real navigation attempt: dismissing the browser prompt keeps the unsaved value.
	let dismissedType = null;
	const dismiss = async dialog => {
		dismissedType = dialog.type();
		await dialog.dismiss();
	};
	page.once('dialog', dismiss);
	await page.reload({ timeout: 5000 }).catch(() => {});
	page.removeListener('dialog', dismiss);
	if (dismissedType === 'beforeunload') {
		await expect(page).toHaveURL(/page=xnetvn-agent-hub-wp-settings/);
		await expect(input).toHaveValue(next);
	} else {
		// A headless engine may suppress the native prompt: the handler contract asserted above is the evidence.
		testInfo.annotations.push({
			type: 'beforeunload-prompt',
			description: `${testInfo.project.name}: native beforeunload prompt was not exposed; the handler contract assertion is recorded instead`,
		});
		await expect(page.locator(SETTINGS_ROOT)).toBeVisible();
		await page.locator(`${SETTINGS_ROOT} [data-field="max_keys_per_user"] input`).fill(next);
	}

	// Accepting the prompt leaves the unsaved page.
	let acceptedType = null;
	const accept = async dialog => {
		acceptedType = dialog.type();
		await dialog.accept();
	};
	page.once('dialog', accept);
	await page.goto('/wp-admin/profile.php', { timeout: 5000 }).catch(() => {});
	page.removeListener('dialog', accept);
	if (acceptedType === 'beforeunload') {
		await expect(page).toHaveURL(/\/wp-admin\/profile\.php$/);
	}

	// A clean Settings screen does not warn before leaving.
	await page.goto(SETTINGS_URL);
	const cleanForm = page.locator(SETTINGS_ROOT);
	await expect(cleanForm).toBeVisible();
	await expect(cleanForm.locator('[data-field="max_keys_per_user"] input')).toHaveValue(original);
	expect(await dispatchBeforeUnload()).toBe(false);
	let cleanDialogType = null;
	const cleanLeave = async dialog => {
		cleanDialogType = dialog.type();
		await dialog.accept();
	};
	page.once('dialog', cleanLeave);
	await page.goto('/wp-admin/profile.php', { timeout: 5000 }).catch(() => {});
	page.removeListener('dialog', cleanLeave);
	expect(cleanDialogType).toBe(null);
});

test('UI-ST-06 the Settings screen states that the write level includes moving posts to the trash', async ({ page }) => {
	await loginAs(page, 'administrator');
	await page.goto(SETTINGS_URL);
	const form = page.locator(SETTINGS_ROOT);
	await expect(form).toBeVisible();
	const tier = form.locator('[data-field="tier_ceiling"]');
	await expect(tier).toContainText(/write level includes moving posts to the trash/i);
	await expect(form.locator('[data-field="tier_ceiling"] select')).toHaveCount(1);
});

test('UI-ST-07 groups reflow, keep keyboard focus and pass automated accessibility checks', async ({ page }) => {
	await loginAs(page, 'administrator');
	// Firefox can hang when the window is resized while the Dashboard still loads.
	await page.waitForLoadState('load');
	for (const size of [{ width: 1440, height: 900 }, { width: 768, height: 900 }, { width: 390, height: 844 }]) {
		await page.setViewportSize(size);
		await page.goto(SETTINGS_URL);
		const form = page.locator(SETTINGS_ROOT);
		await expect(form).toBeVisible();
		await expect(form.locator('.xnetvn-settings-group')).toHaveCount(6);
		const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
		expect(overflow, `body overflow at ${size.width}px`).toBeLessThanOrEqual(1);
	}
	await page.setViewportSize({ width: 320, height: 800 });
	await page.goto(SETTINGS_URL);
	const narrow = page.locator(SETTINGS_ROOT);
	await expect(narrow).toBeVisible();
	const narrowOverflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
	expect(narrowOverflow, 'body overflow at 320px').toBeLessThanOrEqual(1);
	await page.evaluate(() => document.documentElement.setAttribute('dir', 'rtl'));
	const rtlOverflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
	expect(rtlOverflow, 'body overflow in RTL').toBeLessThanOrEqual(1);
	await page.evaluate(() => document.documentElement.setAttribute('dir', 'ltr'));
	await narrow.locator('[data-field="max_keys_per_user"] input').focus();
	const focused = await page.evaluate(() => {
		const active = document.activeElement;
		if (!active) {
			return { visible: false };
		}
		const rect = active.getBoundingClientRect();
		return { visible: rect.width > 0 && rect.height > 0 && rect.top >= 0 && rect.left >= 0 };
	});
	expect(focused.visible).toBe(true);
	const AxeBuilder = require('@axe-core/playwright').default;
	const results = await new AxeBuilder({ page }).include(SETTINGS_ROOT).withTags(['wcag2a', 'wcag2aa']).analyze();
	expect(results.violations.map(violation => violation.id)).toEqual([]);
	await page.setViewportSize({ width: 1440, height: 900 });
	if (ARTIFACTS_DIR) {
		await assertSafeArtifacts(ARTIFACTS_DIR);
	}
});

test('UI-ST-08 actors without management are denied the settings screen', async ({ page }) => {
	await loginAs(page, 'editor');
	await page.goto(SETTINGS_URL);
	await expect(page.locator(SETTINGS_ROOT)).toHaveCount(0);
	await expect(page.locator('form.xnetvn-agent-hub')).toHaveCount(0);
	await expect(page.locator('body')).toContainText(/not allowed to access this page|You cannot manage Agent Hub/);
});

test('UI-ST-09 a rejected save keeps other edits and ties the error to its field', async ({ page }) => {
	await loginAs(page, 'administrator');
	const { submissions } = await recordSettingsPuts(page);
	await page.goto(SETTINGS_URL);
	const form = page.locator(SETTINGS_ROOT);
	await expect(form).toBeVisible();
	const number = form.locator('#xnetvn-setting-max_keys_per_user');
	const box = form.locator('#xnetvn-setting-notify_unusual_ip');
	const origins = form.locator('#xnetvn-setting-allowed_origins');
	const general = form.locator('[data-settings-error]');
	const watched = ['max_keys_per_user', 'notify_unusual_ip'];
	const before = await readStored(page, watched);
	expect(before.status).toBe(200);
	const typed = before.settings.max_keys_per_user === 7 ? '8' : '7';
	const ticked = !before.settings.notify_unusual_ip;
	const linked = async (control, name) => {
		const id = `xnetvn-error-${name}`;
		await expect(form.locator(`#${id}`)).toHaveAttribute('role', 'alert');
		await expect(control).toHaveAttribute('aria-invalid', 'true');
		expect((await control.getAttribute('aria-describedby')).split(' ')).toEqual(expect.arrayContaining([`xnetvn-help-${name}`, id]));
		await expect(control).toBeFocused();
	};
	const unlinked = async (control, name) => {
		await expect(form.locator(`#xnetvn-error-${name}`)).toHaveCount(0);
		await expect(control).not.toHaveAttribute('aria-invalid', /.*/);
		expect((await control.getAttribute('aria-describedby')).split(' ')).not.toContain(`xnetvn-error-${name}`);
	};
	await unlinked(origins, 'allowed_origins');

	await number.fill(typed);
	await box.setChecked(ticked);
	await origins.fill('example.com');
	expect((await saveSettings(page)).status()).toBe(400);
	await expect(general).toHaveText('Nothing was saved. Correct the marked fields and save again. Your other changes are still on this page.');
	await linked(origins, 'allowed_origins');
	await expect(number).toHaveValue(typed);
	expect(await box.isChecked()).toBe(ticked);
	await expect(origins).toHaveValue('example.com');
	expect(await readStored(page, watched)).toEqual(before);
	// The screen still counts as unsaved.
	expect(await page.evaluate(() => {
		const event = new Event('beforeunload', { cancelable: true });
		window.dispatchEvent(event);
		return event.defaultPrevented;
	})).toBe(true);
	await origins.press('End');
	await origins.pressSequentially('x');
	await unlinked(origins, 'allowed_origins');
	expect(submissions.length).toBe(1);

	// The error of the browser check is tied to its field in the same way.
	await origins.fill('');
	await number.fill('0');
	await form.locator('[data-save]').click();
	await linked(number, 'max_keys_per_user');
	expect(submissions.length, 'an invalid number is not sent').toBe(1);
	await number.fill(typed);
	await unlinked(number, 'max_keys_per_user');

	// A rejection that names no setting marks no field and mentions no marked field.
	await page.route(SETTINGS_ROUTE, async route => {
		if (!isPutRequest(route.request())) {
			await route.fallback();
			return;
		}
		await route.fulfill({ status: 400, contentType: 'application/json', body: JSON.stringify({ code: 'rest_invalid_param', message: 'Rejected', data: { status: 400 } }) });
	});
	expect((await saveSettings(page)).status()).toBe(400);
	await expect(general).toHaveText('The settings were not saved, and the server did not say which setting is wrong. Check your changes and try again.');
	await expect(form.locator('[data-field-error], [aria-invalid]')).toHaveCount(0);
	await expect(number).toHaveValue(typed);
	expect(await readStored(page, watched)).toEqual(before);
	await page.unroute(SETTINGS_ROUTE);
});

test('UI-ST-10 focus survives a save', async ({ page }) => {
	await loginAs(page, 'administrator');
	await page.goto(SETTINGS_URL);
	const form = page.locator(SETTINGS_ROOT);
	const button = form.locator('[data-save]');
	await expect(button).toBeVisible();
	let saves = 0;
	let status = 200;
	await page.route(SETTINGS_ROUTE, async route => {
		if (!isPutRequest(route.request())) {
			await route.fallback();
			return;
		}
		saves += 1;
		await new Promise(resolve => setTimeout(resolve, 1000));
		if (status === 200) {
			await route.continue();
			return;
		}
		await route.fulfill({ status, contentType: 'application/json', body: JSON.stringify({ code: 'unavailable', message: 'Unavailable', data: { status } }) });
	});
	for (status of [200, 503]) {
		saves = 0;
		const answered = page.waitForResponse(response => isPutRequest(response.request()));
		await button.focus();
		await page.keyboard.press('Enter');
		await page.keyboard.press('Enter');
		await expect(button).toHaveAttribute('aria-disabled', 'true');
		await expect(button).toBeFocused();
		expect((await answered).status()).toBe(status);
		await expect(button).not.toHaveAttribute('aria-disabled', /.*/);
		await expect(button).toBeFocused();
		await expect(form.locator('[data-settings-error]')).toHaveCount(status === 200 ? 0 : 1);
		expect(saves, 'two quick presses send one request').toBe(1);
	}
	await page.unroute(SETTINGS_ROUTE);
});

test('UI-ST-12 a rejected setting shows a translated message', async ({ page }) => {
	test.skip(!TRANSLATED, 'needs the temporary translation, see docs/en/TESTING.md section 4.4');
	await loginAs(page, 'administrator');
	await page.goto(SETTINGS_URL);
	const form = page.locator(SETTINGS_ROOT);
	const origins = form.locator('#xnetvn-setting-allowed_origins');
	await origins.fill('example.com');
	const answered = page.waitForResponse(response => isPutRequest(response.request()) && SETTINGS_ROUTE.test(response.url()));
	await form.locator('[data-save]').click();
	const response = await answered;
	expect(response.status()).toBe(400);
	// The API keeps its fixed English message; only the screen translates it.
	expect((await response.json()).data.params.allowed_origins).toBe('Invalid allowed origin.');
	await expect(form.locator('#xnetvn-error-allowed_origins')).toHaveText('Việt Invalid allowed origin.');
	expect((await origins.getAttribute('aria-describedby')).split(' ')).toContain('xnetvn-error-allowed_origins');
});
