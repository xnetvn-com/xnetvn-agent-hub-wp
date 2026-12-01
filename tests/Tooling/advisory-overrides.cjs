// Guard the reviewed npm `overrides` that keep the advisory gate green without
// weakening it. If someone removes an override or silently downgrades it, this
// fails with the reason instead of leaving a regression only CI would notice.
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

// Every required pin states its floor HERE, as a constant. Never derive a floor
// from the manifest: the manifest is the thing under test, so a coordinated
// declaration+lockfile downgrade would otherwise supply its own passing floor.
const REQUIRED = {
  // floor: the version main resolved or the reviewed minimum, whichever is higher.
  ajv: { floor: '8.20.0', why: 'inherited from main; a silent downgrade is a regression' },
  ws: { floor: '8.22.0', why: 'inherited from main' },
  'fast-xml-parser': { floor: '5.12.0', why: 'inherited from main' },
  'isomorphic-git': {
    floor: '1.44.19',
    why: '@wp-playground/storage pins isomorphic-git to one exact version, so npm audit fix cannot move it',
  },
  glob: { floor: '14.0.7', why: 'moderate traversal advisory below 14.0.7' },
  minimatch: { floor: '11.0.10', why: 'moderate DoS advisory below 11.0.10' },
  qs: { floor: '6.17.1', why: 'moderate DoS advisory below 6.17.0; 6.17.1 is the reviewed pin' },
  rimraf: { floor: '6.1.4', why: 'transitive through the vulnerable glob' },
};

// Nested pins live under the `@wordpress/env` override object. They are listed
// separately because deleting a child key previously left the parent present and
// the old check iterated whatever keys remained, so a missing child passed.
const REQUIRED_NESTED = {
  '@wordpress/env': {
    'simple-git': { floor: '4.0.2', why: 'inherited from main' },
    'js-yaml': { floor: '5.4.3', why: 'inherited from main; 3.15.2 was the silent downgrade' },
  },
};

// Strict, stable-version aware comparison. A loose string/numeric compare once
// let `8.20.0-rc.1` pass as >= `8.20.0`, which is false: a prerelease sorts
// BEFORE its release.
const parse = (value) => {
  const match = /^(\d+)\.(\d+)\.(\d+)(?:-([0-9A-Za-z.-]+))?$/.exec(String(value).trim());
  assert.ok(match, `unparseable version: ${value}`);
  return {
    parts: [Number(match[1]), Number(match[2]), Number(match[3])],
    pre: match[4] === undefined ? null : match[4],
  };
};

const cmp = (left, right) => {
  const a = parse(left);
  const b = parse(right);
  for (let i = 0; i < 3; i += 1) {
    if (a.parts[i] !== b.parts[i]) return a.parts[i] - b.parts[i];
  }
  if (a.pre === b.pre) return 0;
  if (a.pre === null) return 1; // a release outranks any prerelease of it
  if (b.pre === null) return -1;
  return a.pre < b.pre ? -1 : 1;
};

const overrides = manifest.overrides || {};

// 1. The declaration must contain every required key.
for (const [name, spec] of Object.entries(REQUIRED)) {
  assert.ok(
    Object.prototype.hasOwnProperty.call(overrides, name),
    `${name} override is missing: ${spec.why}`,
  );
  assert.ok(
    cmp(overrides[name], spec.floor) >= 0,
    `${name} is declared as ${overrides[name]}, below the required floor ${spec.floor}`,
  );
}
for (const [parent, children] of Object.entries(REQUIRED_NESTED)) {
  assert.ok(
    overrides[parent] && typeof overrides[parent] === 'object',
    `${parent} override is missing; its nested pins must be preserved`,
  );
  for (const [name, spec] of Object.entries(children)) {
    assert.ok(
      Object.prototype.hasOwnProperty.call(overrides[parent], name),
      `${parent} -> ${name} override is missing: ${spec.why}`,
    );
    assert.ok(
      cmp(overrides[parent][name], spec.floor) >= 0,
      `${parent} -> ${name} is declared as ${overrides[parent][name]}, below ${spec.floor}`,
    );
  }
}

// 2. Every declared override must also be enforced in the dependency tree.
//    A declaration without resolution is decoupled from what gets installed.
const resolved = (name) => {
  const out = [];
  for (const [entry, meta] of Object.entries(lock.packages || {})) {
    if (entry === `node_modules/${name}` || entry.endsWith(`/node_modules/${name}`)) {
      if (typeof meta.version === 'string') out.push({ entry, version: meta.version });
    }
  }
  return out;
};

const assertResolved = (name, floor) => {
  const copies = resolved(name);
  assert.ok(copies.length > 0, `${name} is required but resolves to nothing in package-lock.json`);
  for (const copy of copies) {
    assert.ok(
      cmp(copy.version, floor) >= 0,
      `${name}@${copy.version} at ${copy.entry} is below the required floor ${floor}`,
    );
  }
};

for (const [name, spec] of Object.entries(REQUIRED)) assertResolved(name, spec.floor);
for (const children of Object.values(REQUIRED_NESTED)) {
  for (const [name, spec] of Object.entries(children)) assertResolved(name, spec.floor);
}

// 3. The audit must stay clean at the SAME threshold main uses: no narrowing
//    flag, and no workflow-level way to neutralise the step while leaving the
//    command text intact. Comments are excluded: they name the rejected flags
//    on purpose so the next reader knows why.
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

// A literal-command check is not the same as an effective-execution check. These
// neutralisers were MEASURED on the known-red base: each left the command text
// byte-identical while `npm audit --package-lock-only` went from exit 1 to exit 0.
// So they are rejected explicitly instead of being trusted to stay correct.
assert.doesNotMatch(
  workflow,
  /^\s*continue-on-error:\s*true\s*$/m,
  'the audit step must not be allowed to fail without failing the job',
);
assert.doesNotMatch(
  workflow,
  /^\s*NPM_CONFIG_OMIT\s*:/m,
  'the environment must not narrow the audited set',
);
assert.doesNotMatch(
  workflow,
  /^\s*NODE_ENV\s*:/m,
  'NODE_ENV=production makes npm audit omit devDependencies and exit 0 on a known-red tree',
);
assert.doesNotMatch(
  workflow,
  /^\s*NPM_CONFIG_AUDIT_LEVEL\s*:/m,
  'the severity threshold must not be moved through the environment',
);
assert.doesNotMatch(
  workflow,
  /^\s*NPM_CONFIG_PRODUCTION\s*:/m,
  'the legacy production flag also omits devDependencies from the audit',
);

// A committed `.npmrc` is the other silent narrowing path: `omit=dev` or
// `production=true` in that file changes what the unchanged command audits.
const npmrcPath = path.join(root, '.npmrc');
assert.ok(
  !fs.existsSync(npmrcPath),
  'a repository .npmrc can narrow the audit (omit=dev / production=true) without changing the command',
);

// No live registry call here: the dedicated workflow owns advisory enforcement,
// and a duplicate network audit turned a tooling check into a flaky gate that
// threw on any nonzero exit before its own assertion could report why.
process.stdout.write('Advisory overrides, inherited pins and the untouched audit gate verified.\n');
