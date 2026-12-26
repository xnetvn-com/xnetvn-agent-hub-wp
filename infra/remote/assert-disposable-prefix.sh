#!/usr/bin/env bash
# Refuse to start a lab runner unless the selected test config carries the
# disposable table prefix approved for its WordPress version.
#
# Usage: bash infra/remote/assert-disposable-prefix.sh --version <6.9|7.1.2|7.2> --config <path>
#
# The caller derives <path> from WP_TESTS_DIR (the variable that actually
# selects the config), never from WP_TESTS_CONFIG_FILE_PATH. The config is
# executable PHP and normally defines credentials, so it is included only
# in a child PHP process whose stdout and stderr are redirected to scratch
# files and measured after the child has fully exited. The child writes its
# verdict and the raw prefix to scratch files, never to a stream. No byte
# derived from the config reaches either stream except a validated prefix:
# at most the read prefix and the expected prefix are printed, on stderr,
# as exactly one line. Exit 0 admits, 3 refuses, 2 is an undecidable or
# unusable input (nothing proceeds as if admitted).
set -u
export LC_ALL=C

usage() {
  printf 'usage: assert-disposable-prefix.sh --version <6.9|7.1.2|7.2> --config <path>\n' >&2
  exit 2
}

version=''
config=''
while [[ $# -gt 0 ]]; do
  case "$1" in
    --version)
      [[ $# -ge 2 && -z "$version" ]] || usage
      version="$2"
      shift 2
      ;;
    --config)
      [[ $# -ge 2 && -z "$config" ]] || usage
      config="$2"
      shift 2
      ;;
    *)
      usage
      ;;
  esac
done
[[ -n "$version" && -n "$config" ]] || usage

case "$version" in
  6.9) expected='integration69_' ;;
  7.1.2) expected='integration71_' ;;
  7.2) expected='integration72_' ;;
  *) usage ;;
esac

if [[ ! -f "$config" || ! -r "$config" ]]; then
  printf 'config not readable: %s\n' "$config" >&2
  exit 2
fi

if ! command -v php >/dev/null 2>&1; then
  printf 'config wrote no verdict\n' >&2
  exit 2
fi

tmpdir="$(mktemp -d)" || { printf 'config wrote no verdict\n' >&2; exit 2; }
chmod 700 "$tmpdir" || { rm -rf -- "$tmpdir"; printf 'config wrote no verdict\n' >&2; exit 2; }
trap 'rm -rf -- "$tmpdir"' EXIT

probe="$tmpdir/probe.php"
cat > "$probe" <<'PHP'
<?php
$config = $argv[1] ?? '';
$state_file = $argv[2] ?? '';
$prefix_file = $argv[3] ?? '';
$table_prefix = null;
include $config;
if (isset($table_prefix) && is_string($table_prefix) && $table_prefix !== '') {
	file_put_contents($prefix_file, $table_prefix);
	file_put_contents($state_file, "present\n");
} else {
	file_put_contents($prefix_file, '');
	file_put_contents($state_file, "absent\n");
}
PHP

state_file="$tmpdir/verdict.state"
prefix_file="$tmpdir/verdict.prefix"
child_out="$tmpdir/child.out"
child_err="$tmpdir/child.err"

# The child exit code is deliberately not the discriminator: stdout size
# and verdict validity, both measured after the child has fully exited,
# decide. Pinning display_errors=stderr makes error output destination
# independent of php.ini; log_errors is off so nothing is logged either.
php -d display_errors=stderr -d log_errors=0 -d html_errors=0 \
  "$probe" "$config" "$state_file" "$prefix_file" \
  >"$child_out" 2>"$child_err" || true

if [[ -s "$child_out" ]]; then
  printf 'config produced output\n' >&2
  exit 2
fi

if [[ ! -f "$state_file" ]]; then
  printf 'config wrote no verdict\n' >&2
  exit 2
fi

state=absent
if printf 'present\n' | cmp -s - "$state_file"; then
  state=present
elif ! printf 'absent\n' | cmp -s - "$state_file"; then
  printf 'config wrote no verdict\n' >&2
  exit 2
fi

if [[ ! -f "$prefix_file" ]]; then
  printf 'config wrote no verdict\n' >&2
  exit 2
fi

prefix_size="$(wc -c < "$prefix_file")"
prefix_size="${prefix_size//[[:space:]]/}"

if [[ "$state" == 'absent' ]]; then
  if [[ "$prefix_size" != '0' ]]; then
    printf 'config wrote no verdict\n' >&2
    exit 2
  fi
  printf 'REFUSED version=%s read=<absent> expected=%s\n' "$version" "$expected" >&2
  exit 3
fi

newline_count="$(wc -l < "$prefix_file")"
newline_count="${newline_count//[[:space:]]/}"
# Command substitution strips trailing newlines and NUL bytes cannot be
# held in a shell variable, so the loaded value is accepted only when its
# byte length equals the file size measured above (and it has no newline).
prefix_read="$(tr -d '\000' < "$prefix_file")"

if [[ "$prefix_size" -lt 1 || "$prefix_size" -gt 64 ]] \
  || [[ "$newline_count" != '0' ]] \
  || [[ "${#prefix_read}" -ne "$prefix_size" ]] \
  || [[ ! "$prefix_read" =~ ^[A-Za-z0-9_]{1,64}$ ]]; then
  printf 'REFUSED version=%s read=<invalid> expected=%s\n' "$version" "$expected" >&2
  exit 3
fi

if [[ "$prefix_read" == "$expected" ]]; then
  printf 'OK version=%s prefix=%s\n' "$version" "$prefix_read" >&2
  exit 0
fi

printf 'REFUSED version=%s read=%s expected=%s\n' "$version" "$prefix_read" "$expected" >&2
exit 3
