/**
 * Pure P13 helpers for owner-scoped key cleanup and settings restoration.
 * No Playwright import: the specs and the service-free regression share these rules.
 */

'use strict';

/**
 * Convert an id value to a positive integer, or return 0 when it is malformed.
 * Accepts JSON numbers and decimal strings; rejects null, booleans, empty strings and fractions.
 *
 * @param {unknown} value Raw id value.
 * @return {number} Positive integer id, or 0.
 */
function positiveId(value) {
	if (typeof value === 'number') {
		return Number.isInteger(value) && value > 0 ? value : 0;
	}
	if (typeof value === 'string' && /^[0-9]+$/.test(value)) {
		const parsed = Number(value);
		return Number.isSafeInteger(parsed) && parsed > 0 ? parsed : 0;
	}
	return 0;
}

/**
 * Select active keys owned by the current actor and created by the same suite run.
 * Every foreign-owner, other-run, inactive, unrelated and malformed entry is excluded.
 *
 * @param {Array<object>} entries Key metadata list returned by the REST endpoint.
 * @param {number|string} actorId Current fixture actor id from /wp/v2/users/me.
 * @param {string} runTag Per-run suffix appended to the key names of this suite.
 * @return {Array<object>} Entries safe to delete, in input order.
 */
function selectRevocableLeftovers(entries, actorId, runTag) {
	if (!Array.isArray(entries)) {
		return [];
	}
	if (typeof runTag !== 'string' || runTag.length === 0) {
		return [];
	}
	const actor = positiveId(actorId);
	if (actor <= 0) {
		return [];
	}
	const suffix = ' ' + runTag;
	return entries.filter(entry => {
		if (!entry || typeof entry !== 'object' || Array.isArray(entry)) {
			return false;
		}
		if (positiveId(entry.id) <= 0) {
			return false;
		}
		if (positiveId(entry.user_id) !== actor) {
			return false;
		}
		if (entry.status !== 'active') {
			return false;
		}
		if (typeof entry.name !== 'string') {
			return false;
		}
		return entry.name.startsWith('UI-KY ') && entry.name.endsWith(suffix);
	});
}

/**
 * Restore the four mutated UI-ST-01 controls from the snapshot read before the test.
 *
 * @param {object} form Playwright locator of the settings form.
 * @param {object} beforeSettings Snapshot values read through the settings API.
 * @return {Promise<void>} Resolves when every control has been written.
 */
async function restoreSettingsForm(form, beforeSettings) {
	if (!beforeSettings || typeof beforeSettings !== 'object' || Array.isArray(beforeSettings)) {
		throw new Error('The before settings snapshot must be an object.');
	}
	const maxKeys = positiveId(beforeSettings.max_keys_per_user);
	const rateLimit = positiveId(beforeSettings.rate_limit_key_per_min);
	const tierCeiling = beforeSettings.tier_ceiling;
	const roles = beforeSettings.allowed_roles_override;
	if (maxKeys <= 0) {
		throw new Error('The before settings snapshot has an invalid max_keys_per_user.');
	}
	if (rateLimit <= 0) {
		throw new Error('The before settings snapshot has an invalid rate_limit_key_per_min.');
	}
	if (typeof tierCeiling !== 'string' || tierCeiling.length === 0) {
		throw new Error('The before settings snapshot has an invalid tier_ceiling.');
	}
	const rolesValid = roles === null
		|| (Array.isArray(roles) && roles.every(role => typeof role === 'string' && role.length > 0));
	if (!rolesValid) {
		throw new Error('The before settings snapshot has an invalid allowed_roles_override.');
	}

	await form.locator('[data-field="max_keys_per_user"] input').fill(String(maxKeys));
	await form.locator('[data-field="rate_limit_key_per_min"] input').fill(String(rateLimit));
	await form.locator('[data-field="tier_ceiling"] select').selectOption(String(tierCeiling));
	if (roles === null) {
		await form.locator('[data-field="allowed_roles_override"] textarea').fill('');
		await form.locator('[data-field="allowed_roles_override_mode"] input[type="checkbox"]').uncheck();
	} else {
		await form.locator('[data-field="allowed_roles_override_mode"] input[type="checkbox"]').check();
		await form.locator('[data-field="allowed_roles_override"] textarea').fill(roles.join('\n'));
	}
}

module.exports = { selectRevocableLeftovers, restoreSettingsForm };
