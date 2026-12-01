// Guard the reviewed npm `overrides` that keep the advisory gate green without
// weakening it. If someone removes an override, this fails with the reason
// instead of leaving a silent regression that only CI would notice weeks later.
//
// Scope: this checks the declared and resolved DEPENDENCY tree only. It says
// nothing about code bundled inside an upstream tarball; the audit gate is the
// same one `main` runs, so bundled code is out of scope for both.
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..', '..');
const manifest = JSON.parse(fs.readFileSync(path.join(root, 'package.json'), 'utf8'));
const lock = JSON.parse(fs.readFileSync(path.join(root, 'package-lock.json'), 'utf8'));

// Each entry: the pin, and why a weaker mechanism cannot replace it.
const reviewed = {
  'isomorphic-git': {
    reason: '@wp-playground/storage pins isomorphic-git to one exact version, so npm audit fix cannot move it',
    minimum: '1.44.19',
  },
  glob: { reason: 'moderate traversal advisory below 14.0.7', minimum: '14.0.7' },
  minimatch: { reason: 'moderate DoS advisory below 11.0.10', minimum: '11.0.10' },
  qs: { reason: 'moderate DoS advisory below 6.17.0', minimum: '6.17.0' },
  rimraf: { reason: 'transitive through the vulnerable glob', minimum: '6.1.4' },
};

// Pins that `main` already carried before this change. Losing one is a
// regression even while `npm audit` stays silent, so they are asserted by both
// presence here and a resolution floor below. The floors are the versions main
// resolved, because a silent downgrade once slipped through a presence-only
// check: ajv 8.20.0 fell to 8.18.0 and js-yaml 5.4.3 fell to 3.15.2 while the
// audit still reported zero vulnerabilities.
const inherited = {
  ajv: '8.20.0',
  ws: '8.22.0',
  'fast-xml-parser': '5.12.0',
  '@wordpress/env': null,
};

const cmp = (a, b) => {
  const pa = String(a).split('.').map(Number);
  const pb = String(b).split('.').map(Number);
  for (let i = 0; i < 3; i += 1) {
    if ((pa[i] || 0) !== (pb[i] || 0)) return (pa[i] || 0) - (pb[i] || 0);
  }
  return 0;
};

const overrides = manifest.overrides || {};
for (const [name, spec] of Object.entries(reviewed)) {
  assert.ok(
    Object.prototype.hasOwnProperty.call(overrides, name),
    `${name} override is missing: ${spec.reason}`,
  );
}
for (const name of Object.keys(inherited)) {
  assert.ok(
    Object.prototype.hasOwnProperty.call(overrides, name),
    `${name} override was inherited from main and must not be dropped`,
  );
}

// Resolution must be checked in the LOCKFILE, not by assuming root hoisting.
// The earlier version of this check skipped a missing node_modules entry, so
// deleting the installed copy passed; and reading one hoisted path cannot see
// a nested copy that still resolves below the floor.
const packages = lock.packages || {};
const resolved = (name) =>
  Object.entries(packages)
    .filter(([entry]) => entry === `node_modules/${name}` || entry.endsWith(`/node_modules/${name}`))
    .map(([entry, meta]) => ({ entry, version: meta.version }))
    // Link entries carry no version of their own; the target entry is checked too.
    .filter((item) => typeof item.version === 'string');

for (const [name, spec] of Object.entries(reviewed)) {
  const copies = resolved(name);
  assert.ok(copies.length > 0, `${name} is declared but resolves to nothing in package-lock.json`);
  for (const copy of copies) {
    assert.ok(
      cmp(copy.version, spec.minimum) >= 0,
      `${name}@${copy.version} at ${copy.entry} is below the reviewed ${spec.minimum}`,
    );
  }
}

// Inherited pins keep their own floor so a silent downgrade fails here even
// when nobody publishes an advisory for it.
for (const [name, floor] of Object.entries(inherited)) {
  if (floor === null) continue;
  const copies = resolved(name);
  assert.ok(copies.length > 0, `${name} was inherited from main but now resolves to nothing`);
  for (const copy of copies) {
    assert.ok(
      cmp(copy.version, floor) >= 0,
      `${name}@${copy.version} at ${copy.entry} is below main's ${floor}`,
    );
  }
}

// `@wordpress/env` is an object of nested pins; assert them explicitly.
const wpEnv = overrides['@wordpress/env'];
assert.equal(typeof wpEnv, 'object', '@wordpress/env overrides must keep their nested pins');
for (const [name, expected] of Object.entries(wpEnv)) {
  const copies = resolved(name);
  assert.ok(copies.length > 0, `@wordpress/env override for ${name} resolves to nothing`);
  for (const copy of copies) {
    assert.ok(
      cmp(copy.version, expected) >= 0,
      `${name}@${copy.version} at ${copy.entry} is below the @wordpress/env pin ${expected}`,
    );
  }
}

// The audit must stay clean at the SAME threshold main uses: no narrowing flag.
// Inspect only the executed `run:` lines, not the explanatory comments: the
// comments name the rejected flags on purpose so the next reader knows why.
const workflow = fs.readFileSync(path.join(root, '.github/workflows/dependency-audit.yml'), 'utf8');
const auditCommands = workflow
  .split('\n')
  .map((line) => line.trim())
  .filter((line) => line.startsWith('run:') && line.includes('npm audit'));
assert.ok(auditCommands.length > 0, 'the workflow must still run an npm audit');
for (const command of auditCommands) {
  assert.match(
    command,
    /^run: npm audit --package-lock-only$/,
    `${command} must keep the full scope and the default threshold`,
  );
}

// No live registry call here: the dedicated workflow owns advisory enforcement,
// and a duplicate network audit turned a tooling check into a flaky gate that
// threw on any nonzero exit before its own assertion could report why.
process.stdout.write('Advisory overrides, inherited pins and the untouched audit gate verified.\n');
