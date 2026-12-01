#!/usr/bin/env bash
#
# Report dev-only npm advisories without failing the build.
#
# package.json declares no runtime dependency, and the release ZIP carries no
# node_modules, so a devDependencies advisory cannot reach a user. It must stay
# visible all the same: silencing the signal would hide a real one later.
#
# The blocking half of the gate lives in the workflow and judges only what
# ships (`npm audit --omit=dev`). This half never changes the exit status.
#
# Written in Node because the job guarantees a Node runtime and does not install
# Python.
#
# Usage: bash bin/report-npm-dev-advisories.sh
# Output: a markdown list on stdout, also appended to $GITHUB_STEP_SUMMARY when set.
#
# Copyright (c) 2026 xNetVN Inc.
# License: GPL-2.0-or-later

set -euo pipefail

out="${RUNNER_TEMP:-/tmp}/npm-audit-dev.json"

# `npm audit` exits 1 when it finds something; that is the expected path here.
npm audit --package-lock-only --json > "$out" 2>/dev/null || true

node - "$out" <<'JS'
'use strict';

const fs = require('node:fs');

const path = process.argv[2];
let report;
try {
  report = JSON.parse(fs.readFileSync(path, 'utf8'));
} catch {
  console.log('Dev-only advisory report could not be read; the blocking audit above still passed.');
  process.exit(0);
}

const vulnerabilities = report.vulnerabilities || {};
const names = Object.keys(vulnerabilities).sort();

const lines = names.length === 0
  ? ['No dev-only advisories.']
  : [
    `Dev-only advisories: ${names.length} (non-blocking; devDependencies never ship).`,
    ...names.map((name) => `- \`${name}\`: ${(vulnerabilities[name] || {}).severity || 'unknown'}`),
  ];

const text = lines.join('\n');
console.log(text);

if (process.env.GITHUB_STEP_SUMMARY) {
  fs.appendFileSync(process.env.GITHUB_STEP_SUMMARY, `${text}\n`);
}
JS
