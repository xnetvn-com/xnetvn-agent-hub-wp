/**
 * Render docs/assets/banner-light.png from docs/assets/banner-light.svg on the shared lab.
 *
 * The configuration of this folder runs this file together with capture.spec.ts. To render
 * only the banner, run from the root of the worktree after the lease and the sync that the
 * header of capture.spec.ts shows:
 *   "${RTL[@]}" e2e --dir "$PWD" --base-url "$UI_BASE_URL" -- sh -c 'npm ci --ignore-scripts --no-audit --no-fund && npx playwright test --config=docs/listing/playwright.capture.config.js banner.spec.ts'
 *
 * The picture arrives in the folder listing/ of the downloaded artifacts. Copy it to
 * docs/assets/.
 */
import { test } from '@playwright/test';
import { mkdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';

const OUT = join(process.env.RTL_ARTIFACTS_DIR || '/artifacts', 'listing');
mkdirSync(OUT, { recursive: true });

test.use({ viewport: { width: 1280, height: 640 }, deviceScaleFactor: 1 });

test('render the light banner', async ({ page }) => {
	const svg = readFileSync(join(__dirname, '..', 'assets', 'banner-light.svg'), 'utf8');
	await page.setContent(`<style>*{margin:0}svg{display:block}</style>${svg}`);
	await page.screenshot({ path: join(OUT, 'banner-light.png') });
});
