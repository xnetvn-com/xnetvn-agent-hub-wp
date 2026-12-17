// Prove the wp-env version guard refuses an unsupported installed manifest without network or installs.
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

function main() {
  const tempRoot = fs.realpathSync(os.tmpdir());
  const directory = fs.mkdtempSync(path.join(tempRoot, 'xnetvn-wp-env-guard-'));
  try {
    const script = path.join(directory, 'bin', 'prepare-wp-env.cjs');
    const manifest = path.join(directory, 'node_modules', '@wordpress', 'env', 'package.json');
    fs.mkdirSync(path.dirname(script), { recursive: true });
    fs.mkdirSync(path.dirname(manifest), { recursive: true });
    fs.copyFileSync(path.join(__dirname, '..', '..', 'bin', 'prepare-wp-env.cjs'), script);
    fs.writeFileSync(manifest, `${JSON.stringify({ name: '@wordpress/env', version: '12.2.0' }, null, 2)}\n`);
    const result = spawnSync(process.execPath, [script], { encoding: 'utf8', timeout: 15000 });
    assert.equal(result.error, undefined, 'wp-env guard refusal could not start Node');
    assert.notEqual(result.status, 0, 'wp-env guard accepted an unsupported manifest version');
    assert.match(result.stderr, /Review wp-env compatibility for the newly installed version\./);
    process.stdout.write('wp-env guard refusal passed.\n');
  } finally {
    fs.rmSync(directory, { recursive: true, force: true });
  }
}

try {
  main();
} catch (error) {
  process.stderr.write(`wp-env guard refusal failed: ${error.message}\n`);
  process.exitCode = 1;
}
