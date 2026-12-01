// Guard the reviewed npm `overrides` that keep the advisory gate green without
// weakening it. If someone removes an override, this fails with the reason instead
// of leaving a silent regression that only CI would notice weeks later.
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');

const root = path.join(__dirname, '..', '..');
const manifest = JSON.parse(fs.readFileSync(path.join(root, 'package.json'), 'utf8'));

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

const overrides = manifest.overrides || {};
for (const [name, spec] of Object.entries(reviewed)) {
  assert.ok(
    Object.prototype.hasOwnProperty.call(overrides, name),
    `${name} override is missing: ${spec.reason}`,
  );
}

// The installed tree must actually carry the override, not just declare it.
for (const [name, spec] of Object.entries(reviewed)) {
  const file = path.join(root, 'node_modules', name, 'package.json');
  if (!fs.existsSync(file)) continue;
  const installed = JSON.parse(fs.readFileSync(file, 'utf8')).version;
  const cmp = (a, b) => {
    const pa = a.split('.').map(Number);
    const pb = b.split('.').map(Number);
    for (let i = 0; i < 3; i += 1) {
      if ((pa[i] || 0) !== (pb[i] || 0)) return (pa[i] || 0) - (pb[i] || 0);
    }
    return 0;
  };
  assert.ok(cmp(installed, spec.minimum) >= 0, `${name}@${installed} is below the reviewed ${spec.minimum}`);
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

const output = execFileSync('npm', ['audit', '--package-lock-only', '--json'], { cwd: root, encoding: 'utf8' });
const report = JSON.parse(output);
const blocking = Object.entries(report.vulnerabilities || {})
  .filter(([, entry]) => ['high', 'critical'].includes(entry.severity))
  .map(([name]) => name);
assert.deepEqual(blocking, [], `high or critical advisories present: ${blocking.join(', ')}`);

process.stdout.write('Advisory overrides and the untouched audit gate verified.\n');
