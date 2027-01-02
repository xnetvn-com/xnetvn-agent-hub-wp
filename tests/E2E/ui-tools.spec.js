const { test, expect } = require('@playwright/test');
const AxeBuilder = require('@axe-core/playwright').default;
const { loginAs, hubFor, installSecretCleanup, assertSafeArtifacts, WCAG_TAGS, A11Y_WIDTHS } = require('./ui-helpers');

/**
 * UI-TL tools catalog lookup by name and risk tier.
 *
 * Runner flow (lab shell, not the browser), in this exact order:
 * 1. snapshot: RTL_AGENT=codex python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" exec --dir /home/udev/xdev/projects/githubcom/wordpress/xnetvn-agent-hub-wp --name xnetvn-agent-hub-wp toolbox -- bash /work/infra/remote/run-wp.sh wp69 eval-file /work/tests/E2E/ui-fixture.php snapshot --use-include (replace wp69 with the site being run)
 * 2. e2e: RTL_AGENT=codex python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" e2e --dir /home/udev/xdev/projects/githubcom/wordpress/xnetvn-agent-hub-wp --name xnetvn-agent-hub-wp --base-url "$UI_BASE_URL" -- sh -c 'npm ci --ignore-scripts --no-audit --no-fund && npx playwright test --config=tests/E2E/playwright.remote.config.js --grep UI-TL'
 * 3. restore: the exec command of step 1 with restore instead of snapshot, in a finally block
 *
 * UI-TL-01 and UI-TL-02 mock the tools GET with a fixed catalog spanning
 * several toolsets and tiers, including Unicode, a long name and markup-like
 * text that must render as text. UI-TL-03 reads the real catalog. Filtering
 * is client-side: typing must never issue another tools GET. No response
 * value is ever asserted as a credential and the browser never calls MCP.
 */

const ARTIFACTS_DIR = process.env.RTL_ARTIFACTS_DIR;
const TRANSLATED = process.env.UI_TRANSLATED === '1';

const CATALOG = [
	{ name: 'content/read-post', tool_name: 'read_post', label: 'Read post', description: 'Read a published post.', tier: 'read', toolset: 'content', visibility_cap: 'read' },
	{ name: 'content/publish-post-with-a-very-long-stable-suffix-for-overflow', tool_name: 'publish_post', label: 'Xuất bản bài viết 日本語', description: 'Create or change content. Long description. Long description. Long description. Long description.', tier: 'write', toolset: 'content', visibility_cap: 'edit_posts' },
	{ name: 'media/delete-asset', tool_name: 'delete_asset', label: 'Delete media', description: 'Permanently delete <img src="x" onerror="alert(1)"> permitted media.', tier: 'destructive', toolset: 'media', visibility_cap: 'delete_posts' },
	{ name: 'system/site-info', tool_name: 'site_info', label: 'Site info', description: 'View site facts.', tier: 'read', toolset: 'system', visibility_cap: 'manage_options' },
	{ name: 'users/suspend-user', tool_name: 'suspend_user', label: 'Suspend user', description: 'Manage site operations on accounts.', tier: 'destructive', toolset: 'users', visibility_cap: 'manage_options' },
];

/**
 * Serve the fixed catalog for every tools GET and count the calls.
 *
 * @param {import('@playwright/test').Page} page Browser page.
 * @returns {() => number} Reads the tools GET count so far.
 */
async function mockToolsCatalog(page) {
	let calls = 0;
	await page.route('**/xnetvn-agent-hub-wp/v1/tools**', async route => {
		if (route.request().method() !== 'GET') {
			await route.continue();
			return;
		}
		calls += 1;
		await route.fulfill({
			status: 200,
			contentType: 'application/json',
			body: JSON.stringify(CATALOG),
		});
	});
	return () => calls;
}

test.afterEach(async ({ page }) => {
	await installSecretCleanup(page);
});

test('UI-TL-01 search narrows by name and two filters combine with AND', async ({ page }) => {
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));
	const toolCalls = await mockToolsCatalog(page);
	await loginAs(page, 'administrator');
	const root = await hubFor(page, 'tools');
	const search = root.locator('#xnetvn-tool-search');
	const toolset = root.locator('#xnetvn-tool-toolset');
	const tier = root.locator('#xnetvn-tool-tier');
	await expect(search).toBeVisible();
	await expect(toolset).toBeVisible();
	await expect(tier).toBeVisible();
	// Every filter exposes an accessible name; WordPress components may not render label[for].
	await expect(root.getByRole('searchbox', { name: 'Search tools' }), 'search accessible name').toHaveCount(1);
	await expect(root.getByRole('combobox', { name: 'Toolset' }), 'toolset accessible name').toHaveCount(1);
	await expect(root.getByRole('combobox', { name: 'Risk level' }), 'risk level accessible name').toHaveCount(1);
	expect(await search.getAttribute('type'), 'search input type').toBe('search');
	const toolsetOptions = await toolset.locator('option').allTextContents();
	expect(toolsetOptions[0], 'toolset starts with All').toMatch(/all/i);
	for (const value of ['content', 'media', 'system', 'users']) {
		expect(await toolset.locator(`option[value="${value}"]`).count(), `toolset option ${value}`).toBe(1);
	}
	for (const value of ['all', 'read', 'write', 'destructive']) {
		expect(await tier.locator(`option[value="${value}"]`).count(), `tier option ${value}`).toBe(1);
	}
	expect(await tier.locator('option[value="admin"]').count(), 'admin tier option is absent').toBe(0);
	await expect(root.locator('[data-tools] article')).toHaveCount(5);
	// A substring matches across name, label and description, case-insensitively.
	await search.fill('POST');
	await expect(root.locator('[data-tools] article')).toHaveCount(2);
	// Surrounding whitespace is trimmed before matching.
	await search.fill('  post  ');
	await expect(root.locator('[data-tools] article')).toHaveCount(2);
	// Unicode matches the localized label.
	await search.fill('日本語');
	await expect(root.locator('[data-tools] article')).toHaveCount(1);
	await expect(root.locator('[data-tools] article code').first()).toContainText('content/publish-post');
	// The two selects combine with AND: content narrows nothing here, write keeps one.
	await search.fill('post');
	await toolset.selectOption('content');
	await expect(root.locator('[data-tools] article')).toHaveCount(2);
	await tier.selectOption('write');
	await expect(root.locator('[data-tools] article')).toHaveCount(1);
	await expect(root.locator('[data-tools] article code').first()).toContainText('content/publish-post');
	// The live count names shown and total and is announced through a live region.
	const liveCount = root.locator('[data-tools-count]');
	await expect(liveCount).toContainText('1 of 5 tools');
	await expect(liveCount, 'count role').toHaveAttribute('role', 'status');
	await expect(liveCount, 'count live region').toHaveAttribute('aria-live', 'polite');
	// Results sort by name; filtering never refetches the catalog.
	await search.fill('');
	await toolset.selectOption('all');
	await tier.selectOption('all');
	const names = await root.locator('[data-tools] article code').allTextContents();
	expect([...names].sort((left, right) => left.localeCompare(right)), 'catalog sorts by name').toEqual(names);
	expect(toolCalls(), 'one tools GET for the whole session').toBe(1);
	expect(errors, 'no client script error').toEqual([]);
});

test('UI-TL-02 empty results clear back to the full catalog as plain text', async ({ page }) => {
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));
	const toolCalls = await mockToolsCatalog(page);
	await loginAs(page, 'administrator');
	const root = await hubFor(page, 'tools');
	const search = root.locator('#xnetvn-tool-search');
	await search.fill('zzz-no-such-tool');
	await expect(root.locator('[data-tools] article')).toHaveCount(0);
	await expect(root.locator('[data-tools-no-results]')).toBeVisible();
	await expect(root.locator('[data-tools-count]')).toContainText('0 of 5 tools');
	const clear = root.locator('[data-clear]');
	await expect(clear).toContainText('Clear filters');
	expect(await clear.getAttribute('type'), 'clear never submits').toBe('button');
	await clear.click();
	// Clearing restores every control and the whole catalog.
	expect(await search.inputValue(), 'search resets').toBe('');
	expect(await root.locator('#xnetvn-tool-toolset').inputValue(), 'toolset resets').toBe('all');
	expect(await root.locator('#xnetvn-tool-tier').inputValue(), 'tier resets').toBe('all');
	await expect(root.locator('[data-tools] article')).toHaveCount(5);
	await expect(root.locator('[data-tools-no-results]')).toBeHidden();
	await expect(root.locator('[data-tools-count]')).toContainText('5 of 5 tools');
	// Markup-like catalog text renders as text, never as elements.
	const media = root.locator('[data-tools] article', { hasText: 'media/delete-asset' });
	await expect(media).toContainText('<img src="x"');
	expect(await root.locator('[data-tools] img').count(), 'no element from catalog text').toBe(0);
	expect(toolCalls(), 'clearing refetches nothing').toBe(1);
	expect(errors, 'no client script error').toEqual([]);
});

test('UI-TL-03 catalog lists metadata without any run action or MCP call', async ({ page }) => {
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));
	const mcpCalls = [];
	page.on('request', request => {
		if (/\/mcp(\?|$)/.test(request.url())) {
			mcpCalls.push(request.url());
		}
	});
	await loginAs(page, 'administrator');
	const root = await hubFor(page, 'tools');
	// The real catalog feeds this case: shown and total agree on a full list.
	const count = root.locator('[data-tools-count]');
	await expect(count).toContainText(/of \d+ tools/);
	const match = /(\d+) of (\d+) tools/.exec(await count.textContent());
	expect(match, 'count names shown and total').not.toBeNull();
	const shown = Number(match[1]);
	const total = Number(match[2]);
	expect(shown, 'full catalog after load').toBe(total);
	const articles = root.locator('[data-tools] article');
	if (total > 0) {
		await expect(articles.first()).toBeVisible();
		expect(await articles.count(), 'count matches rendered articles').toBe(total);
		const first = articles.first();
		await expect(first.locator('h2')).not.toBeEmpty();
		await expect(first.locator('code').first()).not.toBeEmpty();
		// The technical-details disclosure is labelled and starts collapsed.
		const disclosure = first.locator('details').first();
		await expect(first.locator('details'), 'technical details disclosure').toHaveCount(1);
		await expect(disclosure.locator('summary').first(), 'details label').toHaveText(/technical details/i);
		expect(await disclosure.evaluate(node => node.open), 'details start collapsed').toBe(false);
	}
	// No run action exists and the permission warning always explains the boundary.
	expect(await root.getByRole('button', { name: /run/i }).count(), 'no Run button').toBe(0);
	expect(await root.getByRole('link', { name: /run/i }).count(), 'no Run link').toBe(0);
	await expect(root).toContainText('Execution always rechecks');
	expect(mcpCalls, 'no MCP request from the catalog page').toEqual([]);
	// Keyboard, viewports and contrast hold on the lookup controls at all four widths.
	for (const size of A11Y_WIDTHS) {
		await page.setViewportSize(size);
		const resized = await hubFor(page, 'tools');
		await expect(resized.locator('#xnetvn-tool-search'), `search at ${size.width}px`).toBeVisible();
		const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
		expect(overflow, `body overflow at ${size.width}px`).toBeLessThanOrEqual(1);
		await resized.locator('#xnetvn-tool-search').focus();
		await expect(resized.locator('#xnetvn-tool-search'), `focus at ${size.width}px`).toBeFocused();
		const focused = await resized.locator('#xnetvn-tool-search').evaluate(node => {
			const rect = node.getBoundingClientRect();
			return rect.width > 0 && rect.height > 0 && rect.top >= 0 && rect.left >= 0
				&& rect.right <= document.documentElement.clientWidth + 1;
		});
		expect(focused, `focus stays in view at ${size.width}px`).toBe(true);
		const results = await new AxeBuilder({ page }).include('.xnetvn-agent-hub[data-view="tools"]').withTags(WCAG_TAGS).analyze();
		expect(results.violations.map(violation => violation.id), `axe violations at ${size.width}px`).toEqual([]);
	}
	if (ARTIFACTS_DIR) {
		await assertSafeArtifacts(ARTIFACTS_DIR);
	}
	expect(errors, 'no client script error').toEqual([]);
});

test('UI-TL-04 tools filter by text, group and risk and announce the count', async ({ page }) => {
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));
	const toolCalls = await mockToolsCatalog(page);
	await loginAs(page, 'administrator');
	const root = await hubFor(page, 'tools');
	const count = root.locator('[data-tools-count]');
	await expect(count, 'count role').toHaveAttribute('role', 'status');
	await expect(count, 'count live region').toHaveAttribute('aria-live', 'polite');
	await expect(count).toContainText('5 of 5 tools');
	await root.locator('#xnetvn-tool-search').fill('post');
	await expect(count, 'text filter count').toContainText('2 of 5 tools');
	await root.locator('#xnetvn-tool-toolset').selectOption('content');
	await expect(count, 'group filter count').toContainText('2 of 5 tools');
	await root.locator('#xnetvn-tool-tier').selectOption('write');
	await expect(count, 'risk filter count').toContainText('1 of 5 tools');
	await expect(root.locator('[data-tools] article code').first()).toContainText('content/publish-post');
	expect(toolCalls(), 'one tools GET for the session').toBe(1);
	expect(errors, 'no client script error').toEqual([]);
});

test('UI-TL-05 empty catalog shows a clear message without results', async ({ page }) => {
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));
	await page.route('**/xnetvn-agent-hub-wp/v1/tools**', async route => {
		if (route.request().method() !== 'GET') {
			await route.continue();
			return;
		}
		await route.fulfill({ status: 200, contentType: 'application/json', body: '[]' });
	});
	await loginAs(page, 'administrator');
	const root = await hubFor(page, 'tools');
	await expect(root.locator('[data-empty]')).toBeVisible();
	await expect(root.locator('[data-empty]')).toContainText(/No tools available/i);
	await expect(root.locator('[data-tools] article')).toHaveCount(0);
	await expect(root.locator('[data-tools-count]')).toContainText('0 of 0 tools');
	await expect(root.locator('[data-tools-no-results]')).toBeHidden();
	expect(errors, 'no client script error').toEqual([]);
});

test('UI-TL-06 failed catalog read keeps a clear error and recovers with one retry', async ({ page }) => {
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));
	let calls = 0;
	await page.route('**/xnetvn-agent-hub-wp/v1/tools**', async route => {
		if (route.request().method() !== 'GET') {
			await route.continue();
			return;
		}
		calls += 1;
		if (calls === 1) {
			await route.fulfill({ status: 500, contentType: 'application/json', body: '{}' });
			return;
		}
		await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(CATALOG) });
	});
	await loginAs(page, 'administrator');
	const root = await hubFor(page, 'tools');
	await expect(root.locator('[data-error]')).toBeVisible();
	await expect(root.locator('[data-error-text]')).not.toBeEmpty();
	await expect(root.locator('[data-retry]')).toContainText('Try again');
	await expect(root.locator('[data-tools] article')).toHaveCount(0);
	await root.locator('[data-retry]').click();
	await expect(root.locator('[data-error]')).toBeHidden();
	await expect(root.locator('[data-tools] article')).toHaveCount(5);
	expect(calls, 'one retry GET').toBe(2);
	expect(errors, 'no client script error').toEqual([]);
});

test('UI-TL-07 tools announce loading until the catalog read settles', async ({ page }) => {
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));
	let release = () => {};
	const blocked = new Promise(resolve => { release = resolve; });
	await page.route('**/xnetvn-agent-hub-wp/v1/tools**', async route => {
		if (route.request().method() !== 'GET') {
			await route.continue();
			return;
		}
		await blocked;
		await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(CATALOG) });
	});
	await loginAs(page, 'administrator');
	await page.goto('/wp-admin/admin.php?page=xnetvn-agent-hub-wp-tools');
	const root = page.locator('.xnetvn-agent-hub[data-view="tools"]');
	await expect(root).toBeVisible();
	await expect(root.locator('[data-loading]')).toBeVisible();
	await expect(root, 'busy while loading').toHaveAttribute('aria-busy', 'true');
	release();
	await expect(root.locator('[data-loading]')).toBeHidden();
	await expect(root, 'settled after load').toHaveAttribute('aria-busy', 'false');
	await expect(root.locator('[data-tools] article')).toHaveCount(5);
	expect(errors, 'no client script error').toEqual([]);
});

test('UI-TL-08 tool titles and descriptions are marked as English', async ({ page }) => {
	await loginAs(page, 'administrator');
	const root = await hubFor(page, 'tools');
	const articles = root.locator('[data-tools] article');
	await expect(articles.first()).toBeVisible();
	const marks = await articles.evaluateAll(nodes => nodes.map(node => {
		const [description, risk] = node.querySelectorAll(':scope > p');
		return [node.querySelector('h2').getAttribute('lang'), description.getAttribute('lang'), risk.getAttribute('lang')];
	}));
	expect(marks.length).toBeGreaterThan(0);
	// The risk sentence is translated, so it keeps the language of the page.
	expect(marks.filter(([title, description, risk]) => title !== 'en' || description !== 'en' || risk !== null)).toEqual([]);
});

test('UI-TL-09 text marked as English is not translated', async ({ page }) => {
	test.skip(!TRANSLATED, 'needs the temporary translation, see docs/en/TESTING.md section 4.4');
	await loginAs(page, 'administrator');
	const root = await hubFor(page, 'tools');
	const marked = root.locator('[data-tools] article [lang="en"]');
	await expect(marked.first()).toBeVisible();
	// Both halves of the translation are loaded: the menu comes from PHP, the button from the script.
	await expect(page.locator('#toplevel_page_xnetvn-agent-hub-wp .wp-menu-name')).toHaveText(/^Việt /);
	await expect(root.locator('[data-clear]')).toHaveText(/^Việt /);
	const texts = await marked.allTextContents();
	expect(texts.filter(text => text.trim().startsWith('Việt'))).toEqual([]);
});
