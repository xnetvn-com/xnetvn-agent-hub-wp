/**
 * Shared Playwright helpers: owned fixture logins, view locators, secret cleanup and artifact checks.
 */

const { expect } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');

const LOGINS = {
	administrator: 'xnetvn_ui_administrator',
	editor: 'xnetvn_ui_editor',
	author: 'xnetvn_ui_author',
	contributor: 'xnetvn_ui_contributor',
	subscriber: 'xnetvn_ui_subscriber',
	editor_b: 'xnetvn_ui_editor_b',
};

const VIEWS = {
	overview: { url: '/wp-admin/admin.php?page=xnetvn-agent-hub-wp', root: '.xnetvn-agent-hub[data-view="overview"]' },
	keys: { url: '/wp-admin/admin.php?page=xnetvn-agent-hub-wp-keys', root: '.xnetvn-agent-hub[data-view="keys"]' },
	activity: { url: '/wp-admin/admin.php?page=xnetvn-agent-hub-wp-activity', root: '.xnetvn-agent-hub[data-view="activity"]' },
	tools: { url: '/wp-admin/admin.php?page=xnetvn-agent-hub-wp-tools', root: '.xnetvn-agent-hub[data-view="tools"]' },
	settings: { url: '/wp-admin/admin.php?page=xnetvn-agent-hub-wp-settings', root: '.xnetvn-agent-hub[data-view="settings"]' },
	help: { url: '/wp-admin/admin.php?page=xnetvn-agent-hub-wp-help', root: '.xnetvn-agent-hub' },
	profile: { url: '/wp-admin/profile.php', root: '.xnetvn-agent-hub[data-view="keys"]' },
};

/**
 * Open the login form and wait until WordPress has moved the focus to the user
 * name. It does that 200 ms after load; typing before then can put the password
 * into the visible user name field, and so into artifacts.
 */
async function openLogin(page) {
	await page.goto('/wp-login.php');
	// Without JavaScript the script is absent and nothing ever moves the focus.
	if (await page.evaluate(() => typeof window.wp_attempt_focus === 'function')) {
		await expect(page.locator('#user_login')).toBeFocused();
	}
}

/**
 * Log in with an owned UI fixture actor. Only the login name travels in
 * assertions; the test-only password never leaves the password field.
 */
async function loginAs(page, role) {
	if (!Object.prototype.hasOwnProperty.call(LOGINS, role)) {
		throw new Error(`Unknown fixture role: ${role}. Expected one of ${Object.keys(LOGINS).join(', ')}.`);
	}
	const password = process.env.XNETVN_TEST_PASSWORD;
	if (!password) {
		throw new Error('The test-only login password is unavailable.');
	}
	await openLogin(page);
	await page.locator('#user_login').fill(LOGINS[role]);
	await page.locator('#user_pass').fill(password);
	await page.locator('#wp-submit').click();
	await expect(page).toHaveURL(/wp-admin/);
}

/**
 * Log in after forcing a logged-out session. loginAs() assumes the login form
 * is served, but /wp-login.php redirects an already-authenticated session back
 * to wp-admin (no #user_login field), which times out the fill. Clearing the
 * context cookies first makes every actor switch start from a logged-out
 * session, whatever page the previous actor left open, without changing what
 * the test asserts.
 */
async function loginFresh(page, role) {
	await page.context().clearCookies();
	await loginAs(page, role);
}

/**
 * Open a hub view and return its root locator. The profile view renders the
 * keys hub; user-edit resolves the current fixture user first.
 */
async function hubFor(page, view) {
	if (view === 'user-edit') {
		await page.goto('/wp-admin/profile.php');
		const meId = await page.evaluate(async () => {
			const response = await fetch('/wp-json/wp/v2/users/me', {
				headers: { 'X-WP-Nonce': window.xnetvnAgentHubConfig.nonce },
			});
			if (!response.ok) {
				throw new Error('The current fixture user is unavailable.');
			}
			const body = await response.json();
			return Number(body.id);
		});
		if (!Number.isInteger(meId) || meId < 1) {
			throw new Error('The current fixture user id is unavailable.');
		}
		await page.goto(`/wp-admin/user-edit.php?user_id=${meId}`);
		const root = page.locator('.xnetvn-agent-hub[data-view="keys"]');
		await expect(root).toBeVisible();
		return root;
	}
	if (!Object.prototype.hasOwnProperty.call(VIEWS, view)) {
		throw new Error(`Unknown hub view: ${view}. Expected one of ${[...Object.keys(VIEWS), 'user-edit'].join(', ')}.`);
	}
	await page.goto(VIEWS[view].url);
	const root = page.locator(VIEWS[view].root);
	await expect(root).toBeVisible();
	return root;
}

/**
 * Cleanup procedure for afterEach: clears credential fields and dialogs right
 * away and installs a pagehide listener for the same cleanup. It never
 * registers test hooks itself; call it from the suite's own afterEach.
 */
async function installSecretCleanup(page) {
	// The page may run with JavaScript disabled (UI-OV-08). An in-page timer can
	// never settle there, so the short wait runs in the runner between two
	// synchronous page evaluations.
	await page.evaluate(() => {
		const clear = () => {
			document.querySelectorAll('[data-secret], input[type="password"]').forEach(node => {
				if (node && typeof node.value === 'string') {
					node.value = '';
				}
			});
			document.querySelectorAll('dialog[open]').forEach(dialog => {
				try {
					dialog.close();
				} catch (error) {
					// The dialog closed between the query and the call.
				}
			});
		};
		if (window.__xnetvnSecretCleanup) {
			window.removeEventListener('pagehide', window.__xnetvnSecretCleanup);
		}
		window.__xnetvnSecretCleanup = clear;
		window.addEventListener('pagehide', clear);
		// The pagehide event makes the app clear its secret state and unmount the Modal through React.
		// Never detach a portal node directly: React must own the removal of its own DOM.
		window.dispatchEvent(new Event('pagehide'));
		clear();
	}).catch(() => {});
	// Let React flush the pagehide state update before the failure snapshot is collected.
	await new Promise(resolve => setTimeout(resolve, 25));
	await page.evaluate(() => {
		document.querySelectorAll('[data-secret], input[type="password"]').forEach(node => {
			if (node && typeof node.value === 'string') {
				node.value = '';
			}
		});
		document.querySelectorAll('dialog[open]').forEach(dialog => {
			try {
				dialog.close();
			} catch (error) {
				// The dialog closed between the query and the call.
			}
		});
	}).catch(() => {});
}

/**
 * Scan saved artifacts for leaked credential material: every regular file up to 1048576 bytes is scanned regardless of its extension, and only offending paths and the violation count are reported, never values.
 */
async function assertSafeArtifacts(directory) {
	const resolved = path.resolve(directory);
	const runnerDir = process.env.RTL_ARTIFACTS_DIR ? path.resolve(process.env.RTL_ARTIFACTS_DIR) : null;
	const localRoot = path.resolve(__dirname, '../../.local/remote-test');
	const inRunnerDir = runnerDir !== null && resolved === runnerDir;
	if (!inRunnerDir && (resolved !== localRoot && !resolved.startsWith(`${localRoot}${path.sep}`))) {
		throw new Error('Artifact checks are limited to the runner artifacts directory or .local/remote-test.');
	}
	const files = [];
	const walk = dir => {
		for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
			const full = path.join(dir, entry.name);
			if (entry.isDirectory()) {
				walk(full);
			} else if (entry.isFile()) {
				files.push(full);
			}
		}
	};
	if (fs.existsSync(resolved)) {
		walk(resolved);
	}
	const offenders = new Set();
	for (const file of files) {
		const base = path.basename(file);
		if (file.endsWith('.state.json') || base === 'storageState.json') {
			offenders.add(path.relative(resolved, file));
			continue;
		}
		const stat = fs.statSync(file);
		if (stat.size > 1048576) {
			continue;
		}
		const content = fs.readFileSync(file, 'utf8');
		const password = process.env.XNETVN_TEST_PASSWORD;
		if (/xnv_[a-z2-7]{12}_[A-Za-z0-9_-]{43}/.test(content)
			|| /wordpress_logged_in_[a-f0-9]+/i.test(content)
			|| (typeof password === 'string' && password !== '' && content.includes(password))) {
			offenders.add(path.relative(resolved, file));
		}
	}
	if (offenders.size > 0) {
		throw new Error(`Unsafe artifacts: ${offenders.size} file(s): ${[...offenders].join(', ')}`);
	}
}

/**
 * Whether a request is a REST PUT, including WordPress apiFetch's HTTP v1
 * method override (`POST` with `X-HTTP-Method-Override: PUT`).
 *
 * @param {import('@playwright/test').Request} request Request to inspect.
 * @return {boolean} True when the REST server treats the call as PUT.
 */
function isPutRequest(request) {
	if (!request) {
		return false;
	}
	if (request.method() === 'PUT') {
		return true;
	}
	const override = request.headers()['x-http-method-override'];
	return request.method() === 'POST' && typeof override === 'string' && override.toUpperCase() === 'PUT';
}

/** WCAG 2.2 AA axe tags: 2.0/2.1/2.2 A and AA rules. */
const WCAG_TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];

/** Required viewport widths for the acceptance and manual checks. */
const A11Y_WIDTHS = [
	{ width: 320, height: 800 },
	{ width: 390, height: 844 },
	{ width: 768, height: 900 },
	{ width: 1440, height: 900 },
];

module.exports = { LOGINS, VIEWS, openLogin, loginAs, loginFresh, hubFor, installSecretCleanup, assertSafeArtifacts, isPutRequest, WCAG_TAGS, A11Y_WIDTHS };
