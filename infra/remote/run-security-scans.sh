#!/usr/bin/env bash
# Local security scans of the synced source: Semgrep, Trivy, composer audit and npm audit.
#
# Usage: XNETVN_REVISION=<tested 40-hex commit> bash infra/remote/run-security-scans.sh
# Writes one JSON file per tool to /work/.local/security-scans/. Findings do not fail the
# run; a tool that did not produce its report does. CodeQL runs only as the GitHub check.
set -euo pipefail
[[ "${XNETVN_RTL:-}" == '1' ]] || { printf 'Remote lab required.\n' >&2; exit 2; }
# The versions that .github/workflows/security-scan.yml pins.
semgrep_version='1.179.0'
trivy_version='0.75.0'
# Of trivy_0.75.0_Linux-64bit.tar.gz. Pinned here so that a replaced release asset fails.
trivy_sha256='c6e65abddb348e25f10549df887045629cf28cc72453cd1c63acb717316b3f3f'
revision="${XNETVN_REVISION:-}"
[[ "$revision" =~ ^[0-9a-f]{40}$ ]] || { printf 'Pass XNETVN_REVISION as the tested 40-hex commit.\n' >&2; exit 2; }
[[ ! -L /work/.local/sync-revision && -f /work/.local/sync-revision ]] || { printf 'The synced source revision stamp is unavailable.\n' >&2; exit 2; }
[[ "$(tr -d '[:space:]' < /work/.local/sync-revision)" == "$revision" ]] || { printf 'The tested commit does not match /work/.local/sync-revision.\n' >&2; exit 2; }
cd /work
out='/work/.local/security-scans'
tools='/work/.local/scan-tools'
[[ ! -L "$out" && ! -L "$tools" ]] || { printf 'Scan paths must not be links.\n' >&2; exit 2; }
mkdir -p "$out" "$tools"
rm -f -- "$out/semgrep.json" "$out/trivy.json" "$out/composer-audit.json" "$out/npm-audit.json" "$out/versions.txt"

semgrep="$tools/semgrep-$semgrep_version/bin/semgrep"
if [[ ! -x "$semgrep" ]]; then
  python3 -m venv "$tools/semgrep-$semgrep_version"
  "$tools/semgrep-$semgrep_version/bin/python" -m pip install --quiet --disable-pip-version-check "semgrep==$semgrep_version"
fi
trivy="$tools/trivy-$trivy_version/trivy"
if [[ ! -x "$trivy" ]]; then
  archive="trivy_${trivy_version}_Linux-64bit.tar.gz"
  release="https://github.com/aquasecurity/trivy/releases/download/v$trivy_version"
  mkdir -p "$tools/trivy-$trivy_version"
  (
    cd "$tools/trivy-$trivy_version"
    curl --fail --location --silent --show-error "$release/$archive" --output "$archive"
    printf '%s  %s\n' "$trivy_sha256" "$archive" | sha256sum --check --strict -
    tar -xzf "$archive" trivy
  )
fi
{
  printf 'semgrep %s\n' "$("$semgrep" --version)"
  printf '%s\n' "$("$trivy" --version | head -n 1)"
  composer --version 2>/dev/null | head -n 1
  printf 'npm %s\n' "$(npm --version)"
} > "$out/versions.txt"

# Each report must exist and parse; the tools also exit non-zero when they find something.
report_ok() {
  python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); raise SystemExit(0 if sys.argv[2] in d else 1)' "$1" "$2" 2>/dev/null
}
failed=0
finish() {
  local name=$1 key=$2
  if report_ok "$out/$name.json" "$key"; then
    printf '%s: report written\n' "$name"
  else
    printf '%s: no report\n' "$name" >&2
    failed=1
  fi
}

"$semgrep" scan --config p/php --config p/javascript --metrics=off --disable-version-check \
  --exclude .local --exclude vendor --exclude node_modules --exclude dist --exclude build \
  --json --output "$out/semgrep.json" . || failed=1
finish semgrep results
# A report of a broken run also has the key: require scanned files and no error-level entry.
python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); raise SystemExit(0 if d["paths"]["scanned"] and not [e for e in d["errors"] if e.get("level")=="error"] else 1)' "$out/semgrep.json" 2>/dev/null || {
  printf 'semgrep: the scan was not complete\n' >&2
  failed=1
}
# The plugin has no runtime dependency, so without the development ones Trivy reads no package.
"$trivy" fs --scanners vuln --severity MEDIUM,HIGH,CRITICAL --include-dev-deps --skip-dirs .local --cache-dir "$tools/trivy-cache" \
  --format json --output "$out/trivy.json" . || failed=1
finish trivy Results
composer audit --locked --format=json > "$out/composer-audit.json" || true
finish composer-audit advisories
npm audit --package-lock-only --json > "$out/npm-audit.json" || true
finish npm-audit vulnerabilities
exit "$failed"
