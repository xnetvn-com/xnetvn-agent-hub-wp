#!/usr/bin/env bash
# Build isolated PHP CLI runtimes inside the existing budgeted remote toolbox only.
#
# Usage: build-php-matrix.sh [<major.minor>]
# Reads the pinned versions, official URLs and sha256 values from
# tests/Fixtures/php-matrix.json, downloads each tarball under /work/.local,
# verifies its checksum, builds a CLI binary that can run WordPress and
# WordPress PHPUnit, and asserts the required extensions and PHP version line.
set -euo pipefail
[[ "${XNETVN_RTL:-}" == '1' && -d /work/.local ]] || exit 2
matrix_dir=/work/.local/php-matrix
mkdir -p "$matrix_dir"
[[ ! -L "$matrix_dir" ]] || exit 2
cd /work
manifest=tests/Fixtures/php-matrix.json
[[ -f "$manifest" && ! -L "$manifest" ]] || { printf 'PHP matrix manifest is missing.\n' >&2; exit 2; }
# The built CLI runtimes load this minimal configuration through PHPRC in
# run-integration.sh so notices and deprecations go to stderr and never
# pollute JSON captured from stdout by owned test helpers.
[[ ! -L "$matrix_dir/php.ini" ]] || { printf 'PHP matrix ini path must not be a link.\n' >&2; exit 2; }
printf 'display_errors = stderr\n' > "$matrix_dir/php.ini"
filter="${1:-}"
if [[ -n "$filter" && ! "$filter" =~ ^[0-9]+\.[0-9]+$ ]]; then
  printf 'Usage: build-php-matrix.sh [<major.minor>]\n' >&2
  exit 2
fi

# Dependencies are installed inside this disposable project container, never the host.
DEBIAN_FRONTEND=noninteractive apt-get update > "$matrix_dir/dependencies.log" 2>&1
DEBIAN_FRONTEND=noninteractive apt-get install --yes --no-install-recommends \
  libcurl4-openssl-dev libssl-dev pkg-config libxml2-dev libonig-dev zlib1g-dev \
  libpng-dev libjpeg-dev >> "$matrix_dir/dependencies.log" 2>&1

# PHP 7.4 (and any line that fails against the system OpenSSL 3) is built
# against a private OpenSSL 1.1.1w static library. Official source and checksum
# were read from https://www.openssl.org/source/old/1.1.1/ on 2026-12-27 and
# verified with the official .sha256 file before extraction.
openssl_version='1.1.1w'
openssl_url='https://www.openssl.org/source/old/1.1.1/openssl-1.1.1w.tar.gz'
openssl_sha256='cf3098950cb4d853ad95c0841f1f9c6d3dc102dccfcacd521d93925208b76ac8'
openssl_prefix="$matrix_dir/openssl-$openssl_version"
ensure_openssl_111() {
  if [[ -f "$openssl_prefix/lib/libssl.a" && -f "$openssl_prefix/lib/libcrypto.a" ]]; then
    return 0
  fi
  local tarball="$matrix_dir/openssl-$openssl_version.tar.gz"
  local extract_dir="$matrix_dir/openssl-src-$openssl_version"
  local source_dir="$extract_dir/openssl-$openssl_version"
  curl --fail --location --proto '=https' --tlsv1.2 --max-time 300 "$openssl_url" -o "$tarball"
  printf '%s  %s\n' "$openssl_sha256" "$tarball" | sha256sum --check
  rm -rf -- "$extract_dir" "$openssl_prefix"
  mkdir -p "$extract_dir"
  tar --extract --gzip --file "$tarball" --directory "$extract_dir"
  rm -f -- "$tarball"
  (
    cd "$source_dir"
    ./config --prefix="$openssl_prefix" --openssldir="$openssl_prefix" no-shared no-tests \
      > "$matrix_dir/openssl-configure.log" 2>&1
    make -j1 > "$matrix_dir/openssl-build.log" 2>&1
    make install_sw > "$matrix_dir/openssl-install.log" 2>&1
  )
  [[ -f "$openssl_prefix/lib/libssl.a" && -f "$openssl_prefix/lib/libcrypto.a" ]] || {
    printf 'OpenSSL %s build did not produce static libraries.\n' "$openssl_version" >&2
    return 1
  }
}

entries="$(python3 - "$manifest" <<'PY'
import json
import sys

data = json.load(open(sys.argv[1], encoding='utf-8'))
if not isinstance(data, list) or not data:
    raise SystemExit('invalid php matrix manifest')
for item in data:
    required = ('version', 'line', 'url', 'sha256', 'path')
    if any(not isinstance(item.get(key), str) or not item[key] for key in required):
        raise SystemExit('invalid php matrix entry')
    if not item['url'].startswith('https://www.php.net/distributions/php-'):
        raise SystemExit('unexpected php matrix url')
    if len(item['sha256']) != 64 or any(c not in '0123456789abcdef' for c in item['sha256']):
        raise SystemExit('invalid php matrix sha256')
    if not item['path'].startswith('/work/.local/php-matrix/php-') or not item['path'].endswith('/sapi/cli/php'):
        raise SystemExit('invalid php matrix path')
    print('|'.join((item['line'], item['version'], item['url'], item['sha256'], item['path'])))
PY
)"

assert_runtime() {
  local line="$1" binary="$2"
  if [[ ! -x "$binary" ]]; then
    printf 'Missing PHP binary %s\n' "$binary" >&2
    return 1
  fi
  "$binary" -n -r '
    $required = array("mysqli", "curl", "openssl", "mbstring", "libxml", "dom", "filter", "tokenizer", "pcre", "fileinfo", "gd");
    $missing = array_values(array_filter($required, static fn(string $name): bool => ! extension_loaded($name)));
    if ($missing) {
      fwrite(STDERR, "Missing extensions: " . implode(",", $missing) . PHP_EOL);
      exit(1);
    }
    $line = $argv[1];
    if (0 !== strpos(PHP_VERSION, $line . ".")) {
      fwrite(STDERR, "PHP_VERSION " . PHP_VERSION . " does not match line " . $line . PHP_EOL);
      exit(1);
    }
    echo PHP_VERSION . PHP_EOL;
  ' -- "$line"
}

while IFS='|' read -r line version url sha256 path; do
  [[ -n "$line" ]] || continue
  if [[ -n "$filter" && "$line" != "$filter" ]]; then
    continue
  fi
  source_dir="$matrix_dir/php-$version"
  if [[ -x "$path" ]]; then
    if assert_runtime "$line" "$path"; then
      printf 'PHP %s already built (%s)\n' "$version" "$path"
      continue
    fi
    rm -rf -- "$source_dir"
  fi
  tarball="$matrix_dir/php-$version.tar.xz"
  printf 'Building PHP %s from %s\n' "$version" "$url"
  curl --fail --location --proto '=https' --tlsv1.2 --max-time 300 "$url" -o "$tarball"
  printf '%s  %s\n' "$sha256" "$tarball" | sha256sum --check
  rm -rf -- "$source_dir"
  tar --extract --xz --file "$tarball" --directory "$matrix_dir"
  rm -f -- "$tarball"
  openssl_args=( --with-openssl )
  build_env=( )
  case "$line" in
    7.4|8.1)
      ensure_openssl_111
      openssl_args=( "--with-openssl=$openssl_prefix" )
      build_env=( "PKG_CONFIG_PATH=$openssl_prefix/lib/pkgconfig" "LIBS=-ldl -lpthread" )
      ;;
  esac
  (
    cd "$source_dir"
    env "${build_env[@]}" ./configure --disable-all \
      --enable-cli --disable-cgi --disable-phpdbg \
      --enable-mbstring --with-mysqli=mysqlnd --with-curl "${openssl_args[@]}" \
      --with-libxml --enable-dom --enable-xml --enable-xmlreader --enable-xmlwriter \
      --enable-filter --enable-tokenizer --enable-json --enable-ctype \
      --enable-phar --enable-posix --enable-session --with-zlib \
      --enable-fileinfo --enable-gd --with-jpeg --enable-exif --enable-simplexml \
      > configure.log 2>&1
    make -j1 > build.log 2>&1
  )
  assert_runtime "$line" "$path"
done <<< "$entries"

printf 'PHP matrix build complete.\n'
