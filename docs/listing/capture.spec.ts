/**
 * Capture the ten WordPress.org listing screenshots on the shared lab.
 *
 * Run these commands from the root of the worktree. The lab stack must be up and the
 * tree must contain the code that the pictures show:
 *   export RTL_AGENT="$USER"
 *   RTL=(python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py")
 *   FIXTURE=("${RTL[@]}" exec --dir "$PWD" toolbox -- bash /work/infra/remote/run-wp.sh wp71 eval-file /work/docs/listing/capture-fixture.php)
 *   "${RTL[@]}" lease --dir "$PWD"
 *   "${RTL[@]}" sync --dir "$PWD"
 *   "${RTL[@]}" handoff --dir "$PWD"     # shows the address of wp71; then: export UI_BASE_URL=<that address>
 *   "${FIXTURE[@]}" seed --use-include
 *   "${RTL[@]}" e2e --dir "$PWD" --base-url "$UI_BASE_URL" -- sh -c 'npm ci --ignore-scripts --no-audit --no-fund && npx playwright test --config=docs/listing/playwright.capture.config.js'
 *   "${FIXTURE[@]}" purge --use-include  # always, also after a failure
 *   "${RTL[@]}" lease --dir "$PWD" --release
 *
 * Every shot is a real admin screen of this plugin. Two lab-specific values are
 * replaced before capture: the lab host in the endpoint field becomes
 * https://example.com (the documented placeholder), and the Overview stored-key
 * count, which is lab fixture state, is removed. Screenshot 3 redacts the
 * one-time key value. The key created by the UI is revoked through the
 * management API right after screenshot 4, and a teardown revokes it if an
 * earlier step fails.
 */
import { test, expect, type Page } from '@playwright/test';
import { mkdirSync } from 'node:fs';
import { join } from 'node:path';

const ARTIFACTS = process.env.RTL_ARTIFACTS_DIR || '/artifacts';
const SHOTS = join(ARTIFACTS, 'listing');
mkdirSync(SHOTS, { recursive: true });

test.use({ viewport: { width: 1280, height: 800 }, deviceScaleFactor: 2, locale: 'en-US' });

// Key created through the UI during this run. The teardown revokes it when a
// later step fails and annotates any cleanup that does not return 200.
let createdKeyId = 0;
let createdKeyRevoked = false;

test.afterEach(async ({ page }) => {
	if (!createdKeyId || createdKeyRevoked) {
		return;
	}
	const outcome = await page.evaluate(async id => {
		const config = (window as unknown as { xnetvnAgentHubConfig?: { nonce: string } }).xnetvnAgentHubConfig;
		if (!config) {
			return 'no-config';
		}
		const response = await fetch(`/wp-json/xnetvn-agent-hub-wp/v1/keys/${id}`, {
			method: 'DELETE',
			headers: { 'X-WP-Nonce': config.nonce },
		});
		return response.ok ? 'revoked' : `http-${response.status}`;
	}, createdKeyId).catch(error => `error-${String(error)}`);
	if (outcome !== 'revoked') {
		test.info().annotations.push({ type: 'cleanup', description: `key ${createdKeyId} not revoked: ${outcome}` });
	}
});

/** Stop before a picture is taken when a real key or the lab host is on the page. */
async function expectNoLabValue(page: Page): Promise<void> {
	const found = await page.evaluate(() => {
		// A hidden form field is never in a picture.
		const inputs = Array.from(document.querySelectorAll<HTMLInputElement>('input,textarea'))
			.filter(field => field.getClientRects().length > 0)
			.map(field => field.value);
		const text = [document.body.innerText, ...inputs].join('\n');
		return { key: /xnv_[a-z0-9]{12}_(?!EXAMPLE)/.test(text), host: text.includes(window.location.hostname) };
	});
	expect(found, 'A picture must not show a real key or the lab host.').toEqual({ key: false, host: false });
}

async function shot(page: Page, number: number): Promise<void> {
	await expectNoLabValue(page);
	await page.screenshot({ path: join(SHOTS, `screenshot-${number}.png`), animations: 'disabled' });
}

/** Put a block near the top of the viewport, clear of the admin bar. */
async function bring(page: Page, selector: string, offset = 96): Promise<void> {
	await page.locator(selector).first().evaluate((element, top) => {
		const y = element.getBoundingClientRect().top + window.scrollY - top;
		// Instant scroll: wp-admin sets scroll-behavior: smooth, which would
		// otherwise be captured mid-animation.
		window.scrollTo({ top: y, left: 0, behavior: 'instant' as ScrollBehavior });
	}, offset);
}

/**
 * Show another value in a read-only field. React writes its own value back on every
 * render, so a copy takes the place of the field that React controls.
 */
async function showValue(page: Page, selector: string, value: string): Promise<void> {
	await page.locator(selector).evaluate((field, text) => {
		const copy = field.cloneNode(false) as HTMLInputElement;
		copy.setAttribute('value', text);
		copy.value = text;
		field.replaceWith(copy);
	}, value);
	await expect(page.locator(selector)).toHaveValue(value);
}

/**
 * Replace lab-specific values that would date or identify the screenshots:
 * the lab host in the endpoint field and the stored-key count on Overview,
 * which reflects shared fixture data rather than a product capability.
 */
async function redactEnvironment(page: Page, endpoint: string): Promise<void> {
	await showValue(page, endpoint, 'https://example.com/wp-json/xnetvn-agent-hub-wp/mcp');
	await page.evaluate(() => {
		document.querySelectorAll('[data-status-site] dt').forEach(term => {
			if (term.textContent?.trim() === 'Stored keys') {
				const value = term.nextElementSibling;
				term.remove();
				value?.remove();
			}
		});
	});
}

/** Start a fresh session. WordPress moves the focus 200 ms after load; typing earlier can show the password. */
async function signIn(page: Page, login: string, password: string): Promise<void> {
	await page.context().clearCookies();
	await page.goto('/wp-login.php');
	await expect(page.locator('#user_login')).toBeFocused();
	await page.locator('#user_login').fill(login);
	await page.locator('#user_pass').fill(password);
	await page.locator('#wp-submit').click();
	await expect(page).toHaveURL(/wp-admin/);
}

test('capture listing screenshots', async ({ page }) => {
	const password = process.env.XNETVN_TEST_PASSWORD;
	if (!password) {
		throw new Error('XNETVN_TEST_PASSWORD is unavailable.');
	}

	// Hide WordPress core update nags on every navigation: they are unrelated to
	// the plugin and would otherwise cover the screenshots.
	await page.addInitScript(() => {
		document.addEventListener('DOMContentLoaded', () => {
			const style = document.createElement('style');
			style.textContent = 'html{scroll-behavior:auto!important}.notice:not([data-protected-personal-notice]),.update-nag,#wp-admin-bar-updates{display:none!important}';
			document.head.appendChild(style);
		});
	});

	await signIn(page, 'xnetvn_demo_editor', password);

	// 2. Profile: the create-key form filled in with the lowest useful scope.
	await page.goto('/wp-admin/profile.php');
	await expect(page.locator('#xnetvn-key-name')).toBeVisible();
	await page.locator('#xnetvn-key-name').fill('Editorial assistant');
	await page.locator('#xnetvn-key-days').fill('30');
	await page.locator('#xnetvn-key-tier').selectOption('write');
	await page.locator('input[data-toolset][value="content"]').check();
	await page.locator('input[data-toolset][value="taxonomy"]').check();
	await expect(page.locator('[data-create]')).toBeEnabled();
	await bring(page, '#xnetvn-create-title', 80);
	await shot(page, 2);

	// 3. The one-time key dialog, with the value redacted before capture.
	const createdKey = page.waitForResponse(response =>
		response.url().includes('/wp-json/xnetvn-agent-hub-wp/v1/keys')
		&& response.request().method() === 'POST');
	await page.locator('[data-create]').click();
	// Read the created id before any later assertion can fail; never read the secret.
	const createdPayload = await (await createdKey).json();
	createdKeyId = Number(createdPayload?.key?.id);
	if (!Number.isInteger(createdKeyId) || createdKeyId < 1) {
		throw new Error('The created key id is unavailable.');
	}
	const ownerId = Number(createdPayload?.key?.user_id);
	const secretDialog = page.locator('[data-secret-dialog]');
	await expect(secretDialog).toBeVisible();
	await page.evaluate(() => window.scrollTo(0, 0));
	await showValue(page, '[data-secret]', 'xnv_demokey1234_EXAMPLE-EXAMPLE-EXAMPLE-EXAMPLE-EXAMPLE');
	await shot(page, 3);
	await page.locator('[data-saved]').click();
	await expect(secretDialog).toBeHidden();

	await signIn(page, 'admin', password);

	// 1. Overview: getting started, endpoint and connection status.
	await page.goto('/wp-admin/admin.php?page=xnetvn-agent-hub-wp');
	await expect(page.locator('#xnetvn-endpoint')).toHaveValue(/xnetvn-agent-hub-wp\/mcp/);
	await expect(page.locator('[data-loading]')).toBeHidden();
	await expect(page.locator('[data-status-site]')).toContainText('50');
	await redactEnvironment(page, '#xnetvn-endpoint');
	await shot(page, 1);

	// 4. Keys: filters, status and actions. The filter on the demo Editor keeps the list
	// short, so the picture also shows the notice that an administrator cannot hold a key.
	await page.goto('/wp-admin/admin.php?page=xnetvn-agent-hub-wp-keys');
	await expect(page.locator('[data-keys] tr').first()).toBeVisible();
	await page.locator('#xnetvn-key-owner').fill(String(ownerId));
	await page.locator('[data-apply]').click();
	await expect(page.locator('[data-keys] tr')).toHaveCount(4);
	await page.locator('[data-apply]').blur();
	await bring(page, '[data-filter="state"]', 80);
	await expect(page.locator('[data-protected-personal-notice]')).toBeInViewport({ ratio: 1 });
	await shot(page, 4);

	// Revoke the key this run created, so repeats do not leave active keys.
	const revokeStatus = await page.evaluate(async id => {
		const config = (window as unknown as { xnetvnAgentHubConfig: { nonce: string } }).xnetvnAgentHubConfig;
		const response = await fetch(`/wp-json/xnetvn-agent-hub-wp/v1/keys/${id}`, {
			method: 'DELETE',
			headers: { 'X-WP-Nonce': config.nonce },
		});
		return response.status;
	}, createdKeyId);
	expect(revokeStatus).toBe(200);
	createdKeyRevoked = true;

	// 5. Tools: the reviewed catalog with tier and toolset filters.
	await page.goto('/wp-admin/admin.php?page=xnetvn-agent-hub-wp-tools');
	await expect(page.locator('[data-tools] article').first()).toBeVisible();
	await shot(page, 5);

	// 6. Activity: recent requests across both demo owners.
	await page.goto('/wp-admin/admin.php?page=xnetvn-agent-hub-wp-activity');
	await expect(page.locator('[data-activity] tr').first()).toBeVisible();
	await expect(page.locator('[data-loading]')).toBeHidden();
	await bring(page, '.xnetvn-table-wrap');
	await shot(page, 6);

	// 7. Activity filtered to the denials of the demo Editor, so no row of another
	// test run on the shared site is in the picture.
	await page.locator('#xnetvn-activity-owner').fill(String(ownerId));
	await page.locator('#xnetvn-activity-outcome').selectOption('denied');
	await page.locator('[data-apply]').click();
	await expect(page.locator('[data-activity] tr')).toHaveCount(3);
	await expect(page.locator('[data-activity] .xnetvn-outcome-denied')).toHaveCount(3);
	await expect(page.locator('[data-loading]')).toBeHidden();
	await page.locator('[data-apply]').blur();
	await bring(page, '.xnetvn-activity-filters', 48);
	await shot(page, 7);

	// 8. Settings: Access group.
	await page.goto('/wp-admin/admin.php?page=xnetvn-agent-hub-wp-settings');
	await expect(page.locator('[data-field="enabled"]')).toBeVisible();
	await shot(page, 8);

	// 9. Settings: Media group reached by scrolling the same form.
	await bring(page, '[data-group="media"]', 150);
	await page.waitForTimeout(200);
	await shot(page, 9);

	// 10. Help: connect a client, troubleshooting and emergency revocation.
	await page.goto('/wp-admin/admin.php?page=xnetvn-agent-hub-wp-help');
	await expect(page.locator('[data-help-steps]')).toBeVisible();
	await redactEnvironment(page, '#xnetvn-help-endpoint');
	await shot(page, 10);
});
