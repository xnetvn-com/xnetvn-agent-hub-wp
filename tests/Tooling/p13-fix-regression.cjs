// Service-free regression for the P13 cleanup selection and settings restoration rules.
//
// The script uses Node built-ins only: no Playwright, no browser, no network,
// no subprocess and no temporary files. It checks the pure helper behavior
// first, then verifies that both E2E specs are wired to the shared helper.
//
// @package XNetVN\AgentHubWP

'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const ROOT = path.resolve(__dirname, '../..');
const { selectRevocableLeftovers, restoreSettingsForm } = require('../E2E/p13-fixtures.js');

/**
 * Assert the selector keeps only the current actor's active same-run keys.
 */
function selectorContract() {
	const runTag = 'run-4242-1700000000000';
	const actorId = 7;
	const ownSameRun = { id: 11, user_id: 7, name: `UI-KY cross 1700000000000 ${runTag}`, status: 'active' };
	const entries = [
		ownSameRun,
		{ id: 12, user_id: 7, name: `UI-KY cross 1700000000001 ${runTag}`, status: 'active' },
		{ id: 13, user_id: 8, name: `UI-KY cross 1700000000002 ${runTag}`, status: 'active' },
		{ id: 14, user_id: 7, name: 'UI-KY cross 1700000000003 run-else-1', status: 'active' },
		{ id: 15, user_id: 7, name: `UI-KY cross 1700000000004 ${runTag}`, status: 'revoked' },
		{ id: 16, user_id: 7, name: `OTHER cross 1700000000005 ${runTag}`, status: 'active' },
		{ id: 17, user_id: 7, name: `UI-KYwrong ${runTag}`, status: 'active' },
		{ id: 18, user_id: 7, name: `UI-KY other ${runTag} extra`, status: 'active' },
		null,
		{ user_id: 7, name: `UI-KY no id ${runTag}`, status: 'active' },
		{ id: 'abc', user_id: 7, name: `UI-KY bad id ${runTag}`, status: 'active' },
		{ id: 19, name: `UI-KY no owner ${runTag}`, status: 'active' },
		{ id: 20, user_id: null, name: `UI-KY null owner ${runTag}`, status: 'active' },
		{ id: 21, user_id: 'abc', name: `UI-KY bad owner ${runTag}`, status: 'active' },
		{ id: 22, user_id: 7, name: null, status: 'active' },
		{ id: 23, user_id: 7, status: 'active' },
		{ id: 24, user_id: 7, name: 12345, status: 'active' },
	];
	const before = entries.map(entry => entry && entry.id);
	const selected = selectRevocableLeftovers(entries, actorId, runTag);
	assert.deepEqual(selected.map(entry => entry.id), [11, 12], 'Only active keys of the actor from this run may be selected');
	assert.equal(selected[0], ownSameRun, 'The selected entries must be the original metadata objects');
	assert.deepEqual(entries.map(entry => entry && entry.id), before, 'The selector must not mutate its input');
	assert.deepEqual(selectRevocableLeftovers(entries, actorId, ''), [], 'An empty run tag must select nothing');
	assert.deepEqual(selectRevocableLeftovers(entries, actorId, null), [], 'A non-string run tag must select nothing');
	assert.deepEqual(selectRevocableLeftovers(entries, 0, runTag), [], 'An invalid actor id must select nothing');
	assert.deepEqual(selectRevocableLeftovers(entries, 'abc', runTag), [], 'A non-numeric actor id must select nothing');
	assert.deepEqual(selectRevocableLeftovers(null, actorId, runTag), [], 'A missing list must select nothing');
	assert.deepEqual(selectRevocableLeftovers([], actorId, runTag), [], 'An empty list must select nothing');
}

/**
 * Build a fake Playwright form that accepts only the five restored controls.
 *
 * @return {{form:object,state:object,actions:Array<object>}} Fake form and recorded state.
 */
function createFakeForm() {
	const state = {
		max_keys_per_user: '',
		rate_limit_key_per_min: '',
		tier_ceiling: '',
		allowed_roles_override: '',
		modeChecked: false,
	};
	const actions = [];
	const allowedSelectors = {
		max_keys_per_user: '[data-field="max_keys_per_user"] input',
		rate_limit_key_per_min: '[data-field="rate_limit_key_per_min"] input',
		tier_ceiling: '[data-field="tier_ceiling"] select',
		allowed_roles_override: '[data-field="allowed_roles_override"] textarea',
		mode: '[data-field="allowed_roles_override_mode"] input[type="checkbox"]',
	};
	const makeLocator = selector => {
		const entry = Object.entries(allowedSelectors).find(item => item[1] === selector);
		if (!entry) {
			throw new Error(`Unexpected settings selector: ${selector}`);
		}
		const key = entry[0];
		return {
			async fill(value) {
				if (key === 'mode') {
					throw new Error('The mode checkbox cannot be filled.');
				}
				state[key] = String(value);
				actions.push({ action: 'fill', key, value: String(value) });
			},
			async selectOption(value) {
				if (key !== 'tier_ceiling') {
					throw new Error('Only the tier ceiling select may choose an option.');
				}
				state[key] = String(value);
				actions.push({ action: 'selectOption', key, value: String(value) });
			},
			async check() {
				if (key !== 'mode') {
					throw new Error('Only the mode checkbox may be checked.');
				}
				state.modeChecked = true;
				actions.push({ action: 'check', key: 'mode' });
			},
			async uncheck() {
				if (key !== 'mode') {
					throw new Error('Only the mode checkbox may be unchecked.');
				}
				state.modeChecked = false;
				actions.push({ action: 'uncheck', key: 'mode' });
			},
		};
	};
	return {
		state,
		actions,
		form: {
			locator: selector => makeLocator(selector),
		},
	};
}

/**
 * Assert the settings restore helper writes the exact snapshot for null and array modes.
 */
async function restoreContract() {
	const defaults = {
		max_keys_per_user: 10,
		rate_limit_key_per_min: 120,
		tier_ceiling: 'destructive',
		allowed_roles_override: null,
	};
	const defaultForm = createFakeForm();
	await restoreSettingsForm(defaultForm.form, defaults);
	assert.deepEqual(defaultForm.state, {
		max_keys_per_user: '10',
		rate_limit_key_per_min: '120',
		tier_ceiling: 'destructive',
		allowed_roles_override: '',
		modeChecked: false,
	}, 'The default snapshot must be written back with the mode unchecked');
	assert.deepEqual(defaultForm.actions, [
		{ action: 'fill', key: 'max_keys_per_user', value: '10' },
		{ action: 'fill', key: 'rate_limit_key_per_min', value: '120' },
		{ action: 'selectOption', key: 'tier_ceiling', value: 'destructive' },
		{ action: 'fill', key: 'allowed_roles_override', value: '' },
		{ action: 'uncheck', key: 'mode' },
	], 'The default restore must write every control in order');

	const custom = {
		max_keys_per_user: 7,
		rate_limit_key_per_min: 45,
		tier_ceiling: 'write',
		allowed_roles_override: ['editor'],
	};
	const customForm = createFakeForm();
	await restoreSettingsForm(customForm.form, custom);
	assert.deepEqual(customForm.state, {
		max_keys_per_user: '7',
		rate_limit_key_per_min: '45',
		tier_ceiling: 'write',
		allowed_roles_override: 'editor',
		modeChecked: true,
	}, 'The non-default snapshot must be written back with the mode checked');
	assert.deepEqual(customForm.actions, [
		{ action: 'fill', key: 'max_keys_per_user', value: '7' },
		{ action: 'fill', key: 'rate_limit_key_per_min', value: '45' },
		{ action: 'selectOption', key: 'tier_ceiling', value: 'write' },
		{ action: 'check', key: 'mode' },
		{ action: 'fill', key: 'allowed_roles_override', value: 'editor' },
	], 'The non-default restore must write every control in order');

	const multi = {
		max_keys_per_user: 12,
		rate_limit_key_per_min: 90,
		tier_ceiling: 'read',
		allowed_roles_override: ['editor', 'author'],
	};
	const multiForm = createFakeForm();
	await restoreSettingsForm(multiForm.form, multi);
	assert.equal(multiForm.state.allowed_roles_override, 'editor\nauthor', 'Multiple roles must be joined with newlines');
	assert.equal(multiForm.state.modeChecked, true, 'A non-empty role list must check the mode');

	const denyAll = {
		max_keys_per_user: 10,
		rate_limit_key_per_min: 120,
		tier_ceiling: 'destructive',
		allowed_roles_override: [],
	};
	const denyForm = createFakeForm();
	await restoreSettingsForm(denyForm.form, denyAll);
	assert.equal(denyForm.state.allowed_roles_override, '', 'An empty role list must clear the textarea');
	assert.equal(denyForm.state.modeChecked, true, 'An empty role list must still check the mode');

	await assert.rejects(
		() => restoreSettingsForm(createFakeForm().form, { ...defaults, max_keys_per_user: 0 }),
		/max_keys_per_user/,
		'An invalid numeric snapshot field must fail closed before writing',
	);
	await assert.rejects(
		() => restoreSettingsForm(createFakeForm().form, { ...defaults, allowed_roles_override: 'editor' }),
		/allowed_roles_override/,
		'A non-array role value must fail closed before writing',
	);
	await assert.rejects(
		() => restoreSettingsForm(createFakeForm().form, null),
		/snapshot/,
		'A null snapshot must fail closed before writing',
	);
}

/**
 * Assert both specs use the shared pure helpers and the actor/run wiring.
 */
function staticContract() {
	const keysSource = fs.readFileSync(path.join(ROOT, 'tests/E2E/ui-keys.spec.js'), 'utf8');
	const settingsSource = fs.readFileSync(path.join(ROOT, 'tests/E2E/ui-settings.spec.js'), 'utf8');
	const problems = [];
	const requirePattern = /require\(\s*['"]\.\/p13-fixtures(?:\.js)?['"]\s*\)/;

	if (!requirePattern.test(keysSource)) {
		problems.push('ui-keys.spec.js does not require ./p13-fixtures');
	}
	const missingKeys = [];
	if (!/\buser_id\b/.test(keysSource)) {
		missingKeys.push('user_id');
	}
	if (!/\bRUN_TAG\b/.test(keysSource)) {
		missingKeys.push('RUN_TAG');
	}
	if (!/\bselectRevocableLeftovers\b/.test(keysSource)) {
		missingKeys.push('selectRevocableLeftovers');
	}
	if (missingKeys.length > 0) {
		problems.push(`ui-keys.spec.js lacks ${missingKeys.join('/')}`);
	}
	if (!/selectRevocableLeftovers\(\s*list\s*,\s*actorId\s*,\s*RUN_TAG\s*\)/.test(keysSource)) {
		problems.push('ui-keys.spec.js does not call selectRevocableLeftovers(list, actorId, RUN_TAG)');
	}

	if (!requirePattern.test(settingsSource)) {
		problems.push('ui-settings.spec.js does not require ./p13-fixtures');
	}
	if (/\bSITE_DEFAULTS\b/.test(settingsSource)) {
		problems.push('ui-settings.spec.js still uses SITE_DEFAULTS');
	}
	if (!settingsSource.includes('before.settings')) {
		problems.push('ui-settings.spec.js does not use before.settings');
	}
	if (!/restoreSettingsForm\(\s*form\s*,\s*before\.settings\s*\)/.test(settingsSource)) {
		problems.push('ui-settings.spec.js does not call restoreSettingsForm(form, before.settings)');
	}

	if (problems.length > 0) {
		throw new Error(`static spec wiring missing (${problems.join('; ')})`);
	}
}

/**
 * Run the helper behavior checks first, then the static spec wiring checks.
 */
async function main() {
	selectorContract();
	await restoreContract();
	staticContract();
	process.stdout.write('P13 cleanup and settings restoration regression passed.\n');
}

main().catch(error => {
	process.stderr.write(`P13 cleanup and settings restoration regression failed: ${error && error.message ? error.message : String(error)}\n`);
	if (process.env.P13_REGRESSION_DEBUG) {
		process.stderr.write(String(error && error.stack ? error.stack : '') + '\n');
	}
	process.exitCode = 1;
});
