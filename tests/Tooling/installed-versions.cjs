// Verify that what is ACTUALLY INSTALLED matches what the reviewed lockfile
// claims. The offline guard reads package-lock.json, so on its own it proves
// intent, not outcome: a tree can declare qs@6.17.1 and still hold 6.16.1 on
// disk, and the exact audit plus a clean install both exit 0 in that state.
//
// Run this AFTER a clean install, from the tooling job. It stays offline: it
// only reads files that the install already produced.
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..', '..');
const lock = JSON.parse(fs.readFileSync(path.join(root, 'package-lock.json'), 'utf8'));
const manifest = JSON.parse(fs.readFileSync(path.join(root, 'package.json'), 'utf8'));

// Same floors as the offline guard. Duplicated deliberately: this file must not
// import the other one, so deleting one check cannot silently disable the other.
const REQUIRED = {
  ajv: '8.20.0',
  ws: '8.22.0',
  'fast-xml-parser': '5.12.0',
  'isomorphic-git': '1.44.19',
  glob: '14.0.7',
  minimatch: '11.0.10',
  qs: '6.17.1',
  rimraf: '6.1.4',
  'simple-git': '4.0.2',
  'js-yaml': '5.4.3',
};

const parse = (value) => {
  const match = /^(\d+)\.(\d+)\.(\d+)(?:-([0-9A-Za-z.-]+))?$/.exec(String(value).trim());
  assert.ok(match, `unparseable version: ${value}`);
  return { parts: [Number(match[1]), Number(match[2]), Number(match[3])], pre: match[4] ?? null };
};

const cmp = (left, right) => {
  const a = parse(left);
  const b = parse(right);
  for (let i = 0; i < 3; i += 1) if (a.parts[i] !== b.parts[i]) return a.parts[i] - b.parts[i];
  if (a.pre === b.pre) return 0;
  if (a.pre === null) return 1;
  if (b.pre === null) return -1;
  return a.pre < b.pre ? -1 : 1;
};

// Where the lockfile says each package lives, so we read the same path the
// installer was told to populate rather than assuming root hoisting.
const lockPaths = (name) =>
  Object.entries(lock.packages || {})
    .filter(([entry]) => entry === `node_modules/${name}` || entry.endsWith(`/node_modules/${name}`))
    .filter(([, meta]) => typeof meta.version === 'string')
    .map(([entry]) => entry);

let checked = 0;
for (const [name, floor] of Object.entries(REQUIRED)) {
  const entries = lockPaths(name);
  assert.ok(entries.length > 0, `${name} is required but has no versioned lock record`);

  for (const entry of entries) {
    const installedPath = path.join(root, entry, 'package.json');
    // Containment: never read outside the project root through a crafted entry.
    const resolved = path.resolve(installedPath);
    assert.ok(
      resolved.startsWith(path.resolve(root) + path.sep),
      `${name} lock entry ${entry} escapes the project root`,
    );

    // Only the root copy is guaranteed present in a hoisted install; nested
    // copies are checked when the installer actually created them.
    if (!fs.existsSync(resolved)) continue;

    const installed = JSON.parse(fs.readFileSync(resolved, 'utf8'));
    assert.equal(installed.name, name, `${entry} claims to be ${name} but declares ${installed.name}`);

    const lockVersion = lock.packages[entry].version;
    assert.equal(
      installed.version,
      lockVersion,
      `${name} on disk is ${installed.version} but the lockfile declares ${lockVersion}; ` +
        'the audit judged a tree that is not the installed one',
    );
    assert.ok(
      cmp(installed.version, floor) >= 0,
      `${name}@${installed.version} installed at ${entry} is below the required floor ${floor}`,
    );
    checked += 1;
  }
}

assert.ok(checked > 0, 'no installed package could be verified; run this after a clean install');

// The conflict case this exists for: a declared pin that the resolver did not
// actually honour. Assert the root copy exists for each reviewed package, so a
// silently missing install cannot pass by having nothing to compare.
for (const name of Object.keys(REQUIRED)) {
  const rootCopy = path.join(root, 'node_modules', name, 'package.json');
  assert.ok(
    fs.existsSync(rootCopy),
    `${name} is not installed at node_modules/${name}; the reviewed tree is incomplete`,
  );
}

process.stdout.write(`Installed dependency versions verified against the reviewed lockfile (${checked} copies).\n`);
