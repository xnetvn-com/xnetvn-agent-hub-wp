#!/usr/bin/env bash
#
# Report every npm advisory that does not block the build.
#
# The blocking half lives in the workflow: `npm audit --audit-level=critical`
# keeps the full scope and fails on a critical finding anywhere, dev or runtime.
# This half lists everything below that threshold (high, moderate, low) so the
# signal stays visible for maintainers; it never changes the exit status.
#
# Why not `--omit=dev`: package.json declares no runtime dependency, so omitting
# dev would audit an empty set. Measured: a devDependencies-only manifest
# pinning a vulnerable cross-spawn passes `npm audit --omit=dev` with exit 0.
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
  console.log('Advisory report could not be read; the blocking audit above still governs.');
  process.exit(0);
}

const vulnerabilities = report.vulnerabilities || {};
const names = Object.keys(vulnerabilities).sort();

const lines = names.length === 0
  ? ['No advisory below the critical threshold.']
  : [
    `Advisories below the critical threshold: ${names.length} (reported, not blocking).`,
    ...names.map((name) => `- \`${name}\`: ${(vulnerabilities[name] || {}).severity || 'unknown'}`),
  ];

const text = lines.join('\n');
console.log(text);

if (process.env.GITHUB_STEP_SUMMARY) {
  fs.appendFileSync(process.env.GITHUB_STEP_SUMMARY, `${text}\n`);
}
JS
