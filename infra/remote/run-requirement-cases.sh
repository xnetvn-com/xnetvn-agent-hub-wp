#!/usr/bin/env bash
# Missing-requirement cases on an isolated disposable WordPress 7.2 install.
#
# Usage: run-requirement-cases.sh
#        run-requirement-cases.sh --self-test
# Runs inside the toolbox (XNETVN_RTL=1). Builds the release ZIP once, unpacks
# it into /work/.local/requirement-site with its own reqtest_ database prefix
# and its own core copy, and never switches PHP or removes the adapter on
# /sites/wp69, /sites/wp71 or /sites/wpnetwork.
# Scenarios: php74, php81 (page loads and direct activation refusal),
# adapter-missing, adapter-0.8.0. Keeps only the redacted summary and evidence
# under /work/.local/requirement-cases/ and removes tables, MU-plugins and
# temporary files on exit.
#
# Ownership safety (F1): a stable non-symlink lock is taken before a read-only
# preflight; occupied paths, links, archives, foreign reqtest_ tables and a
# pre-existing ownership ledger are refused without deleting anything. Only
# resources recorded in the durable ledger are removed, and unexpected tables
# are permanently preserved and refuse completion.
set -euo pipefail

F1_PREFIX='reqtest_'
F1_SUFFIXES=(
  options users usermeta posts comments postmeta commentmeta terms
  term_taxonomy term_relationships termmeta links
  xnetvn_agent_hub_wp_keys xnetvn_agent_hub_wp_audit
)

# Paths (normal lab mode defaults; --self-test points them into a sandbox).
f1_root='/work'
f1_local_dir='/work/.local'
f1_results_dir='/work/.local/requirement-cases'
f1_work_dir='/work/.local/requirement-cases-work'
f1_site_dir='/work/.local/requirement-site'
f1_lock_file='/work/.local/requirement-cases.lock'
f1_state_file='/work/.local/requirement-cases.state.json'
f1_dist_dir='/work/dist'
f1_zip_name='xnetvn-agent-hub-wp-1.0.0.zip'
f1_zip_path='/work/dist/xnetvn-agent-hub-wp-1.0.0.zip'
f1_php_manifest='tests/Fixtures/php-matrix.json'

# Runtime state.
f1_cleanup_armed='false'
f1_cleanup_done='false'
f1_cleanup_ok='false'
f1_lock_held='false'
f1_local_dir_created='false'
f1_dist_preexisting='false'
f1_results_preexisting='false'
f1_reconcile_failed='false'
f1_phase_hint=0

f1_lines() {
  local out='' item
  for item in "$@"; do
    out+="$item"$'\n'
  done
  printf '%s' "$out"
}

# Python state helper: read-modify-write the durable ledger atomically.
# Modes: init, record_dir, record_file, set_phase, set_flag, get_list, get_flag,
# get_parent_id, unlink_file, get_dir_id, remove_dir, remove_empty_dir,
# close_state, drop_state.
f1_state_py() {
  local mode="$1" arg1="${2:-}" arg2="${3:-}"
  F1_STATE_FILE="$f1_state_file" F1_STATE_MODE="$mode" F1_STATE_ARG1="$arg1" F1_STATE_ARG2="$arg2" F1_ABSENT_PATHS="${f1_site_dir}:${f1_work_dir}:${f1_zip_path}" \
  python3 - <<'PY'
import json
import os
import stat
import sys
import tempfile

path = os.environ['F1_STATE_FILE']
mode = os.environ['F1_STATE_MODE']
arg1 = os.environ['F1_STATE_ARG1']
arg2 = os.environ['F1_STATE_ARG2']
parent = os.path.dirname(path) or '.'
# Ledgered file names by recorded parent (st_dev, st_ino); remove_dir fills it.
protected_children = {}
# The same names by parent path relative to the removed root.
protected_rel_children = {}


def atomic_write(data):
    if not os.path.isdir(parent) or os.path.islink(parent):
        raise SystemExit('state parent is not a real directory')
    if os.path.islink(path):
        raise SystemExit('state path must not be a symlink')
    fd, tmp = tempfile.mkstemp(prefix='.f1-state-', dir=parent)
    try:
        os.chmod(tmp, 0o600)
        with os.fdopen(fd, 'w', encoding='utf-8') as handle:
            json.dump(data, handle, indent=2, sort_keys=True)
            handle.write('\n')
            handle.flush()
            os.fsync(handle.fileno())
        os.replace(tmp, path)
    except BaseException:
        try:
            os.unlink(tmp)
        except OSError:
            pass
        raise
    with open(path, encoding='utf-8') as handle:
        if json.load(handle) != data:
            raise SystemExit('state read-back mismatch')


def load():
    if os.path.islink(path) or not os.path.isfile(path):
        raise SystemExit('state file is missing or not a regular file')
    with open(path, encoding='utf-8') as handle:
        data = json.load(handle)
    if type(data) is not dict:
        raise SystemExit('state file is not an object')
    return data


def rmtree_at(pfd, name, expected_id):
    if (type(expected_id) not in (list, tuple) or len(expected_id) != 2
            or any(type(part) is not int for part in expected_id)):
        raise SystemExit('invalid directory identity')
    cfd = os.open(name, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW, dir_fd=pfd)
    try:
        fst = os.fstat(cfd)
        if (fst.st_dev, fst.st_ino) != tuple(expected_id):
            print('opened directory identity mismatch', file=sys.stderr)
            raise SystemExit(1)
        # A ledgered name still present here was not removed by the identity-bound
        # unlink, so it is foreign: refuse and keep it. The recorded inode finds
        # a renamed parent; the relative path finds a replaced parent.
        protected_children = globals().get('protected_children', {})
        local_rel = globals().get('protected_rel_children', {})
        rel_dir_stack = globals().setdefault('rel_dir_stack', [''])
        here_rel = rel_dir_stack[-1]
        for entry in os.listdir(cfd):
            if (entry in protected_children.get((fst.st_dev, fst.st_ino), ())
                    or entry in local_rel.get(here_rel, ())):
                print(f'protected ledgered child present: {entry}', file=sys.stderr)
                raise SystemExit(1)
            try:
                est = os.stat(entry, dir_fd=cfd, follow_symlinks=False)
            except FileNotFoundError:
                continue
            if stat.S_ISDIR(est.st_mode):
                child_rel = os.path.join(here_rel, entry) if here_rel else entry
                rel_dir_stack.append(child_rel)
                try:
                    rmtree_at(cfd, entry, [est.st_dev, est.st_ino])
                finally:
                    rel_dir_stack.pop()
            else:
                os.unlink(entry, dir_fd=cfd)
    finally:
        os.close(cfd)
    # The name may have been replaced during the traversal, so it is checked
    # again immediately before the name-based rmdir.
    try:
        nst = os.stat(name, dir_fd=pfd, follow_symlinks=False)
        if not stat.S_ISDIR(nst.st_mode) or (nst.st_dev, nst.st_ino) != tuple(expected_id):
            raise OSError('final directory identity changed before rmdir')
        os.rmdir(name, dir_fd=pfd)
    except FileNotFoundError:
        return
    except OSError as exc:
        print(f'final directory removal failed: {exc}', file=sys.stderr)
        raise SystemExit(1)


def state_parent_identity(data):
    value = data.get('state_parent')
    if (type(value) is not list or len(value) != 2
            or any(type(part) is not int for part in value)):
        raise SystemExit('state parent identity is missing')
    return (value[0], value[1])


def unlink_state_fd(recorded):
    state_name = os.path.basename(path)
    if not state_name or state_name in ('.', '..') or '/' in state_name:
        raise SystemExit('refusing unsafe state path')
    try:
        sfd = os.open(parent, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    except OSError as exc:
        print(f'state parent is unavailable or a symlink: {exc}', file=sys.stderr)
        raise SystemExit(1)
    try:
        st = os.fstat(sfd)
        if (st.st_dev, st.st_ino) != recorded:
            print('state parent directory identity changed', file=sys.stderr)
            raise SystemExit(1)
        try:
            cst = os.stat(state_name, dir_fd=sfd, follow_symlinks=False)
        except FileNotFoundError:
            raise SystemExit(0)
        except OSError as exc:
            print(f'state file stat failed: {exc}', file=sys.stderr)
            raise SystemExit(1)
        if not stat.S_ISREG(cst.st_mode):
            print('state file is not a regular file', file=sys.stderr)
            raise SystemExit(1)
        try:
            os.unlink(state_name, dir_fd=sfd)
        except FileNotFoundError:
            raise SystemExit(0)
        except OSError as exc:
            print(f'state file unlink failed: {exc}', file=sys.stderr)
            raise SystemExit(1)
    finally:
        os.close(sfd)


if mode == 'init':
    if os.path.lexists(path):
        raise SystemExit('ownership state already exists; reconcile it first')
    try:
        pst = os.lstat(parent)
    except OSError:
        raise SystemExit('state parent is not a real directory')
    if not stat.S_ISDIR(pst.st_mode):
        raise SystemExit('state parent is not a real directory')
    atomic_write({
        'owned_dir_identities': {},
        'owned_dirs': [],
        'owned_file_identities': {},
        'owned_file_parents': {},
        'owned_files': [],
        'owned_tables': [],
        'unexplained_f1_tables': [],
        'unexplained_ever_detected': False,
        'stop_mutations': False,
        'creation_phase_reached': 0,
        'state_parent': [pst.st_dev, pst.st_ino],
    })
elif mode == 'record_dir':
    data = load()
    if not arg1:
        raise SystemExit('owned dir path is empty')
    try:
        pst = os.lstat(arg1)
    except OSError:
        raise SystemExit('owned dir is not a real directory')
    if not stat.S_ISDIR(pst.st_mode):
        raise SystemExit('owned dir is not a real directory')
    dirs_map = data.setdefault('owned_dir_identities', {})
    if type(dirs_map) is not dict:
        raise SystemExit('directory ledger is malformed')
    identity = [pst.st_dev, pst.st_ino]
    if arg1 in dirs_map and dirs_map[arg1] != identity:
        raise SystemExit('owned directory identity changed since it was recorded')
    changed = False
    if arg1 not in data['owned_dirs']:
        data['owned_dirs'].append(arg1)
        changed = True
    if arg1 not in dirs_map:
        dirs_map[arg1] = identity
        changed = True
    if changed:
        atomic_write(data)
elif mode == 'record_file':
    data = load()
    if not arg1:
        raise SystemExit('owned file path is empty')
    parent_path = os.path.dirname(arg1)
    if not parent_path:
        raise SystemExit('parent is not a real directory')
    try:
        pst = os.lstat(parent_path)
    except OSError:
        raise SystemExit('parent is not a real directory')
    if not stat.S_ISDIR(pst.st_mode):
        raise SystemExit('parent is not a real directory')
    parents = data.setdefault('owned_file_parents', {})
    if type(parents) is not dict:
        raise SystemExit('parent ledger is malformed')
    try:
        lst = os.lstat(arg1)
    except OSError:
        raise SystemExit('owned file is not a regular file')
    if not stat.S_ISREG(lst.st_mode):
        raise SystemExit('owned file is not a regular file')
    fids = data.setdefault('owned_file_identities', {})
    if type(fids) is not dict:
        raise SystemExit('file identity ledger is malformed')
    changed = False
    if arg1 not in data['owned_files']:
        data['owned_files'].append(arg1)
        changed = True
    identity = [pst.st_dev, pst.st_ino]
    if arg1 in parents and parents[arg1] != identity:
        raise SystemExit('parent directory identity changed since it was recorded')
    if arg1 not in parents:
        parents[arg1] = identity
        changed = True
    fid = [lst.st_dev, lst.st_ino]
    if arg1 in fids and fids[arg1] != fid:
        raise SystemExit('owned file identity changed since it was recorded')
    if arg1 not in fids:
        fids[arg1] = fid
        changed = True
    if changed:
        atomic_write(data)
elif mode == 'get_parent_id':
    data = load()
    parents = data.get('owned_file_parents')
    if type(parents) is not dict:
        raise SystemExit('parent ledger is missing')
    value = parents.get(arg1)
    if (type(value) is not list or len(value) != 2
            or any(type(part) is not int for part in value)):
        raise SystemExit('parent identity is missing')
    print(f'{value[0]}:{value[1]}')
elif mode == 'get_dir_id':
    data = load()
    dirs_map = data.get('owned_dir_identities')
    if type(dirs_map) is not dict:
        raise SystemExit('directory ledger is missing')
    value = dirs_map.get(arg1)
    if (type(value) is not list or len(value) != 2
            or any(type(part) is not int for part in value)):
        raise SystemExit('directory identity is missing')
    print(f'{value[0]}:{value[1]}')
elif mode == 'unlink_file':
    parent_path = os.path.dirname(arg1)
    name = os.path.basename(arg1)
    if not parent_path or not name or name in ('.', '..') or '/' in name:
        raise SystemExit('refusing unsafe owned file path')
    try:
        parts = arg2.split(':', 1)
        if len(parts) != 2:
            raise ValueError('bad parent id')
        recorded = (int(parts[0]), int(parts[1]))
    except (TypeError, ValueError):
        raise SystemExit('invalid recorded parent identity')
    data = load()
    try:
        fd = os.open(parent_path, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    except OSError as exc:
        print(f'parent directory is unavailable or a symlink: {exc}', file=sys.stderr)
        raise SystemExit(1)
    try:
        st = os.fstat(fd)
        if (st.st_dev, st.st_ino) != recorded:
            print('parent directory identity changed', file=sys.stderr)
            raise SystemExit(1)
        try:
            cst = os.stat(name, dir_fd=fd, follow_symlinks=False)
        except FileNotFoundError:
            raise SystemExit(0)
        except OSError as exc:
            print(f'child stat failed: {exc}', file=sys.stderr)
            raise SystemExit(1)
        if not stat.S_ISREG(cst.st_mode):
            print('owned file path is not a regular file', file=sys.stderr)
            raise SystemExit(1)
        fids = data.get('owned_file_identities')
        efid = fids.get(arg1) if type(fids) is dict else None
        if (type(efid) is not list or len(efid) != 2
                or any(type(part) is not int for part in efid)
                or (cst.st_dev, cst.st_ino) != tuple(efid)):
            print('owned file identity changed', file=sys.stderr)
            raise SystemExit(1)
        try:
            os.unlink(name, dir_fd=fd)
        except FileNotFoundError:
            raise SystemExit(0)
        except OSError as exc:
            print(f'unlink failed: {exc}', file=sys.stderr)
            raise SystemExit(1)
    finally:
        os.close(fd)
elif mode == 'remove_dir':
    parent_path = os.path.dirname(arg1)
    name = os.path.basename(arg1)
    if not parent_path or not name or name in ('.', '..') or '/' in name:
        raise SystemExit('refusing unsafe owned directory path')
    try:
        parts = arg2.split(':', 1)
        if len(parts) != 2:
            raise ValueError('bad directory id')
        recorded = (int(parts[0]), int(parts[1]))
    except (TypeError, ValueError):
        raise SystemExit('invalid recorded directory identity')
    # Protect every ledgered file name below its recorded parent inode, so the
    # protection follows a renamed parent, and below its recorded path under this
    # root, so it also covers a replaced parent. A malformed ledger fails closed.
    data = load()
    if type(data.get('owned_files')) is not list or type(data.get('owned_file_parents')) is not dict:
        raise SystemExit('owned file ledger is malformed')
    parents = data['owned_file_parents']
    current = protected_children
    protected_rel_children.clear()
    for item in data['owned_files']:
        if type(item) is not str:
            raise SystemExit('owned file parent identity is missing')
        base = os.path.basename(item)
        parent_dir = os.path.dirname(item)
        if not parent_dir or base in ('', '.', '..') or '/' in base:
            raise SystemExit('owned file parent identity is missing')
        entry_id = parents.get(item)
        if (type(entry_id) is not list or len(entry_id) != 2
                or any(type(part) is not int for part in entry_id)):
            raise SystemExit('owned file parent identity is missing')
        if entry_id[0] < 0 or entry_id[1] < 0:
            raise SystemExit('owned file parent identity is missing')
        current.setdefault((entry_id[0], entry_id[1]), set()).add(base)
        rp = os.path.relpath(os.path.abspath(os.path.dirname(item)), os.path.abspath(arg1))
        if rp != '..' and not rp.startswith('..' + os.sep):
            protected_rel_children.setdefault('' if rp == '.' else rp, set()).add(base)
    try:
        pfd = os.open(parent_path, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    except OSError as exc:
        print(f'parent directory is unavailable or a symlink: {exc}', file=sys.stderr)
        raise SystemExit(1)
    try:
        try:
            cst = os.stat(name, dir_fd=pfd, follow_symlinks=False)
        except FileNotFoundError:
            raise SystemExit(0)
        except OSError as exc:
            print(f'owned directory stat failed: {exc}', file=sys.stderr)
            raise SystemExit(1)
        if not stat.S_ISDIR(cst.st_mode) or (cst.st_dev, cst.st_ino) != recorded:
            print('owned directory identity or type changed', file=sys.stderr)
            raise SystemExit(1)
        try:
            rmtree_at(pfd, name, recorded)
        except OSError as exc:
            print(f'owned directory removal failed: {exc}', file=sys.stderr)
            raise SystemExit(1)
    finally:
        os.close(pfd)
elif mode == 'remove_empty_dir':
    parent_path = os.path.dirname(arg1)
    name = os.path.basename(arg1)
    if not parent_path or not name or name in ('.', '..') or '/' in name:
        raise SystemExit('invalid directory path')
    try:
        parts = arg2.split(':', 1)
        if len(parts) != 2:
            raise ValueError('bad directory id')
        recorded = (int(parts[0]), int(parts[1]))
    except (TypeError, ValueError):
        raise SystemExit('invalid recorded directory identity')
    try:
        pfd = os.open(parent_path, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    except OSError as exc:
        print(f'parent directory is unavailable or a symlink: {exc}', file=sys.stderr)
        raise SystemExit(1)
    try:
        try:
            cst = os.stat(name, dir_fd=pfd, follow_symlinks=False)
        except FileNotFoundError:
            raise SystemExit(0)
        except OSError as exc:
            print(f'owned directory stat failed: {exc}', file=sys.stderr)
            raise SystemExit(1)
        if not stat.S_ISDIR(cst.st_mode) or (cst.st_dev, cst.st_ino) != recorded:
            print('owned directory identity or type changed', file=sys.stderr)
            raise SystemExit(1)
        try:
            os.rmdir(name, dir_fd=pfd)
        except OSError as exc:
            print(f'owned directory removal failed: {exc}', file=sys.stderr)
            raise SystemExit(1)
    finally:
        os.close(pfd)
elif mode == 'set_phase':
    data = load()
    data['creation_phase_reached'] = int(arg1)
    atomic_write(data)
elif mode == 'set_flag':
    data = load()
    if arg1 not in ('unexplained_ever_detected', 'stop_mutations'):
        raise SystemExit('unknown flag')
    data[arg1] = (arg2 == 'true')
    atomic_write(data)
elif mode == 'get_list':
    data = load()
    key = arg1
    if key not in ('owned_dirs', 'owned_files', 'owned_tables', 'unexplained_f1_tables'):
        raise SystemExit('unknown list')
    for item in data[key]:
        print(item)
elif mode == 'get_flag':
    data = load()
    if arg1 not in ('unexplained_ever_detected', 'stop_mutations', 'creation_phase_reached'):
        raise SystemExit('unknown field')
    value = data[arg1]
    if type(value) is bool:
        print('true' if value else 'false')
    else:
        print(str(value))
elif mode == 'close_state':
    data = load()
    recorded = state_parent_identity(data)
    # The targets were checked earlier; check again right before the ledger goes.
    for target in os.environ.get('F1_ABSENT_PATHS', '').split(':'):
        if target and os.path.lexists(target):
            print(f'target reappeared before state close: {target}', file=sys.stderr)
            raise SystemExit(1)
    unlink_state_fd(recorded)
elif mode == 'drop_state':
    if not os.path.exists(path) and not os.path.islink(path):
        raise SystemExit(0)
    data = load()
    unlink_state_fd(state_parent_identity(data))
else:
    raise SystemExit('unknown state mode')
PY
}

f1_state_record_dir() {
  f1_state_py record_dir "$1"
}

f1_state_record_file() {
  f1_state_py record_file "$1"
}

f1_state_set_phase() {
  f1_state_hint="$1"
  f1_state_py set_phase "$1"
}

# Overridable subprocess helpers (self-test replaces them inside a subshell).
f1_mkdir_cmd() {
  mkdir -- "$1"
}

f1_db_count_tables() {
  local system_php
  system_php="$(command -v php || true)"
  [[ -n "$system_php" ]] || return 1
  "$system_php" -r '
    $link = @new mysqli(getenv("WORDPRESS_DB_HOST"), getenv("WORDPRESS_DB_USER"), getenv("RTL_DB_PASSWORD"), getenv("WORDPRESS_DB_NAME"));
    if ($link->connect_errno) { exit(1); }
    $result = $link->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND LEFT(TABLE_NAME, CHAR_LENGTH(\"reqtest_\")) = \"reqtest_\"");
    if (! $result) { $link->close(); exit(1); }
    $row = $result->fetch_row();
    $result->free();
    $link->close();
    if (! $row) { exit(1); }
    echo (string) ((int) $row[0]);
  '
}

f1_db_table_names() {
  local system_php
  system_php="$(command -v php || true)"
  [[ -n "$system_php" ]] || return 1
  "$system_php" -r '
    $link = @new mysqli(getenv("WORDPRESS_DB_HOST"), getenv("WORDPRESS_DB_USER"), getenv("RTL_DB_PASSWORD"), getenv("WORDPRESS_DB_NAME"));
    if ($link->connect_errno) { exit(1); }
    $result = $link->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND LEFT(TABLE_NAME, CHAR_LENGTH(\"reqtest_\")) = \"reqtest_\" ORDER BY TABLE_NAME");
    if (! $result) { $link->close(); exit(1); }
    while ($row = $result->fetch_row()) { echo $row[0], "\n"; }
    $result->free();
    $link->close();
  '
}

f1_db_drop_table() {
  local name="$1" system_php
  system_php="$(command -v php || true)"
  [[ -n "$system_php" ]] || return 1
  F1_DROP_NAME="$name" "$system_php" -r '
    $name = (string) getenv("F1_DROP_NAME");
    if ($name === "" || strncmp($name, "reqtest_", 8) !== 0 || strpbrk($name, "`;\n\r") !== false) { exit(1); }
    $link = @new mysqli(getenv("WORDPRESS_DB_HOST"), getenv("WORDPRESS_DB_USER"), getenv("RTL_DB_PASSWORD"), getenv("WORDPRESS_DB_NAME"));
    if ($link->connect_errno) { exit(1); }
    $escaped = str_replace("`", "``", $name);
    if (! $link->query("DROP TABLE IF EXISTS `" . $escaped . "`")) { $link->close(); exit(1); }
    $link->close();
  '
}

f1_wp_run() {
  local binary="$1"
  shift
  "$binary" /usr/local/bin/wp --allow-root --path="$f1_site_dir" "$@"
}

f1_expected_table_names() {
  local suffix
  for suffix in "${F1_SUFFIXES[@]}"; do
    printf '%s%s\n' "$F1_PREFIX" "$suffix"
  done
}

f1_is_expected_owned_name() {
  local name="$1" expected
  while IFS= read -r expected; do
    if [[ "$name" == "$expected" ]]; then
      return 0
    fi
  done < <(f1_expected_table_names)
  return 1
}

# Verify every existing ancestor/target path component is not a symlink and
# check occupancy of the fixed targets without creating or deleting anything.
f1_preflight() {
  local path
  [[ -d "$f1_root" && ! -L "$f1_root" ]] || { printf 'f1_preflight: root is not a real directory\n' >&2; return 1; }
  for path in "$f1_local_dir" "$f1_results_dir" "$f1_dist_dir" "$(dirname "$f1_work_dir")"; do
    if [[ -L "$path" ]]; then
      printf 'f1_preflight: parent path is a symlink: %s\n' "$path" >&2
      return 1
    fi
    if [[ -e "$path" && ! -d "$path" ]]; then
      printf 'f1_preflight: parent path is not a directory: %s\n' "$path" >&2
      return 1
    fi
  done
  # Any existing ancestor of the target paths must be a real directory.
  for path in "$f1_local_dir" "$f1_results_dir" "$f1_dist_dir"; do
    if [[ -d "$path" && -L "$path" ]]; then
      printf 'f1_preflight: path is a symlink: %s\n' "$path" >&2
      return 1
    fi
  done
  # Target resources must be absent (dangling links are occupied too).
  for path in "$f1_site_dir" "$f1_work_dir" "$f1_zip_path" "$f1_state_file"; do
    if [[ -e "$path" || -L "$path" ]]; then
      printf 'f1_preflight: target is already occupied: %s\n' "$path" >&2
      return 1
    fi
  done
  local count
  if ! count="$(f1_db_count_tables)"; then
    printf 'f1_preflight: reqtest_ table count query failed\n' >&2
    return 1
  fi
  if [[ ! "$count" =~ ^[0-9]+$ ]]; then
    printf 'f1_preflight: reqtest_ table count is malformed\n' >&2
    return 1
  fi
  if [[ "$count" != '0' ]]; then
    printf 'f1_preflight: reqtest_ tables already exist (%s)\n' "$count" >&2
    return 1
  fi
  # Remember whether output/dist directories already existed (never own them
  # unless this run creates them).
  if [[ -d "$f1_dist_dir" ]]; then
    f1_dist_preexisting='true'
  else
    f1_dist_preexisting='false'
  fi
  if [[ -d "$f1_results_dir" ]]; then
    f1_results_preexisting='true'
  else
    f1_results_preexisting='false'
  fi
  return 0
}

f1_acquire_lock() {
  local lock_parent
  lock_parent="$(dirname "$f1_lock_file")"
  if [[ ! -d "$lock_parent" || -L "$lock_parent" ]]; then
    printf 'f1_acquire_lock: lock parent is not a real directory\n' >&2
    return 1
  fi
  if [[ -L "$f1_lock_file" ]]; then
    printf 'f1_acquire_lock: lock path is a symlink\n' >&2
    return 1
  fi
  local existed='false'
  if [[ -e "$f1_lock_file" ]]; then
    existed='true'
    if [[ ! -f "$f1_lock_file" ]]; then
      printf 'f1_acquire_lock: lock path is not a regular file\n' >&2
      return 1
    fi
  fi
  ( set -o noclobber; : > "$f1_lock_file" ) 2>/dev/null || true
  if [[ ! -f "$f1_lock_file" || -L "$f1_lock_file" ]]; then
    printf 'f1_acquire_lock: lock file could not be created safely\n' >&2
    return 1
  fi
  if [[ "$existed" == 'false' ]]; then
    chmod 0600 "$f1_lock_file" 2>/dev/null || true
  fi
  exec 9<> "$f1_lock_file"
  if ! flock -n 9; then
    exec 9>&-
    printf 'Another requirement-cases run holds the lock.\n' >&2
    return 3
  fi
  f1_lock_held='true'
  return 0
}

# Adopt or permanently classify newly observed reqtest_ tables, atomic state.
f1_reconcile_tables() {
  local phase="$1"
  local current=''
  if ! current="$(f1_db_table_names)"; then
    f1_reconcile_failed='true'
    printf 'f1_reconcile_tables: table list query failed; nothing may be dropped\n' >&2
    return 1
  fi
  F1_STATE_FILE="$f1_state_file" F1_CURRENT_NAMES="$current" F1_PHASE="$phase" \
  python3 - <<'PY'
import json
import os
import tempfile

path = os.environ['F1_STATE_FILE']
phase = int(os.environ['F1_PHASE'])
prefix = 'reqtest_'
core = ['options', 'users', 'usermeta', 'posts', 'comments', 'postmeta', 'commentmeta',
        'terms', 'term_taxonomy', 'term_relationships', 'termmeta', 'links']
plugin = ['xnetvn_agent_hub_wp_keys', 'xnetvn_agent_hub_wp_audit']
suffixes = core + plugin
expected = {prefix + suffix for suffix in suffixes}
if os.path.islink(path) or not os.path.isfile(path):
    raise SystemExit('state file is missing or a symlink')
with open(path, encoding='utf-8') as handle:
    state = json.load(handle)
owned = list(state.get('owned_tables', []))
unexplained = list(state.get('unexplained_f1_tables', []))
current = [line for line in os.environ.get('F1_CURRENT_NAMES', '').splitlines() if line]
new = sorted({name for name in current if name not in owned and name not in unexplained})
added_unexplained = []
changed = False
for name in new:
    suffix = name[len(prefix):] if name.startswith(prefix) else ''
    allowed = name in expected and (
        (suffix in core and phase >= 1) or (suffix in plugin and phase >= 2)
    )
    if allowed:
        if name not in owned:
            owned.append(name)
            changed = True
    else:
        if name not in unexplained:
            unexplained.append(name)
            changed = True
        added_unexplained.append(name)
if added_unexplained:
    state['unexplained_ever_detected'] = True
    state['stop_mutations'] = True
    changed = True
state['owned_tables'] = sorted(set(owned))
state['unexplained_f1_tables'] = sorted(set(unexplained))
parent = os.path.dirname(path) or '.'
if not os.path.isdir(parent) or os.path.islink(parent):
    raise SystemExit('state parent is not a real directory')
if changed:
    fd, tmp = tempfile.mkstemp(prefix='.f1-state-', dir=parent)
    try:
        os.chmod(tmp, 0o600)
        with os.fdopen(fd, 'w', encoding='utf-8') as handle:
            json.dump(state, handle, indent=2, sort_keys=True)
            handle.write('\n')
            handle.flush()
            os.fsync(handle.fileno())
        os.replace(tmp, path)
    except BaseException:
        try:
            os.unlink(tmp)
        except OSError:
            pass
        raise
print(f"owned={len(state['owned_tables'])} unexplained={len(state['unexplained_f1_tables'])} stop={'true' if state['stop_mutations'] else 'false'}")
PY
}

f1_check_stop() {
  local stop
  stop="$(f1_state_py get_flag stop_mutations)"
  if [[ "$stop" == 'true' ]]; then
    return 1
  fi
  return 0
}

f1_cleanup_run() {
  if [[ "${f1_lock_held:-false}" != 'true' ]]; then
    printf 'f1_cleanup_run: refusing cleanup without held lock\n' >&2
    return 1
  fi
  if [[ "${f1_cleanup_done:-false}" == 'true' ]]; then
    [[ "${f1_cleanup_ok:-false}" == 'true' ]]
    return $?
  fi
  local failed=0 drop_failed=0 verify_failed=0 reconcile_failed=0
  local phase='0'
  if [[ -f "$f1_state_file" && ! -L "$f1_state_file" ]]; then
    phase="$(f1_state_py get_flag creation_phase_reached 2>/dev/null || printf '0')"
  else
    printf 'f1_cleanup_run: ownership state is missing\n' >&2
    failed=1
  fi
  if [[ "$failed" -eq 0 ]]; then
    if ! f1_reconcile_tables "$phase"; then
      reconcile_failed=1
    fi
  fi
  # Ledger lists are read by command substitution so that a failed read refuses
  # cleanup instead of looking like an empty list. The loops use here-strings
  # to stay in this shell and keep their failure flags.
  local ot_out='' of_out='' od_out='' files_enumerated='true'
  if [[ "$reconcile_failed" -eq 0 ]]; then
    local table
    if ! ot_out="$(f1_state_py get_list owned_tables 2>/dev/null)"; then
      printf 'f1_cleanup_run: refusing cleanup because owned_tables enumeration failed\n' >&2
      drop_failed=1
    else
      while IFS= read -r table; do
        [[ -n "$table" ]] || continue
        if ! f1_is_expected_owned_name "$table"; then
          printf 'f1_cleanup_run: refusing to drop unowned ledger table %s\n' "$table" >&2
          drop_failed=1
          continue
        fi
        if ! f1_db_drop_table "$table"; then
          drop_failed=1
        fi
      done <<< "$ot_out"
    fi
  else
    verify_failed=1
  fi
  # Remove owned files first. Each unlink is bound to the parent directory
  # identity recorded with the ledger and executed through an O_NOFOLLOW
  # directory file descriptor, so a parent symlink swap or rename-and-replace
  # is refused before any foreign file can be touched.
  local file pid refused_files='' rf
  if ! of_out="$(f1_state_py get_list owned_files 2>/dev/null)"; then
    printf 'f1_cleanup_run: refusing cleanup because owned_files enumeration failed\n' >&2
    verify_failed=1
    files_enumerated='false'
  else
    while IFS= read -r file; do
      [[ -n "$file" ]] || continue
      pid="$(f1_state_py get_parent_id "$file" 2>/dev/null || true)"
      if [[ -z "$pid" ]] || ! f1_state_py unlink_file "$file" "$pid"; then
        printf 'f1_cleanup_run: refusing unsafe owned file removal: %s\n' "$file" >&2
        verify_failed=1
        refused_files+="$file"$'\n'
      fi
    done <<< "$of_out"
  fi
  # Remove owned directories (real directories only, never symlinks). Each
  # non-dist removal is bound to the directory (st_dev, st_ino) recorded with
  # the ledger and executed through directory file descriptors, so a replaced
  # directory is refused before any foreign entry can be removed. A directory
  # containing a file whose removal was refused is skipped so the refused leaf
  # cannot be deleted recursively. The owned dist directory is never removed
  # recursively: after the owned ZIP is unlinked it may only be removed when
  # empty and still matches its recorded identity, so late foreign entries
  # from another writer survive and fail cleanup. When the owned files could
  # not be enumerated, no directory is removed at all: the refused files are
  # unknown, so recursion could delete a ledgered file unchecked.
  local dist_owned='false' dir did dpath skip_dir
  if [[ "$files_enumerated" != 'true' ]]; then
    printf 'f1_cleanup_run: refusing owned directory removal without the owned_files list\n' >&2
    verify_failed=1
  elif ! od_out="$(f1_state_py get_list owned_dirs 2>/dev/null)"; then
    printf 'f1_cleanup_run: refusing cleanup because owned_dirs enumeration failed\n' >&2
    verify_failed=1
  else
    while IFS= read -r dir; do
      [[ -n "$dir" ]] || continue
      if [[ "$dir" == "$f1_dist_dir" ]]; then
        dist_owned='true'
        continue
      fi
      if [[ -L "$dir" ]]; then
        printf 'f1_cleanup_run: owned directory path became a symlink: %s\n' "$dir" >&2
        verify_failed=1
        continue
      fi
      dpath="${dir%/}"
      skip_dir='false'
      if [[ -n "$refused_files" ]]; then
        while IFS= read -r rf; do
          [[ -n "$rf" ]] || continue
          case "$rf" in
            "$dpath"/*) skip_dir='true'; break ;;
          esac
        done <<< "$refused_files"
      fi
      if [[ "$skip_dir" == 'true' ]]; then
        printf 'f1_cleanup_run: refusing recursive removal of dir containing refused file: %s\n' "$dir" >&2
        verify_failed=1
        continue
      fi
      did="$(f1_state_py get_dir_id "$dir" 2>/dev/null || true)"
      if [[ -z "$did" ]] || ! f1_state_py remove_dir "$dir" "$did"; then
        printf 'f1_cleanup_run: refusing unsafe owned directory removal: %s\n' "$dir" >&2
        verify_failed=1
      fi
    done <<< "$od_out"
  fi
  if [[ "$dist_owned" == 'true' ]]; then
    did="$(f1_state_py get_dir_id "$f1_dist_dir" 2>/dev/null || true)"
    if [[ -z "$did" ]] || ! f1_state_py remove_empty_dir "$f1_dist_dir" "$did"; then
      printf 'f1_cleanup_run: refusing unsafe owned dist removal: %s\n' "$f1_dist_dir" >&2
      verify_failed=1
    fi
  fi
  # Post-cleanup verification: exact zero tables and absent targets.
  local remaining=''
  if ! remaining="$(f1_db_count_tables)"; then
    verify_failed=1
  elif [[ ! "$remaining" =~ ^[0-9]+$ || "$remaining" != '0' ]]; then
    verify_failed=1
  fi
  for path in "$f1_site_dir" "$f1_work_dir" "$f1_zip_path"; do
    if [[ -e "$path" || -L "$path" ]]; then
      verify_failed=1
    fi
  done
  local unexplained_ever='false' unexplained_list=''
  if [[ -f "$f1_state_file" && ! -L "$f1_state_file" ]]; then
    unexplained_ever="$(f1_state_py get_flag unexplained_ever_detected 2>/dev/null || printf 'true')"
    unexplained_list="$(f1_state_py get_list unexplained_f1_tables 2>/dev/null || printf 'unknown')"
    if [[ -n "$unexplained_list" ]]; then
      verify_failed=1
      printf 'f1_cleanup_run: unexplained tables preserved for reconciliation:\n%s\n' "$unexplained_list" >&2
    fi
  else
    verify_failed=1
  fi
  local ok='true'
  if [[ "$failed" -ne 0 || "$drop_failed" -ne 0 || "$verify_failed" -ne 0 || "$reconcile_failed" -ne 0 || "$unexplained_ever" != 'false' || -n "$unexplained_list" ]]; then
    ok='false'
  fi
  f1_cleanup_ok="$ok"
  f1_cleanup_done='true'
  if [[ "$ok" == 'true' ]]; then
    if [[ -f "$f1_state_file" && ! -L "$f1_state_file" ]]; then
      if ! f1_state_py close_state; then
        printf 'f1_cleanup_run: could not close ownership state safely\n' >&2
        f1_cleanup_ok='false'
        failed=1
      fi
    fi
  fi
  # Remove a local directory this run created, only when empty.
  if [[ "$f1_local_dir_created" == 'true' && -d "$f1_local_dir" && ! -L "$f1_local_dir" ]]; then
    rmdir -- "$f1_local_dir" 2>/dev/null || true
  fi
  if [[ "$f1_cleanup_ok" == 'true' ]]; then
    return 0
  fi
  return 1
}

f1_on_exit() {
  local status=$?
  trap - EXIT INT TERM
  set +e
  if [[ "${f1_cleanup_armed:-false}" == 'true' && "${f1_cleanup_done:-false}" != 'true' ]]; then
    if ! f1_cleanup_run; then
      status=2
    fi
  fi
  if [[ "${f1_lock_held:-false}" == 'true' ]]; then
    exec 9>&-
    f1_lock_held='false'
  fi
  exit "$status"
}

f1_create_owned_dir() {
  local path="$1" kind="$2"
  if [[ -e "$path" || -L "$path" ]]; then
    printf 'f1_create_owned_dir: target occupied: %s\n' "$path" >&2
    return 1
  fi
  if ! f1_mkdir_cmd "$path"; then
    printf 'f1_create_owned_dir: creation denied: %s\n' "$path" >&2
    return 1
  fi
  if [[ ! -d "$path" || -L "$path" ]]; then
    printf 'f1_create_owned_dir: path is not a real directory after creation: %s\n' "$path" >&2
    return 1
  fi
  if ! f1_state_record_dir "$path"; then
    printf 'f1_create_owned_dir: could not record owned directory: %s\n' "$path" >&2
    return 1
  fi
  return 0
}

f1_scan_fatals() {
  local file="$1" count=0
  if [[ -f "$file" ]]; then
    count="$(grep -cE 'Fatal error|Parse error|Uncaught ' "$file" 2>/dev/null || true)"
    count="${count//[[:space:]]/}"
    [[ -n "$count" ]] || count=0
  fi
  printf '%s' "$count"
}

f1_revision() {
  local revision="${XNETVN_REVISION:-}"
  if [[ ! "$revision" =~ ^[0-9a-f]{40}$ ]]; then
    if [[ -f "$f1_parent_local_dir/sync-revision" && ! -L "$f1_parent_local_dir/sync-revision" ]]; then
      local sync_stamp
      sync_stamp="$(tr -d '[:space:]' < "$f1_parent_local_dir/sync-revision" 2>/dev/null || true)"
      if [[ "$sync_stamp" =~ ^[0-9a-f]{40}$ ]]; then
        revision="$sync_stamp"
      fi
    fi
  fi
  if [[ ! "$revision" =~ ^[0-9a-f]{40}$ ]]; then
    if git -C "$f1_root" rev-parse HEAD >/dev/null 2>&1; then
      revision="$(git -C "$f1_root" rev-parse HEAD)"
    else
      revision='unavailable'
    fi
  fi
  printf '%s' "$revision"
}

f1_php_binary() {
  python3 - "$f1_php_manifest" "$1" <<'PY'
import json
import sys
data = json.load(open(sys.argv[1], encoding='utf-8'))
for item in data:
    if item['line'] == sys.argv[2]:
        print(item['version'])
        print(item['path'])
        raise SystemExit(0)
raise SystemExit(1)
PY
}

f1_ensure_php() {
  local line="$1" binary
  binary="$(f1_php_binary "$line" | sed -n '2p')"
  [[ -n "$binary" ]] || { printf 'PHP %s is missing from the manifest.\n' "$line" >&2; return 1; }
  if [[ ! -x "$binary" ]]; then
    bash infra/remote/build-php-matrix.sh "$line" || return 1
  fi
  [[ -x "$binary" ]] || { printf 'PHP %s binary is unavailable.\n' "$line" >&2; return 1; }
  printf '%s' "$binary"
}

f1_write_summary() {
  local scenarios_payload="$1" fatals="$2" http_5xx="$3" refused74="$4" refused81="$5" cleanup_ok="$6" revision="$7"
  local output_dir="$f1_results_dir"
  if [[ ! -d "$output_dir" ]]; then
    if [[ -L "$output_dir" ]]; then
      printf 'Requirement results path must not be a link.\n' >&2
      return 1
    fi
    mkdir -- "$output_dir" || return 1
  fi
  if [[ -L "$output_dir" || ! -d "$output_dir" ]]; then
    printf 'Requirement results path is not a real directory.\n' >&2
    return 1
  fi
  XNETVN_REQ_SCENARIOS="$scenarios_payload" XNETVN_REQ_FATALS="$fatals" XNETVN_REQ_5XX="$http_5xx" \
  XNETVN_REQ_REFUSED74="$refused74" XNETVN_REQ_REFUSED81="$refused81" \
  XNETVN_REQ_CLEANUP="$cleanup_ok" XNETVN_REQ_REVISION="$revision" \
  python3 - "$output_dir/summary.json" <<'PY'
import datetime
import json
import os
import sys
import tempfile

path = sys.argv[1]
scenarios = []
for line in os.environ.get('XNETVN_REQ_SCENARIOS', '').splitlines():
    row = line.strip()
    if row:
        scenarios.append(json.loads(row))
summary = {
    'tested_commit': os.environ['XNETVN_REQ_REVISION'],
    'wordpress': '7.2',
    'adapter': '0.7.4',
    'scenarios': scenarios,
    'fatals': int(os.environ['XNETVN_REQ_FATALS']),
    'http_5xx': int(os.environ['XNETVN_REQ_5XX']),
    'direct_activation_refused_php74': os.environ['XNETVN_REQ_REFUSED74'] == 'true',
    'direct_activation_refused_php81': os.environ['XNETVN_REQ_REFUSED81'] == 'true',
    'cleanup_ok': os.environ['XNETVN_REQ_CLEANUP'] == 'true',
    'generated_at': datetime.datetime.now(datetime.timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ'),
}
parent = os.path.dirname(path) or '.'
fd, tmp = tempfile.mkstemp(prefix='.summary-', dir=parent)
with os.fdopen(fd, 'w', encoding='utf-8') as handle:
    json.dump(summary, handle, indent=2, sort_keys=True)
    handle.write('\n')
    handle.flush()
    os.fsync(handle.fileno())
os.replace(tmp, path)
PY
}

f1_run_main() {
  f1_parent_local_dir="$f1_local_dir"
  f1_local_dir_created='false'
  trap f1_on_exit EXIT
  trap 'exit 130' INT
  trap 'exit 143' TERM

  # Ensure the lock parent exists (record if this run creates it).
  if [[ ! -d "$f1_local_dir" ]]; then
    if [[ -L "$f1_local_dir" ]]; then
      printf 'Requirement local directory path must not be a link.\n' >&2
      exit 3
    fi
    if [[ ! -d "$f1_root" || -L "$f1_root" ]]; then
      printf 'Requirement root directory is unavailable.\n' >&2
      exit 3
    fi
    mkdir -m 0700 -- "$f1_local_dir" || exit 3
    f1_local_dir_created='true'
  fi
  if [[ -L "$f1_local_dir" || ! -d "$f1_local_dir" ]]; then
    printf 'Requirement local directory is not a real directory.\n' >&2
    exit 3
  fi

  if ! f1_acquire_lock; then
    exit 3
  fi
  # Read-only preflight after lock acquisition, while lock stays held.
  if ! f1_preflight; then
    exit 3
  fi
  # Arm cleanup only after lock and preflight; write the initial ledger.
  f1_cleanup_armed='true'
  if ! f1_state_py init; then
    printf 'Ownership state could not be initialised.\n' >&2
    exit 3
  fi

  local revision php74_bin php81_bin system_php
  revision="$(f1_revision)"
  php74_bin="$(f1_ensure_php 7.4)" || exit 2
  php81_bin="$(f1_ensure_php 8.1)" || exit 2
  system_php="$(command -v php || true)"
  [[ -n "$system_php" ]] || { printf 'The toolbox PHP binary is unavailable.\n' >&2; exit 2; }
  export XDEBUG_MODE=off

  local scenario_records="$f1_work_dir/scenarios.jsonl"
  local fatals=0 http_5xx=0 server_pid=''
  local direct_activation_refused_php74='false' direct_activation_refused_php81='false'

  mkdir -- "$f1_work_dir" || { printf 'Could not create the work directory.\n' >&2; exit 2; }
  f1_state_record_dir "$f1_work_dir"
  if [[ "$f1_dist_preexisting" == 'false' ]]; then
    f1_create_owned_dir "$f1_dist_dir" dist || exit 2
  fi
  f1_create_owned_dir "$f1_site_dir" site || exit 2
  : > "$scenario_records"
  f1_state_record_file "$scenario_records"

  # Recheck archive absence immediately before the builder; the builder removes
  # its target first, so any unexpected occupation is refused.
  if [[ -e "$f1_zip_path" || -L "$f1_zip_path" ]]; then
    printf 'Release archive path is occupied before build.\n' >&2
    exit 2
  fi
  if ! bash bin/build-zip.sh > "$f1_work_dir/build-zip.log" 2>&1; then
    printf 'Release ZIP build failed.\n' >&2
    tail -20 "$f1_work_dir/build-zip.log" >&2 || true
    exit 1
  fi
  if [[ ! -f "$f1_zip_path" || -L "$f1_zip_path" ]]; then
    printf 'Release ZIP artifact is missing or not a regular file.\n' >&2
    exit 1
  fi
  f1_state_record_file "$f1_zip_path"
  local zip_sha256
  zip_sha256="$(sha256sum "$f1_zip_path" | awk '{print $1}')"
  export XNETVN_ZIP_SHA256="$zip_sha256"

  # Isolated site with its own core copy and isolated database prefix.
  rsync -a --exclude 'wp-content/plugins/mcp-adapter' /opt/wp-core/7.2/ "$f1_site_dir/" || exit 1
  cp -a /sites/wp71/wp-content/plugins/mcp-adapter "$f1_site_dir/wp-content/plugins/mcp-adapter" || exit 1
  unzip -q "$f1_zip_path" -d "$f1_site_dir/wp-content/plugins/" || exit 1
  cat > "$f1_site_dir/wp-config.php" <<'PHP'
<?php
define( 'DB_NAME', getenv( 'WORDPRESS_DB_NAME' ) );
define( 'DB_USER', getenv( 'WORDPRESS_DB_USER' ) );
define( 'DB_PASSWORD', getenv( 'WORDPRESS_DB_PASSWORD' ) );
define( 'DB_HOST', getenv( 'WORDPRESS_DB_HOST' ) );
define( 'DB_CHARSET', 'utf8' );
define( 'DB_COLLATE', '' );
$table_prefix = 'reqtest_';
define( 'AUTH_KEY', 'requirement-case-test-key-auth' );
define( 'SECURE_AUTH_KEY', 'requirement-case-test-key-secure-auth' );
define( 'LOGGED_IN_KEY', 'requirement-case-test-key-logged-in' );
define( 'NONCE_KEY', 'requirement-case-test-key-nonce' );
define( 'AUTH_SALT', 'requirement-case-test-salt-auth' );
define( 'SECURE_AUTH_SALT', 'requirement-case-test-salt-secure-auth' );
define( 'LOGGED_IN_SALT', 'requirement-case-test-salt-logged-in' );
define( 'NONCE_SALT', 'requirement-case-test-salt-nonce' );
define( 'WP_DEBUG', false );
define( 'WP_DEBUG_DISPLAY', false );
define( 'WP_DEBUG_LOG', false );
define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'WP_HOME', 'http://127.0.0.1:18073' );
define( 'WP_SITEURL', 'http://127.0.0.1:18073' );
define( 'WP_AUTO_UPDATE_CORE', false );
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
require_once ABSPATH . 'wp-settings.php';
PHP

  local base_url='http://127.0.0.1:18073' port='18073'
  f1_wp_run_site() {
    f1_wp_run "$system_php" "$@"
  }

  f1_check_stop || { printf 'Unexplained table detected; stopping further mutations.\n' >&2; exit 4; }
  f1_state_set_phase 1
  local install_exit=0
  set +e
  f1_wp_run_site core install --url="$base_url" --title='Agent Hub requirement cases' \
    --admin_user=reqadmin --admin_password="$(openssl rand -hex 16)" \
    --admin_email=reqadmin@example.test --skip-email > "$f1_work_dir/core-install.log" 2>&1
  install_exit=$?
  set -e
  if ! f1_reconcile_tables 1; then
    printf 'Table reconciliation failed after core install.\n' >&2
    exit 4
  fi
  if [[ "$install_exit" -ne 0 ]]; then
    printf 'Isolated WordPress install failed.\n' >&2
    tail -20 "$f1_work_dir/core-install.log" >&2 || true
    exit 1
  fi
  f1_check_stop || { printf 'Unexplained table detected after core install.\n' >&2; exit 4; }

  f1_state_set_phase 2
  local activate_exit=0
  set +e
  f1_wp_run_site plugin activate mcp-adapter xnetvn-agent-hub-wp > "$f1_work_dir/activate.log" 2>&1
  activate_exit=$?
  set -e
  if ! f1_reconcile_tables 2; then
    printf 'Table reconciliation failed after plugin activation.\n' >&2
    exit 4
  fi
  if [[ "$activate_exit" -ne 0 ]]; then
    printf 'Isolated plugin activation under PHP 8.2 failed.\n' >&2
    tail -20 "$f1_work_dir/activate.log" >&2 || true
    exit 1
  fi
  f1_check_stop || { printf 'Unexplained table detected after plugin activation.\n' >&2; exit 4; }

  cat > "$f1_work_dir/notice-probe.php" <<'PHP'
<?php
$admin = get_user_by( 'login', 'reqadmin' );
if ( ! $admin ) {
	echo wp_json_encode( array( 'error' => 'missing admin' ) );
	return;
}
wp_set_current_user( $admin->ID );
do_action( 'admin_init' );
ob_start();
do_action( 'admin_notices' );
$html = ob_get_clean();
$count = preg_match_all( '/<div class="notice notice-error"><p>/', $html );
preg_match_all( '/<div class="notice notice-error"><p>(.*?)<\/p><\/div>/s', $html, $matches );
$messages = array_map(
	static function ( $value ) {
		return html_entity_decode( wp_strip_all_tags( $value ), ENT_QUOTES, 'UTF-8' );
	},
	$matches[1]
);
echo wp_json_encode(
	array(
		'php'      => PHP_VERSION,
		'count'    => (int) $count,
		'messages' => array_values( $messages ),
	)
);
PHP
  f1_state_record_file "$f1_work_dir/notice-probe.php"

  f1_run_scenario_load() {
    local name="$1" binary="$2" label="$3"
    f1_check_stop || return 4
    local stdout_file="$f1_work_dir/$label.notice.out"
    local stderr_file="$f1_work_dir/$label.notice.err"
    local server_log="$f1_work_dir/$label.server.log"
    local exit_code=0
    set +e
    "$binary" /usr/local/bin/wp --allow-root --path="$f1_site_dir" eval-file "$f1_work_dir/notice-probe.php" \
      > "$stdout_file" 2> "$stderr_file"
    exit_code=$?
    set -e
    local notice_json='{}'
    if [[ -s "$stdout_file" ]]; then
      notice_json="$(python3 - "$stdout_file" <<'PY'
import json
import sys
last = None
with open(sys.argv[1], encoding='utf-8', errors='replace') as handle:
    for line in handle:
        line = line.strip()
        if line.startswith('{'):
            try:
                last = json.loads(line)
            except ValueError:
                pass
print(json.dumps(last if isinstance(last, dict) else {}))
PY
)"
    fi
    local notice_count notice_messages php_seen
    notice_count="$(python3 -c 'import json,sys; print(int(json.loads(sys.argv[1]).get("count",0)))' "$notice_json")"
    notice_messages="$(python3 -c 'import json,sys; print(json.dumps(json.loads(sys.argv[1]).get("messages",[])))' "$notice_json")"
    php_seen="$(python3 -c 'import json,sys; print(json.loads(sys.argv[1]).get("php",""))' "$notice_json")"

    local front_code admin_code
    "$binary" -d display_errors=0 -d log_errors=1 -d error_log="$f1_work_dir/$label.php-error.log" \
      -S "127.0.0.1:$port" -t "$f1_site_dir" > "$server_log" 2>&1 &
    server_pid=$!
    local ready=0
    for _attempt in $(seq 1 30); do
      if curl --silent --noproxy '*' --max-time 2 --output /dev/null "http://127.0.0.1:$port/wp-login.php"; then
        ready=1
        break
      fi
      sleep 0.2
    done
    front_code="$(curl --silent --noproxy '*' --connect-timeout 3 --max-time 15 --output /dev/null --write-out '%{http_code}' "$base_url/" || true)"
    admin_code="$(curl --silent --noproxy '*' --connect-timeout 3 --max-time 15 --output /dev/null --write-out '%{http_code}' "$base_url/wp-admin/" || true)"
    kill "$server_pid" 2>/dev/null || true
    wait "$server_pid" 2>/dev/null || true
    server_pid=''
    if [[ "$ready" -ne 1 ]]; then
      front_code='000'
    fi

    local fatal_count=0 file
    for file in "$stderr_file" "$server_log" "$f1_work_dir/$label.php-error.log"; do
      fatal_count=$(( fatal_count + $(f1_scan_fatals "$file") ))
    done
    fatals=$(( fatals + fatal_count ))
    local code
    for code in "$front_code" "$admin_code"; do
      if [[ -z "$code" || "$code" == '000' || ! "$code" =~ ^[0-9]{3}$ || "$code" -ge 500 ]]; then
        http_5xx=$(( http_5xx + 1 ))
      fi
    done

    XNETVN_SC_NAME="$name" XNETVN_SC_PHP="$php_seen" XNETVN_SC_EXIT="$exit_code" \
    XNETVN_SC_NOTICE_COUNT="$notice_count" XNETVN_SC_NOTICE_MESSAGES="$notice_messages" \
    XNETVN_SC_FRONT="$front_code" XNETVN_SC_ADMIN="$admin_code" XNETVN_SC_FATALS="$fatal_count" \
    python3 - "$scenario_records" <<'PY'
import json
import os
import sys

row = {
    'name': os.environ['XNETVN_SC_NAME'],
    'php': os.environ['XNETVN_SC_PHP'],
    'wp_cli_exit': int(os.environ['XNETVN_SC_EXIT']),
    'notice_count': int(os.environ['XNETVN_SC_NOTICE_COUNT']),
    'notices_counted_on_load': int(os.environ['XNETVN_SC_NOTICE_COUNT']),
    'notice_messages': json.loads(os.environ['XNETVN_SC_NOTICE_MESSAGES']),
    'http_statuses': {'front': os.environ['XNETVN_SC_FRONT'], 'wp_admin': os.environ['XNETVN_SC_ADMIN']},
    'fatals': int(os.environ['XNETVN_SC_FATALS']),
}
with open(sys.argv[1], 'a', encoding='utf-8') as handle:
    handle.write(json.dumps(row, sort_keys=True) + '\n')
PY
    printf 'Scenario %s: notices=%s php=%s front=%s admin=%s fatals=%s\n' "$name" "$notice_count" "$php_seen" "$front_code" "$admin_code" "$fatal_count"
  }

  f1_run_direct_activation() {
    local binary="$1" label="$2"
    f1_check_stop || return 4
    local output_file="$f1_work_dir/$label.activate.out"
    local deactivate_log="$f1_work_dir/$label.deactivate.log"
    local reactivate_log="$f1_work_dir/$label.reactivate.log"
    f1_wp_run_site plugin deactivate xnetvn-agent-hub-wp > "$deactivate_log" 2>&1 || return 1
    local exit_code=0
    set +e
    "$binary" /usr/local/bin/wp --allow-root --path="$f1_site_dir" plugin activate xnetvn-agent-hub-wp \
      > "$output_file" 2>&1
    exit_code=$?
    set -e
    local fatal_count
    fatal_count="$(f1_scan_fatals "$output_file")"
    fatals=$(( fatals + fatal_count ))
    f1_wp_run_site plugin activate xnetvn-agent-hub-wp > "$reactivate_log" 2>&1 || return 1
    local refused='false'
    if [[ "$exit_code" -ne 0 && "$fatal_count" -eq 0 ]] && grep -qiE 'PHP.*8\.2|requires PHP' "$output_file"; then
      refused='true'
    fi
    printf '%s' "$refused" > "$f1_work_dir/$label.refused"
    return 0
  }

  # Scenario 1: PHP 7.4 page load and direct activation refusal.
  f1_run_scenario_load 'php74' "$php74_bin" 'php74' || exit 4
  if f1_run_direct_activation "$php74_bin" 'php74'; then
    direct_activation_refused_php74="$(cat "$f1_work_dir/php74.refused")"
  fi

  # Scenario 2: PHP 8.1 page load and direct activation refusal.
  f1_run_scenario_load 'php81' "$php81_bin" 'php81' || exit 4
  if f1_run_direct_activation "$php81_bin" 'php81'; then
    direct_activation_refused_php81="$(cat "$f1_work_dir/php81.refused")"
  fi

  # Scenario 3: adapter not installed and removed from active plugins.
  f1_check_stop || exit 4
  local mu_dir="$f1_site_dir/wp-content/mu-plugins"
  if [[ -L "$mu_dir" || ( -e "$mu_dir" && ! -d "$mu_dir" ) ]]; then
    printf 'Refusing unsafe MU-plugin directory path.\n' >&2
    exit 4
  fi
  mkdir -- "$mu_dir" 2>/dev/null || true
  if [[ ! -d "$mu_dir" || -L "$mu_dir" ]]; then
    printf 'Refusing non-directory MU-plugin path.\n' >&2
    exit 4
  fi
  local adapter_hold="$f1_site_dir/wp-content/mcp-adapter.reqtest-hold"
  if [[ -e "$adapter_hold" || -L "$adapter_hold" ]]; then
    printf 'Refusing occupied adapter hold path.\n' >&2
    exit 4
  fi
  mv "$f1_site_dir/wp-content/plugins/mcp-adapter" "$adapter_hold" || exit 1
  local missing_mu="$mu_dir/requirement-missing-adapter.php"
  if [[ -e "$missing_mu" || -L "$missing_mu" ]]; then
    printf 'Refusing occupied MU fixture path.\n' >&2
    exit 4
  fi
  if ! ( set -o noclobber; cat > "$missing_mu" ) <<'PHP'
<?php
add_filter( 'option_active_plugins', static fn( array $plugins ): array => array_values( array_diff( $plugins, array( 'mcp-adapter/mcp-adapter.php' ) ) ) );
PHP
  then
    printf 'Could not create missing-adapter MU fixture.\n' >&2
    exit 4
  fi
  f1_state_record_file "$missing_mu" || exit 4
  f1_run_scenario_load 'adapter-missing' "$system_php" 'adapter-missing' || exit 4
  local mu_parent_id=''
  mu_parent_id="$(f1_state_py get_parent_id "$missing_mu" 2>/dev/null || true)"
  if [[ -z "$mu_parent_id" ]] || ! f1_state_py unlink_file "$missing_mu" "$mu_parent_id"; then
    printf 'Refusing unsafe MU fixture removal: %s\n' "$missing_mu" >&2
    exit 4
  fi
  mv "$adapter_hold" "$f1_site_dir/wp-content/plugins/mcp-adapter" || exit 1

  # Scenario 4: adapter 0.8.0 MU-plugin fixture.
  f1_check_stop || exit 4
  local fixture_mu="$mu_dir/requirement-adapter-0.8.0.php"
  if [[ -e "$fixture_mu" || -L "$fixture_mu" ]]; then
    printf 'Refusing occupied MU fixture path.\n' >&2
    exit 4
  fi
  if ! ( set -o noclobber; cat > "$fixture_mu" ) <<'PHP'
<?php
if ( ! defined( 'WP_MCP_VERSION' ) ) {
	define( 'WP_MCP_VERSION', '0.8.0' );
}
add_filter( 'option_active_plugins', static fn( array $plugins ): array => array_values( array_diff( $plugins, array( 'mcp-adapter/mcp-adapter.php' ) ) ) );
PHP
  then
    printf 'Could not create adapter-0.8.0 MU fixture.\n' >&2
    exit 4
  fi
  f1_state_record_file "$fixture_mu" || exit 4
  f1_run_scenario_load 'adapter-0.8.0' "$system_php" 'adapter-0.8.0' || exit 4
  local fixture_parent_id=''
  fixture_parent_id="$(f1_state_py get_parent_id "$fixture_mu" 2>/dev/null || true)"
  if [[ -z "$fixture_parent_id" ]] || ! f1_state_py unlink_file "$fixture_mu" "$fixture_parent_id"; then
    printf 'Refusing unsafe MU fixture removal: %s\n' "$fixture_mu" >&2
    exit 4
  fi

  # Compute scenario outcome before cleanup; a failed check still cleans up but
  # never writes a passing summary.
  local scenarios_payload='' notices_total=0
  if [[ -f "$scenario_records" ]]; then
    scenarios_payload="$(cat "$scenario_records" 2>/dev/null || true)"
  fi
  notices_total="$(F1_SCENARIOS_PAYLOAD="$scenarios_payload" python3 - <<'PY'
import json
import os
total = 0
for line in os.environ.get('F1_SCENARIOS_PAYLOAD', '').splitlines():
    line = line.strip()
    if line:
        total += int(json.loads(line).get('notice_count', 0))
print(total)
PY
)"
  local outcome_ok='true'
  if [[ "$notices_total" -ne 4 || "$fatals" -ne 0 || "$http_5xx" -ne 0 || "$direct_activation_refused_php74" != 'true' || "$direct_activation_refused_php81" != 'true' ]]; then
    outcome_ok='false'
  fi

  # Clean owned resources under the held lock and verify clean before output.
  if ! f1_cleanup_run; then
    printf 'Requirement cases cleanup did not verify clean; ownership state preserved.\n' >&2
    exit 2
  fi
  if [[ "$outcome_ok" != 'true' ]]; then
    printf 'Requirement cases failed: notices=%s fatals=%s http_5xx=%s refused74=%s refused81=%s\n' \
      "$notices_total" "$fatals" "$http_5xx" "$direct_activation_refused_php74" "$direct_activation_refused_php81" >&2
    exit 1
  fi
  if ! f1_write_summary "$scenarios_payload" "$fatals" "$http_5xx" \
    "$direct_activation_refused_php74" "$direct_activation_refused_php81" 'true' "$revision"; then
    printf 'Could not write the requirement summary.\n' >&2
    exit 2
  fi

  XNETVN_EVIDENCE_SUMMARY="$f1_results_dir/summary.json" XNETVN_EVIDENCE_OUT="$f1_results_dir/evidence.txt" \
  python3 - <<'PYEOF'
import json
import os

summary = json.load(open(os.environ['XNETVN_EVIDENCE_SUMMARY'], encoding='utf-8'))
lines = [
    'tested_commit: ' + str(summary.get('tested_commit')),
    'wordpress: ' + str(summary.get('wordpress')),
    'adapter: ' + str(summary.get('adapter')),
    'zip_sha256: ' + str(os.environ.get('XNETVN_ZIP_SHA256', '')),
    'fatals: ' + str(summary.get('fatals')),
    'http_5xx: ' + str(summary.get('http_5xx')),
    'direct_activation_refused_php74: ' + str(summary.get('direct_activation_refused_php74')),
    'direct_activation_refused_php81: ' + str(summary.get('direct_activation_refused_php81')),
    'cleanup_ok: ' + str(summary.get('cleanup_ok')),
]
for row in summary.get('scenarios', []):
    lines.append(
        'scenario {name}: php={php} notices={count} http={http} fatals={fatals} messages={messages}'.format(
            name=row.get('name'),
            php=row.get('php'),
            count=row.get('notice_count'),
            http=row.get('http_statuses'),
            fatals=row.get('fatals'),
            messages=row.get('notice_messages'),
        )
    )
with open(os.environ['XNETVN_EVIDENCE_OUT'], 'w', encoding='utf-8') as handle:
    handle.write('\n'.join(lines) + '\n')
PYEOF

  exec 9>&-
  f1_lock_held='false'
  printf 'Requirement cases complete: 4 notices, 0 fatals, cleanup_ok=true\n'
}

# --------------------------------------------------------------------------
# Service-free --self-test
# --------------------------------------------------------------------------
f1_self_test_fail() {
  printf 'self-test FAIL: %s\n' "$1" >&2
  return 1
}

f1_self_test_run() {
  local sandbox="$1"
  local passed=0 failed=0
  local case_root fake_db drop_log summary_file

  # Fake DB helpers driven by a plain table list file.
  f1_db_table_names() {
    if [[ "${F1_FAKE_DB_FAIL:-0}" == '1' ]]; then
      return 1
    fi
    if [[ "${F1_FAKE_DB_GARBAGE:-0}" == '1' ]]; then
      printf 'garbage\n'
      return 0
    fi
    if [[ -f "${F1_FAKE_DB:?}" ]]; then
      grep '^reqtest_' "${F1_FAKE_DB}" 2>/dev/null || true
    fi
  }
  f1_db_count_tables() {
    if [[ "${F1_FAKE_DB_FAIL:-0}" == '1' ]]; then
      return 1
    fi
    if [[ "${F1_FAKE_DB_GARBAGE:-0}" == '1' ]]; then
      printf 'not-a-number'
      return 0
    fi
    if [[ -f "${F1_FAKE_DB:?}" ]]; then
      grep -c '^reqtest_' "${F1_FAKE_DB}" 2>/dev/null || true
    else
      printf '0'
    fi
  }
  f1_db_drop_table() {
    local name="$1"
    if [[ -n "${F1_DROP_FAIL_NAME:-}" && "$name" == "$F1_DROP_FAIL_NAME" ]]; then
      return 1
    fi
    printf '%s\n' "$name" >> "${F1_DROP_LOG:?}"
    if [[ -f "${F1_FAKE_DB:?}" ]]; then
      python3 - "$F1_FAKE_DB" "$name" <<'PY'
import sys
path, name = sys.argv[1], sys.argv[2]
rows = [r for r in open(path, encoding='utf-8').read().splitlines() if r and r != name]
open(path, 'w', encoding='utf-8').write('\n'.join(rows) + ('\n' if rows else ''))
PY
    fi
    return 0
  }
  f1_wp_run() {
    local binary="$1"; shift
    printf '%s|%s\n' "$binary" "$*" >> "${F1_WP_LOG:?}"
    if [[ -n "${F1_WP_SIMULATE_LATE_TABLE:-}" ]]; then
      printf '%s\n' "$F1_WP_SIMULATE_LATE_TABLE" >> "$F1_FAKE_DB"
    fi
    return "${F1_WP_EXIT:-0}"
  }

  f1_self_case() {
    local name="$1"; shift
    local dir="$sandbox/$name"
    local rc=0
    ( "$@" ) || rc=$?
    if [[ "$rc" -eq 0 ]]; then
      passed=$(( passed + 1 ))
      printf 'PASS %s\n' "$name"
    else
      failed=$(( failed + 1 ))
      printf 'FAIL %s (rc=%s)\n' "$name" "$rc" >&2
    fi
  }

  f1_case_env() {
    local dir="$1"
    mkdir -p "$dir"
    f1_root="$dir/root"
    f1_local_dir="$f1_root/.local"
    f1_results_dir="$f1_local_dir/requirement-cases"
    f1_work_dir="$f1_local_dir/requirement-cases-work"
    f1_site_dir="$f1_local_dir/requirement-site"
    f1_lock_file="$f1_local_dir/requirement-cases.lock"
    f1_state_file="$f1_local_dir/requirement-cases.state.json"
    f1_dist_dir="$dir/work-dist"
    f1_zip_name='xnetvn-agent-hub-wp-1.0.0.zip'
    f1_zip_path="$f1_dist_dir/$f1_zip_name"
    mkdir -p "$f1_root"
    mkdir -m 0700 "$f1_local_dir"
    F1_FAKE_DB="$dir/fake-db.txt"
    : > "$F1_FAKE_DB"
    F1_DROP_LOG="$dir/drop.log"
    : > "$F1_DROP_LOG"
    F1_WP_LOG="$dir/wp.log"
    : > "$F1_WP_LOG"
    F1_FAKE_DB_FAIL=0
    F1_FAKE_DB_GARBAGE=0
    F1_DROP_FAIL_NAME=''
    F1_WP_EXIT=0
    F1_WP_SIMULATE_LATE_TABLE=''
    f1_cleanup_armed='false'
    f1_cleanup_done='false'
    f1_cleanup_ok='false'
    f1_lock_held='false'
    f1_local_dir_created='false'
    f1_dist_preexisting='false'
    f1_reconcile_failed='false'
    summary_file="$dir/prior-summary.json"
    printf 'PRIOR-SUMMARY-SENTINEL\n' > "$summary_file"
    sha_prior="$(sha256sum "$summary_file" | awk '{print $1}')"
  }

  f1_assert_prior_summary_unchanged() {
    [[ -f "$summary_file" ]] || return 1
    [[ "$(sha256sum "$summary_file" | awk '{print $1}')" == "$sha_prior" ]]
  }

  # (a1) pre-existing reqtest_ table with absent site dir.
  f1_st_case_a1() {
    f1_case_env "$sandbox/a1"
    printf 'reqtest_options\n' > "$F1_FAKE_DB"
    local before
    before="$(sha256sum "$F1_FAKE_DB" | awk '{print $1}')"
    f1_preflight && return 1
    [[ "$(sha256sum "$F1_FAKE_DB" | awk '{print $1}')" == "$before" ]] || return 1
    [[ ! -e "$F1_DROP_LOG" || ! -s "$F1_DROP_LOG" ]] || return 1
    f1_assert_prior_summary_unchanged
    [[ "$(cat "$F1_FAKE_DB")" == 'reqtest_options' ]]
  }

  # (a2) occupied site dir/file/symlink with zero tables.
  f1_st_case_a2() {
    local variant
    for variant in dir file symlink; do
      f1_case_env "$sandbox/a2-$variant"
      case "$variant" in
        dir) mkdir "$f1_site_dir" ;;
        file) : > "$f1_site_dir" ;;
        symlink) ln -s "$f1_root" "$f1_site_dir" ;;
      esac
      f1_preflight && return 1
      f1_assert_prior_summary_unchanged
    done
    return 0
  }

  # (b) existing target archive/staging/dist and symlink parent refusal.
  f1_st_case_b() {
    f1_case_env "$sandbox/b-zip"
    mkdir "$f1_dist_dir"
    printf 'ZIP-SENTINEL\n' > "$f1_zip_path"
    local before
    before="$(sha256sum "$f1_zip_path" | awk '{print $1}')"
    f1_preflight && return 1
    [[ "$(sha256sum "$f1_zip_path" | awk '{print $1}')" == "$before" ]] || return 1
    f1_assert_prior_summary_unchanged
    # Staging path occupied.
    local d2="$sandbox/b-stage"
    cp -a "$sandbox/b-zip" "$d2"
    rm -f "$d2/work-dist/$f1_zip_name"
    mkdir "$d2/root/.local/requirement-cases-work"
    f1_preflight && return 1
    # Symlink at checked parent/target path.
    local d3="$sandbox/b-link"
    f1_case_env "$d3"
    ln -s "$sandbox/outside" "$f1_site_dir"
    f1_preflight && return 1
    [[ ! -e "$sandbox/outside" ]] || return 1
    # Pre-existing ownership state ledger refused.
    local d4="$sandbox/b-state"
    f1_case_env "$d4"
    printf '{}\n' > "$f1_state_file"
    f1_preflight && return 1
    ln -s "$sandbox/missing-target" "$d4/dangling-link"
    return 0
  }

  # (c) concurrent second start while first holds lock.
  f1_st_case_c() {
    f1_case_env "$sandbox/c"
    local marker="$sandbox/c/held"
    ( f1_acquire_lock && touch "$marker" && sleep 2 ) &
    local holder=$!
    local tries=0
    while [[ ! -e "$marker" && "$tries" -lt 100 ]]; do
      sleep 0.05
      tries=$(( tries + 1 ))
    done
    [[ -e "$marker" ]] || { kill "$holder" 2>/dev/null || true; return 1; }
    local rc=0
    ( f1_acquire_lock ) || rc=$?
    kill "$holder" 2>/dev/null || true
    wait "$holder" 2>/dev/null || true
    [[ "$rc" -ne 0 ]]
    [[ -f "$f1_lock_file" && ! -L "$f1_lock_file" ]]
    [[ "$(stat -c '%i' "$f1_lock_file")" == "$(stat -c '%i' "$f1_lock_file")" ]]
  }

  # (d1) denied first owned directory creation; nothing unowned removed.
  f1_st_case_d1() {
    f1_case_env "$sandbox/d1"
    local sentinel="$f1_root/foreign-sentinel"
    printf 'FOREIGN\n' > "$sentinel"
    local before
    before="$(sha256sum "$sentinel" | awk '{print $1}')"
    f1_acquire_lock || return 1
    f1_cleanup_armed='true'
    f1_state_py init || return 1
    f1_mkdir_cmd() { return 1; }
    local rc=0
    ( trap f1_on_exit EXIT; f1_create_owned_dir "$f1_work_dir" work ) || rc=$?
    f1_mkdir_cmd() { mkdir -- "$1"; }
    [[ "$rc" -ne 0 ]] || return 1
    [[ "$(sha256sum "$sentinel" | awk '{print $1}')" == "$before" ]] || return 1
    f1_assert_prior_summary_unchanged
    [[ ! -e "$f1_work_dir" && ! -L "$f1_work_dir" ]] || return 1
    [[ ! -e "$f1_state_file" ]] || return 1
    exec 9>&-
    f1_lock_held='false'
  }

  # (d2) first owned dir claimed, second creation denied: only first removed.
  f1_st_case_d2() {
    f1_case_env "$sandbox/d2"
    local sentinel="$f1_root/foreign-sentinel"
    printf 'FOREIGN\n' > "$sentinel"
    local before
    before="$(sha256sum "$sentinel" | awk '{print $1}')"
    f1_acquire_lock || return 1
    f1_cleanup_armed='true'
    f1_state_py init || return 1
    local calls=0
    f1_mkdir_cmd() {
      calls=$(( calls + 1 ))
      if [[ "$calls" -ge 2 ]]; then
        return 1
      fi
      mkdir -- "$1"
    }
    local rc=0
    ( trap f1_on_exit EXIT
      f1_create_owned_dir "$f1_work_dir" work || exit 2
      f1_create_owned_dir "$f1_site_dir" site || exit 2
    ) || rc=$?
    f1_mkdir_cmd() { mkdir -- "$1"; }
    [[ "$rc" -ne 0 ]] || return 1
    [[ "$(sha256sum "$sentinel" | awk '{print $1}')" == "$before" ]] || return 1
    f1_assert_prior_summary_unchanged
    [[ ! -e "$f1_work_dir" && ! -L "$f1_work_dir" ]] || return 1
    [[ ! -e "$f1_site_dir" && ! -L "$f1_site_dir" ]] || return 1
    [[ ! -e "$f1_state_file" ]] || return 1
    exec 9>&-
    f1_lock_held='false'
  }

  # (e) simulated SIGTERM after partial owned install.
  f1_st_case_e() {
    f1_case_env "$sandbox/e"
    local sentinel="$f1_root/foreign-sentinel"
    printf 'FOREIGN\n' > "$sentinel"
    local before
    before="$(sha256sum "$sentinel" | awk '{print $1}')"
    local pid_file="$sandbox/e/pid"
    (
      f1_acquire_lock || exit 3
      trap f1_on_exit EXIT
      trap 'exit 143' TERM
      f1_cleanup_armed='true'
      f1_state_py init || exit 3
      f1_create_owned_dir "$f1_work_dir" work || exit 2
      printf 'reqtest_options\n' >> "$F1_FAKE_DB"
      f1_state_set_phase 1
      f1_reconcile_tables 1 >/dev/null || exit 3
      printf '%s' "$$" > "$pid_file"
      sleep 10
    ) &
    local child=$!
    local tries=0
    while [[ ! -f "$pid_file" && "$tries" -lt 100 ]]; do
      sleep 0.05
      tries=$(( tries + 1 ))
    done
    [[ -f "$pid_file" ]] || { kill "$child" 2>/dev/null || true; return 1; }
    kill -TERM "$child" 2>/dev/null || true
    local rc=0
    wait "$child" || rc=$?
    [[ "$rc" -ne 0 ]] || return 1
    [[ "$(sha256sum "$sentinel" | awk '{print $1}')" == "$before" ]] || return 1
    [[ ! -e "$f1_work_dir" && ! -L "$f1_work_dir" ]] || return 1
    [[ ! -s "$F1_FAKE_DB" ]] || return 1
    return 0
  }

  # (f) DB count query failure/garbage in preflight refuses with zero deletion.
  f1_st_case_f() {
    f1_case_env "$sandbox/f-fail"
    F1_FAKE_DB_FAIL=1
    f1_preflight && return 1
    F1_FAKE_DB_FAIL=0
    local d2="$sandbox/f-garbage"
    f1_case_env "$d2"
    F1_FAKE_DB_GARBAGE=1
    f1_preflight && return 1
    F1_FAKE_DB_GARBAGE=0
    [[ ! -e "$f1_site_dir" ]] || return 1
    f1_assert_prior_summary_unchanged
  }

  # (f2) unexpected foreign reqtest_ table discovered mid-run is sticky and
  # preserved; allowlisted owned tables are removed; cleanup_ok false.
  f1_st_case_f2() {
    f1_case_env "$sandbox/f2"
    f1_acquire_lock || return 1
    f1_cleanup_armed='true'
    f1_state_py init || return 1
    f1_create_owned_dir "$f1_work_dir" work || return 1
    f1_state_set_phase 1
    printf 'reqtest_options\nreqtest_posts\n' >> "$F1_FAKE_DB"
    f1_reconcile_tables 1 >/dev/null || return 1
    printf 'reqtest_foreign_extra\n' >> "$F1_FAKE_DB"
    f1_reconcile_tables 1 >/dev/null || return 1
    [[ "$(f1_state_py get_flag stop_mutations)" == 'true' ]] || return 1
    [[ "$(f1_state_py get_flag unexplained_ever_detected)" == 'true' ]] || return 1
    f1_check_stop && return 1
    local rc=0
    f1_cleanup_run || rc=$?
    [[ "$rc" -ne 0 ]] || return 1
    [[ "$f1_cleanup_ok" == 'false' ]] || return 1
    grep -qx 'reqtest_foreign_extra' "$F1_FAKE_DB" || return 1
    if grep -qx 'reqtest_options' "$F1_FAKE_DB"; then return 1; fi
    if grep -qx 'reqtest_posts' "$F1_FAKE_DB"; then return 1; fi
    if grep -qx 'reqtest_foreign_extra' "$F1_DROP_LOG"; then return 1; fi
    [[ -f "$f1_state_file" ]] || return 1
    exec 9>&-
    f1_lock_held='false'
  }

  # (f3) allowlisted plugin suffix first seen at phase 1 stays unexplained at
  # phase 2 and is never adopted or dropped.
  f1_st_case_f3() {
    f1_case_env "$sandbox/f3"
    f1_acquire_lock || return 1
    f1_cleanup_armed='true'
    f1_state_py init || return 1
    f1_create_owned_dir "$f1_work_dir" work || return 1
    f1_state_set_phase 1
    printf 'reqtest_options\nreqtest_xnetvn_agent_hub_wp_keys\n' >> "$F1_FAKE_DB"
    f1_reconcile_tables 1 >/dev/null || return 1
    f1_state_set_phase 2
    f1_reconcile_tables 2 >/dev/null || return 1
    [[ "$(f1_state_py get_list owned_tables)" == 'reqtest_options' ]] || return 1
    local rc=0
    f1_cleanup_run || rc=$?
    [[ "$rc" -ne 0 && "$f1_cleanup_ok" == 'false' ]] || return 1
    grep -qx 'reqtest_xnetvn_agent_hub_wp_keys' "$F1_FAKE_DB" || return 1
    if grep -qx 'reqtest_options' "$F1_FAKE_DB"; then return 1; fi
    if grep -qx 'reqtest_xnetvn_agent_hub_wp_keys' "$F1_DROP_LOG"; then return 1; fi
    exec 9>&-
    f1_lock_held='false'
  }

  # (g) clean sandbox run: exit 0 with cleanup_ok=true, no leftovers.
  f1_st_case_g() {
    f1_case_env "$sandbox/g"
    f1_acquire_lock || return 1
    f1_cleanup_armed='true'
    f1_state_py init || return 1
    f1_create_owned_dir "$f1_work_dir" work || return 1
    f1_create_owned_dir "$f1_site_dir" site || return 1
    mkdir "$f1_dist_dir" || return 1
    f1_state_record_dir "$f1_dist_dir"
    printf 'ZIP\n' > "$f1_zip_path" || return 1
    f1_state_record_file "$f1_zip_path"
    f1_state_set_phase 1
    printf 'reqtest_options\nreqtest_posts\n' >> "$F1_FAKE_DB"
    f1_reconcile_tables 1 >/dev/null || return 1
    f1_state_set_phase 2
    printf 'reqtest_xnetvn_agent_hub_wp_keys\nreqtest_xnetvn_agent_hub_wp_audit\n' >> "$F1_FAKE_DB"
    f1_reconcile_tables 2 >/dev/null || return 1
    f1_cleanup_run || return 1
    [[ "$f1_cleanup_ok" == 'true' ]] || return 1
    [[ ! -s "$F1_FAKE_DB" ]] || return 1
    [[ ! -e "$f1_site_dir" && ! -e "$f1_work_dir" && ! -e "$f1_zip_path" && ! -e "$f1_dist_dir" ]] || return 1
    [[ ! -e "$f1_state_file" && ! -L "$f1_state_file" ]] || return 1
    exec 9>&-
    f1_lock_held='false'
  }

  # (f4) failed cleanup/ledger refusal preserves state and never adopts late.
  f1_st_case_f4() {
    f1_case_env "$sandbox/f4"
    f1_acquire_lock || return 1
    f1_cleanup_armed='true'
    f1_state_py init || return 1
    f1_create_owned_dir "$f1_work_dir" work || return 1
    f1_state_set_phase 1
    printf 'reqtest_options\n' >> "$F1_FAKE_DB"
    f1_reconcile_tables 1 >/dev/null || return 1
    F1_DROP_FAIL_NAME='reqtest_options'
    local rc=0
    f1_cleanup_run || rc=$?
    [[ "$rc" -ne 0 && "$f1_cleanup_ok" == 'false' ]] || return 1
    [[ -f "$f1_state_file" ]] || return 1
    grep -qx 'reqtest_options' "$F1_FAKE_DB" || return 1
    # Pre-existing unresolved ledger refuses a new preflight.
    f1_preflight && return 1
    exec 9>&-
    f1_lock_held='false'
  }

  # Late-arrival F1 cases via real reconcile + cleanup functions.
  f1_late_case() {
    local dir="$1" late_table="$2" activation_rc="$3"
    f1_case_env "$dir"
    f1_acquire_lock || return 1
    f1_cleanup_armed='true'
    f1_state_py init || return 1
    f1_create_owned_dir "$f1_work_dir" work || return 1
    f1_state_set_phase 1
    printf 'reqtest_options\n' >> "$F1_FAKE_DB"
    f1_reconcile_tables 1 >/dev/null || return 1
    f1_state_set_phase 2
    printf '%s\n' "$late_table" >> "$F1_FAKE_DB"
    F1_WP_EXIT="$activation_rc"
    local wp_rc=0
    ( f1_wp_run php plugin activate xnetvn-agent-hub-wp ) >/dev/null 2>&1 || wp_rc=$?
    f1_reconcile_tables 2 >/dev/null || return 1
    [[ "$(f1_state_py get_flag stop_mutations)" == 'true' ]] || return 1
    [[ "$(f1_state_py get_flag unexplained_ever_detected)" == 'true' ]] || return 1
    f1_state_set_phase 2 >/dev/null || true
    local owned
    owned="$(f1_state_py get_list owned_tables)"
    [[ "$owned" == 'reqtest_options' ]] || return 1
    f1_check_stop && return 1
    local rc=0
    f1_cleanup_run || rc=$?
    [[ "$rc" -ne 0 && "$f1_cleanup_ok" == 'false' ]] || return 1
    grep -qx "$late_table" "$F1_FAKE_DB" || return 1
    if grep -qx 'reqtest_options' "$F1_FAKE_DB"; then return 1; fi
    if grep -qx "$late_table" "$F1_DROP_LOG"; then return 1; fi
    [[ -f "$f1_state_file" ]] || return 1
    exec 9>&-
    f1_lock_held='false'
  }
  f1_st_late1a() { f1_late_case "$sandbox/late1a" 'reqtest_xnetvn_agent_hub_wp_site_keys' 0; }
  f1_st_late1b() { f1_late_case "$sandbox/late1b" 'reqtest_xnetvn_agent_hub_wp_site_keys' 1; }
  f1_st_late1c() { f1_late_case "$sandbox/late1c" 'reqtest_keys_extra' 0; }

  # (late_dist_sentinel) owned dist is removed only when empty; foreign late
  # entries survive and fail cleanup, a pre-existing dist is never owned, and
  # an empty owned dist is removed by rmdir. Parent symlink swaps (owned and
  # pre-existing dist) and real-directory rename-and-replace are refused by
  # the recorded parent inode check before any foreign file is unlinked.
  f1_st_late_dist_sentinel() {
    local variant d rc foreign_path
    for variant in file subdir link; do
      d="$sandbox/late-dist-$variant"
      f1_case_env "$d"
      f1_acquire_lock || return 1
      f1_cleanup_armed='true'
      f1_state_py init || return 1
      f1_create_owned_dir "$f1_work_dir" work || return 1
      f1_create_owned_dir "$f1_dist_dir" dist || return 1
      printf 'ZIP\n' > "$f1_zip_path" || return 1
      f1_state_record_file "$f1_zip_path"
      case "$variant" in
        file)
          foreign_path="$f1_dist_dir/unrelated.txt"
          printf 'FOREIGN\n' > "$foreign_path" || return 1
          ;;
        subdir)
          mkdir "$f1_dist_dir/subdir" || return 1
          foreign_path="$f1_dist_dir/subdir/inside.txt"
          printf 'FOREIGN\n' > "$foreign_path" || return 1
          ;;
        link)
          foreign_path="$f1_dist_dir/unrelated-link"
          ln -s "$d/outside-target" "$foreign_path" || return 1
          ;;
      esac
      rc=0
      f1_cleanup_run || rc=$?
      [[ "$rc" -ne 0 && "$f1_cleanup_ok" == 'false' ]] || return 1
      [[ -d "$f1_dist_dir" && ! -L "$f1_dist_dir" ]] || return 1
      if [[ "$variant" == 'link' ]]; then
        [[ -L "$foreign_path" ]] || return 1
      else
        grep -qx 'FOREIGN' "$foreign_path" || return 1
      fi
      [[ ! -e "$f1_zip_path" && ! -L "$f1_zip_path" ]] || return 1
      [[ ! -e "$f1_work_dir" && ! -L "$f1_work_dir" ]] || return 1
      [[ ! -e "$f1_site_dir" && ! -L "$f1_site_dir" ]] || return 1
      [[ -f "$f1_state_file" && ! -L "$f1_state_file" ]] || return 1
      exec 9>&-
      f1_lock_held='false'
    done
    # Pre-existing dist: never recorded as owned, never removed; foreign
    # contents survive while the owned ZIP is unlinked.
    local pd="$sandbox/late-dist-preexisting"
    f1_case_env "$pd"
    mkdir "$f1_dist_dir" || return 1
    printf 'FOREIGN-PRE\n' > "$f1_dist_dir/unrelated.txt" || return 1
    f1_preflight || return 1
    [[ "$f1_dist_preexisting" == 'true' ]] || return 1
    f1_acquire_lock || return 1
    f1_cleanup_armed='true'
    f1_state_py init || return 1
    f1_create_owned_dir "$f1_work_dir" work || return 1
    printf 'ZIP\n' > "$f1_zip_path" || return 1
    f1_state_record_file "$f1_zip_path"
    f1_cleanup_run || return 1
    [[ "$f1_cleanup_ok" == 'true' ]] || return 1
    [[ -d "$f1_dist_dir" && ! -L "$f1_dist_dir" ]] || return 1
    grep -qx 'FOREIGN-PRE' "$f1_dist_dir/unrelated.txt" || return 1
    [[ ! -e "$f1_zip_path" && ! -L "$f1_zip_path" ]] || return 1
    [[ ! -e "$f1_work_dir" && ! -e "$f1_state_file" ]] || return 1
    exec 9>&-
    f1_lock_held='false'
    # Empty owned dist is removed by rmdir after its owned ZIP.
    local ed="$sandbox/late-dist-empty"
    f1_case_env "$ed"
    f1_acquire_lock || return 1
    f1_cleanup_armed='true'
    f1_state_py init || return 1
    f1_create_owned_dir "$f1_work_dir" work || return 1
    f1_create_owned_dir "$f1_dist_dir" dist || return 1
    printf 'ZIP\n' > "$f1_zip_path" || return 1
    f1_state_record_file "$f1_zip_path"
    f1_cleanup_run || return 1
    [[ "$f1_cleanup_ok" == 'true' ]] || return 1
    [[ ! -e "$f1_dist_dir" && ! -L "$f1_dist_dir" ]] || return 1
    [[ ! -e "$f1_work_dir" && ! -e "$f1_state_file" ]] || return 1
    exec 9>&-
    f1_lock_held='false'
    # (i) parent replacement by symlink on owned dist: the foreign directory
    # holds a regular same-named ZIP and must survive untouched.
    local pa="$sandbox/late-dist-parent-a" foreign_a="$sandbox/late-dist-parent-a/foreign-a"
    f1_case_env "$pa"
    f1_acquire_lock || return 1
    f1_cleanup_armed='true'
    f1_state_py init || return 1
    f1_create_owned_dir "$f1_work_dir" work || return 1
    f1_create_owned_dir "$f1_dist_dir" dist || return 1
    printf 'ZIP\n' > "$f1_zip_path" || return 1
    f1_state_record_file "$f1_zip_path"
    rm -f -- "$f1_zip_path" || return 1
    rmdir -- "$f1_dist_dir" || return 1
    mkdir "$foreign_a" || return 1
    printf 'FOREIGN-PARENT\n' > "$foreign_a/$f1_zip_name" || return 1
    ln -s "$foreign_a" "$f1_dist_dir" || return 1
    rc=0
    f1_cleanup_run || rc=$?
    [[ "$rc" -ne 0 && "$f1_cleanup_ok" == 'false' ]] || return 1
    grep -qx 'FOREIGN-PARENT' "$foreign_a/$f1_zip_name" || return 1
    [[ -L "$f1_dist_dir" ]] || return 1
    [[ -f "$f1_state_file" && ! -L "$f1_state_file" ]] || return 1
    exec 9>&-
    f1_lock_held='false'
    # (ii) parent replacement by symlink on pre-existing dist: the moved dir
    # keeps its foreign file and the foreign ZIP in the symlink target stays.
    local pb="$sandbox/late-dist-parent-b" foreign_b="$sandbox/late-dist-parent-b/foreign-b"
    f1_case_env "$pb"
    mkdir "$f1_dist_dir" || return 1
    printf 'FOREIGN-PRE\n' > "$f1_dist_dir/unrelated.txt" || return 1
    f1_preflight || return 1
    [[ "$f1_dist_preexisting" == 'true' ]] || return 1
    f1_acquire_lock || return 1
    f1_cleanup_armed='true'
    f1_state_py init || return 1
    f1_create_owned_dir "$f1_work_dir" work || return 1
    printf 'ZIP\n' > "$f1_zip_path" || return 1
    f1_state_record_file "$f1_zip_path"
    rm -f -- "$f1_zip_path" || return 1
    mv "$f1_dist_dir" "$pb/original-dist-b" || return 1
    mkdir "$foreign_b" || return 1
    printf 'FOREIGN-PRE-PARENT\n' > "$foreign_b/$f1_zip_name" || return 1
    ln -s "$foreign_b" "$f1_dist_dir" || return 1
    rc=0
    f1_cleanup_run || rc=$?
    [[ "$rc" -ne 0 && "$f1_cleanup_ok" == 'false' ]] || return 1
    grep -qx 'FOREIGN-PRE-PARENT' "$foreign_b/$f1_zip_name" || return 1
    grep -qx 'FOREIGN-PRE' "$pb/original-dist-b/unrelated.txt" || return 1
    [[ -L "$f1_dist_dir" ]] || return 1
    [[ -f "$f1_state_file" && ! -L "$f1_state_file" ]] || return 1
    exec 9>&-
    f1_lock_held='false'
    # (iii) real-directory rename-and-replace: a fresh real directory at the
    # same path differs from the recorded parent inode and is not touched.
    local pc="$sandbox/late-dist-parent-c"
    f1_case_env "$pc"
    f1_acquire_lock || return 1
    f1_cleanup_armed='true'
    f1_state_py init || return 1
    f1_create_owned_dir "$f1_work_dir" work || return 1
    f1_create_owned_dir "$f1_dist_dir" dist || return 1
    printf 'ZIP\n' > "$f1_zip_path" || return 1
    f1_state_record_file "$f1_zip_path"
    rm -f -- "$f1_zip_path" || return 1
    mv "$f1_dist_dir" "$pc/renamed-real-dist" || return 1
    mkdir "$f1_dist_dir" || return 1
    printf 'FOREIGN-REAL\n' > "$f1_zip_path" || return 1
    rc=0
    f1_cleanup_run || rc=$?
    [[ "$rc" -ne 0 && "$f1_cleanup_ok" == 'false' ]] || return 1
    grep -qx 'FOREIGN-REAL' "$f1_zip_path" || return 1
    [[ -d "$f1_dist_dir" && ! -L "$f1_dist_dir" ]] || return 1
    [[ -f "$f1_state_file" && ! -L "$f1_state_file" ]] || return 1
    exec 9>&-
    f1_lock_held='false'
    # (iv) non-dist owned work directory replaced by a fresh real directory:
    # the recorded directory identity refuses recursive removal and leaves
    # the same-named ledgered file, a foreign sentinel and an unledgered file.
    local pdw="$sandbox/dir-real-work"
    f1_case_env "$pdw"
    f1_acquire_lock || return 1
    f1_cleanup_armed='true'
    f1_state_py init || return 1
    f1_create_owned_dir "$f1_work_dir" work || return 1
    printf 'PROBE\n' > "$f1_work_dir/notice-probe.php" || return 1
    f1_state_record_file "$f1_work_dir/notice-probe.php"
    printf 'LOG\n' > "$f1_work_dir/build-zip.log" || return 1
    mv "$f1_work_dir" "$pdw/work-orig-aside" || return 1
    mkdir "$f1_work_dir" || return 1
    printf 'FOREIGN-REAL-WORK\n' > "$f1_work_dir/foreign-sentinel.txt" || return 1
    printf 'FOREIGN-REAL-WORK-PROBE\n' > "$f1_work_dir/notice-probe.php" || return 1
    printf 'FOREIGN-REAL-WORK-EXTRA\n' > "$f1_work_dir/extra-unledgered.txt" || return 1
    rc=0
    f1_cleanup_run || rc=$?
    [[ "$rc" -ne 0 && "$f1_cleanup_ok" == 'false' ]] || return 1
    [[ -d "$f1_work_dir" && ! -L "$f1_work_dir" ]] || return 1
    grep -qx 'FOREIGN-REAL-WORK' "$f1_work_dir/foreign-sentinel.txt" || return 1
    grep -qx 'FOREIGN-REAL-WORK-PROBE' "$f1_work_dir/notice-probe.php" || return 1
    grep -qx 'FOREIGN-REAL-WORK-EXTRA' "$f1_work_dir/extra-unledgered.txt" || return 1
    [[ -f "$f1_state_file" && ! -L "$f1_state_file" ]] || return 1
    exec 9>&-
    f1_lock_held='false'
    # Replaced owned work directory with an empty owned_files ledger: the
    # directory identity check alone must refuse and preserve foreign files.
    local pew="$sandbox/dir-real-work-empty-files"
    f1_case_env "$pew"
    f1_acquire_lock || return 1
    f1_cleanup_armed='true'
    f1_state_py init || return 1
    f1_create_owned_dir "$f1_work_dir" work || return 1
    mv "$f1_work_dir" "$pew/work-orig-aside" || return 1
    mkdir "$f1_work_dir" || return 1
    printf 'FOREIGN-EMPTY-FILES\n' > "$f1_work_dir/foreign-only.txt" || return 1
    rc=0
    f1_cleanup_run || rc=$?
    [[ "$rc" -ne 0 && "$f1_cleanup_ok" == 'false' ]] || return 1
    [[ -d "$f1_work_dir" && ! -L "$f1_work_dir" ]] || return 1
    grep -qx 'FOREIGN-EMPTY-FILES' "$f1_work_dir/foreign-only.txt" || return 1
    [[ -f "$f1_state_file" && ! -L "$f1_state_file" ]] || return 1
    exec 9>&-
    f1_lock_held='false'
    # (v) MU fixture removal bound to the recorded parent identity: a swapped
    # mu parent symlink to a foreign directory must not unlink its same-named
    # file, and the helper pair must exit non-zero.
    local pmu="$sandbox/mu-parent-symlink" mu_real="$sandbox/mu-parent-symlink/mu-parent" mu_foreign="$sandbox/mu-parent-symlink/mu-foreign"
    f1_case_env "$pmu"
    mkdir "$mu_real" || return 1
    mkdir "$mu_foreign" || return 1
    local mu_fixture="$mu_real/requirement-missing-adapter.php"
    printf 'OWNED-MU\n' > "$mu_fixture" || return 1
    f1_acquire_lock || return 1
    f1_cleanup_armed='true'
    f1_state_py init || return 1
    f1_state_record_file "$mu_fixture" || return 1
    mv "$mu_real" "$pmu/mu-moved-aside" || return 1
    printf 'FOREIGN-MU\n' > "$mu_foreign/requirement-missing-adapter.php" || return 1
    ln -s "$mu_foreign" "$mu_real" || return 1
    local mu_pid mu_rc=0
    mu_pid="$(f1_state_py get_parent_id "$mu_fixture" 2>/dev/null || true)"
    [[ -n "$mu_pid" ]] || return 1
    f1_state_py unlink_file "$mu_fixture" "$mu_pid" || mu_rc=$?
    [[ "$mu_rc" -ne 0 ]] || return 1
    grep -qx 'FOREIGN-MU' "$mu_foreign/requirement-missing-adapter.php" || return 1
    [[ -L "$mu_real" ]] || return 1
    exec 9>&-
    f1_lock_held='false'
    # (vi) pre-existing dist leaf ZIP swap: same-parent replacement of the
    # ledgered ZIP must be refused by the recorded leaf inode; the foreign
    # replacement, keep.zip, the pre-existing dist and the moved-aside
    # original ZIP survive and the ownership state is kept.
    local pvi="$sandbox/r5-preexisting-dist-zip-swap"
    f1_case_env "$pvi"
    mkdir "$f1_dist_dir" || return 1
    printf 'FOREIGN-KEEP\n' > "$f1_dist_dir/keep.zip" || return 1
    f1_preflight || return 1
    [[ "$f1_dist_preexisting" == 'true' ]] || return 1
    f1_acquire_lock || return 1
    f1_cleanup_armed='true'
    f1_state_py init || return 1
    f1_create_owned_dir "$f1_work_dir" work || return 1
    printf 'ZIP-OWNED\n' > "$f1_zip_path" || return 1
    f1_state_record_file "$f1_zip_path" || return 1
    mv "$f1_zip_path" "$pvi/orig-owned.zip" || return 1
    printf 'FOREIGN-ZIP\n' > "$f1_zip_path" || return 1
    rc=0
    f1_cleanup_run || rc=$?
    [[ "$rc" -ne 0 && "$f1_cleanup_ok" == 'false' ]] || return 1
    [[ -d "$f1_dist_dir" && ! -L "$f1_dist_dir" ]] || return 1
    grep -qx 'FOREIGN-ZIP' "$f1_zip_path" || return 1
    grep -qx 'FOREIGN-KEEP' "$f1_dist_dir/keep.zip" || return 1
    grep -qx 'ZIP-OWNED' "$pvi/orig-owned.zip" || return 1
    [[ -f "$f1_state_file" && ! -L "$f1_state_file" ]] || return 1
    exec 9>&-
    f1_lock_held='false'
    # (vii) owned dist leaf ZIP swap: refused by the leaf inode; the owned
    # dist keeps the foreign replacement and is never wiped recursively.
    local pvii="$sandbox/r5-owned-dist-zip-swap"
    f1_case_env "$pvii"
    f1_acquire_lock || return 1
    f1_cleanup_armed='true'
    f1_state_py init || return 1
    f1_create_owned_dir "$f1_work_dir" work || return 1
    f1_create_owned_dir "$f1_dist_dir" dist || return 1
    printf 'ZIP-OWNED\n' > "$f1_zip_path" || return 1
    f1_state_record_file "$f1_zip_path" || return 1
    mv "$f1_zip_path" "$pvii/orig-owned.zip" || return 1
    printf 'FOREIGN-ZIP\n' > "$f1_zip_path" || return 1
    rc=0
    f1_cleanup_run || rc=$?
    [[ "$rc" -ne 0 && "$f1_cleanup_ok" == 'false' ]] || return 1
    [[ -d "$f1_dist_dir" && ! -L "$f1_dist_dir" ]] || return 1
    grep -qx 'FOREIGN-ZIP' "$f1_zip_path" || return 1
    grep -qx 'ZIP-OWNED' "$pvii/orig-owned.zip" || return 1
    [[ -f "$f1_state_file" && ! -L "$f1_state_file" ]] || return 1
    exec 9>&-
    f1_lock_held='false'
    # (viii) work notice-probe leaf swap with a foreign unledgered extra
    # file: the refused leaf keeps the parent directory from being removed
    # recursively, so both foreign files survive.
    local pviii="$sandbox/r5-work-probe-leaf-swap"
    f1_case_env "$pviii"
    f1_acquire_lock || return 1
    f1_cleanup_armed='true'
    f1_state_py init || return 1
    f1_create_owned_dir "$f1_work_dir" work || return 1
    printf 'PROBE-OWNED\n' > "$f1_work_dir/notice-probe.php" || return 1
    f1_state_record_file "$f1_work_dir/notice-probe.php" || return 1
    printf 'FOREIGN-EXTRA\n' > "$f1_work_dir/foreign-extra.txt" || return 1
    mv "$f1_work_dir/notice-probe.php" "$pviii/orig-probe.php" || return 1
    printf 'FOREIGN-PROBE\n' > "$f1_work_dir/notice-probe.php" || return 1
    rc=0
    f1_cleanup_run || rc=$?
    [[ "$rc" -ne 0 && "$f1_cleanup_ok" == 'false' ]] || return 1
    [[ -d "$f1_work_dir" && ! -L "$f1_work_dir" ]] || return 1
    grep -qx 'FOREIGN-PROBE' "$f1_work_dir/notice-probe.php" || return 1
    grep -qx 'FOREIGN-EXTRA' "$f1_work_dir/foreign-extra.txt" || return 1
    grep -qx 'PROBE-OWNED' "$pviii/orig-probe.php" || return 1
    [[ -f "$f1_state_file" && ! -L "$f1_state_file" ]] || return 1
    exec 9>&-
    f1_lock_held='false'
    # (ix) site MU fixture leaf swap inside the genuine site tree: the full
    # cleanup refuses the leaf and skips recursive removal of the containing
    # site directory so the foreign MU bytes and a site sentinel survive.
    local pix="$sandbox/r5-site-mu-leaf-swap"
    f1_case_env "$pix"
    f1_acquire_lock || return 1
    f1_cleanup_armed='true'
    f1_state_py init || return 1
    f1_create_owned_dir "$f1_work_dir" work || return 1
    f1_create_owned_dir "$f1_site_dir" site || return 1
    mkdir -p "$f1_site_dir/wp-content/mu-plugins" || return 1
    local mu_leaf="$f1_site_dir/wp-content/mu-plugins/requirement-missing-adapter.php"
    printf 'MU-OWNED\n' > "$mu_leaf" || return 1
    f1_state_record_file "$mu_leaf" || return 1
    printf 'FOREIGN-SITE\n' > "$f1_site_dir/foreign-site-sentinel.txt" || return 1
    mv "$mu_leaf" "$pix/orig-mu.php" || return 1
    printf 'FOREIGN-MU\n' > "$mu_leaf" || return 1
    rc=0
    f1_cleanup_run || rc=$?
    [[ "$rc" -ne 0 && "$f1_cleanup_ok" == 'false' ]] || return 1
    [[ -d "$f1_site_dir" && ! -L "$f1_site_dir" ]] || return 1
    grep -qx 'FOREIGN-MU' "$mu_leaf" || return 1
    grep -qx 'FOREIGN-SITE' "$f1_site_dir/foreign-site-sentinel.txt" || return 1
    grep -qx 'MU-OWNED' "$pix/orig-mu.php" || return 1
    [[ -f "$f1_state_file" && ! -L "$f1_state_file" ]] || return 1
    exec 9>&-
    f1_lock_held='false'
    # (x) rmtree_at descriptor-bound identity check exercised directly:
    # wrong top-level and child-level identities refuse before listing or
    # deletion, the correct identity removes the tree, and the required
    # expected_id argument rejects arity 2 and None.
    local px="$sandbox/direct-rmtree-at"
    mkdir -p "$px" || return 1
    python3 - "$0" "$px" <<'PY' || return 1
import os
import stat  # noqa: F401  (available to the extracted function)
import sys

script_path, base = sys.argv[1], sys.argv[2]
with open(script_path, encoding='utf-8') as handle:
    source = handle.read()
start = source.index('def rmtree_at(pfd, name, expected_id):')
end = source.index('def state_parent_identity(')
namespace = {'os': os, 'stat': stat, 'sys': sys}
exec(compile(source[start:end], 'extracted-rmtree-at', 'exec'), namespace)
rmtree_at = namespace['rmtree_at']


def write(path, text):
    with open(path, 'w', encoding='utf-8') as handle:
        handle.write(text + '\n')


def read(path):
    with open(path, encoding='utf-8') as handle:
        return handle.read()


def require(condition, message):
    if not condition:
        raise SystemExit(message)


top = os.path.join(base, 'top')
os.mkdir(top)
write(os.path.join(top, 'marker.txt'), 'FOREIGN-TOP')
write(os.path.join(top, 'second.txt'), 'FOREIGN-SECOND')
other = os.path.join(base, 'other')
os.mkdir(other)
ost = os.lstat(other)
pfd = os.open(base, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
try:
    try:
        rmtree_at(pfd, 'top', [ost.st_dev, ost.st_ino])
    except SystemExit as exc:
        require(exc.code not in (0, None), 'wrong top identity exited 0')
    else:
        raise SystemExit('rmtree_at accepted wrong top identity')
finally:
    os.close(pfd)
require(os.path.isdir(top), 'top directory was removed despite wrong identity')
require(read(os.path.join(top, 'marker.txt')) == 'FOREIGN-TOP\n', 'top marker changed')
require(read(os.path.join(top, 'second.txt')) == 'FOREIGN-SECOND\n', 'top second changed')

outer = os.path.join(base, 'outer')
os.mkdir(outer)
inner = os.path.join(outer, 'inner')
os.mkdir(inner)
write(os.path.join(inner, 'foreign.txt'), 'FOREIGN-INNER')
write(os.path.join(outer, 'sibling.txt'), 'SIBLING')
pfd = os.open(outer, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
try:
    ist = os.stat('inner', dir_fd=pfd, follow_symlinks=False)
    try:
        rmtree_at(pfd, 'inner', [ist.st_dev, ist.st_ino + 1])
    except SystemExit as exc:
        require(exc.code not in (0, None), 'wrong child identity exited 0')
    else:
        raise SystemExit('rmtree_at accepted wrong child identity')
finally:
    os.close(pfd)
require(os.path.isdir(inner), 'child directory was removed despite wrong identity')
require(read(os.path.join(inner, 'foreign.txt')) == 'FOREIGN-INNER\n', 'child marker changed')
require(read(os.path.join(outer, 'sibling.txt')) == 'SIBLING\n', 'sibling changed')

positive = os.path.join(base, 'positive')
os.mkdir(positive)
os.mkdir(os.path.join(positive, 'deep'))
write(os.path.join(positive, 'deep', 'file.txt'), 'OWNED')
pfd = os.open(base, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
try:
    pst = os.stat('positive', dir_fd=pfd, follow_symlinks=False)
    rmtree_at(pfd, 'positive', [pst.st_dev, pst.st_ino])
finally:
    os.close(pfd)
require(not os.path.exists(positive), 'positive control tree was not removed')

pfd = os.open(base, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
try:
    try:
        rmtree_at(pfd, 'top')
    except TypeError:
        pass
    else:
        raise SystemExit('rmtree_at accepted two arguments')
    try:
        rmtree_at(pfd, 'top', None)
    except (SystemExit, ValueError, TypeError) as exc:
        if isinstance(exc, SystemExit):
            require(exc.code not in (0, None), 'None identity exited 0')
    else:
        raise SystemExit('rmtree_at accepted None identity')
finally:
    os.close(pfd)
require(os.path.isdir(top), 'top directory was touched by invalid identity calls')
require(read(os.path.join(top, 'marker.txt')) == 'FOREIGN-TOP\n', 'top marker touched')


class SwapOs:
    """Delegate to os; swap the directory name when the marker is unlinked."""

    def __init__(self, target, aside, replacement):
        self.target = target
        self.aside = aside
        self.replacement = replacement
        self.replacement_id = None

    def __getattr__(self, attribute):
        return getattr(os, attribute)

    def unlink(self, entry, *args, **kwargs):
        os.unlink(entry, *args, **kwargs)
        if entry != 'swap-marker.txt':
            return
        os.rename(self.target, self.aside)
        if self.replacement == 'absent':
            return
        os.mkdir(self.target)
        if self.replacement == 'marked':
            write(os.path.join(self.target, 'foreign.txt'), 'FOREIGN-B')
        rst = os.lstat(self.target)
        self.replacement_id = (rst.st_dev, rst.st_ino)


# Replacement after the entry check and before the final rmdir. The empty
# replacement is the decisive one: a bare rmdir would delete it silently.
for replacement in ('empty', 'marked', 'absent'):
    name = 'swap-' + replacement
    target = os.path.join(base, name)
    aside = os.path.join(base, name + '-aside')
    os.mkdir(target)
    write(os.path.join(target, 'swap-marker.txt'), 'OWNED')
    proxy = SwapOs(target, aside, replacement)
    swapped = {'os': proxy, 'stat': stat, 'sys': sys}
    exec(compile(source[start:end], 'extracted-rmtree-at', 'exec'), swapped)
    tst = os.lstat(target)
    genuine_id = (tst.st_dev, tst.st_ino)
    code = 0
    pfd = os.open(base, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    try:
        swapped['rmtree_at'](pfd, name, list(genuine_id))
    except SystemExit as exc:
        code = exc.code
    finally:
        os.close(pfd)
    ast = os.lstat(aside)
    require((ast.st_dev, ast.st_ino) == genuine_id, replacement + ': swap did not happen')
    if replacement == 'absent':
        require(code == 0, 'already absent directory was not idempotent')
        continue
    require(code == 1, replacement + ': post-traversal swap was not refused')
    require(os.path.isdir(target), replacement + ': replacement directory was deleted')
    nst = os.lstat(target)
    require((nst.st_dev, nst.st_ino) == proxy.replacement_id, replacement + ': replacement changed')
    if replacement == 'marked':
        require(read(os.path.join(target, 'foreign.txt')) == 'FOREIGN-B\n', 'replacement marker changed')
PY
    # (xi) owned dist replaced by a fresh empty real directory: removed only
    # when still the recorded inode, so the replacement survives and cleanup
    # fails with state kept.
    local pxi="$sandbox/r5-empty-dist-replacement"
    f1_case_env "$pxi"
    f1_acquire_lock || return 1
    f1_cleanup_armed='true'
    f1_state_py init || return 1
    f1_create_owned_dir "$f1_work_dir" work || return 1
    f1_create_owned_dir "$f1_dist_dir" dist || return 1
    mv "$f1_dist_dir" "$pxi/dist-orig-aside" || return 1
    mkdir "$f1_dist_dir" || return 1
    rc=0
    f1_cleanup_run || rc=$?
    [[ "$rc" -ne 0 && "$f1_cleanup_ok" == 'false' ]] || return 1
    [[ -d "$f1_dist_dir" && ! -L "$f1_dist_dir" ]] || return 1
    [[ -d "$pxi/dist-orig-aside" && ! -L "$pxi/dist-orig-aside" ]] || return 1
    [[ -f "$f1_state_file" && ! -L "$f1_state_file" ]] || return 1
    exec 9>&-
    f1_lock_held='false'
    # (xii-a) verify_failed already set by a refused leaf file plus a
    # replaced empty dist: the replacement empty dist is still kept by the
    # remove_empty_dir identity check.
    local pxii_a="$sandbox/r5-verify-failed-replaced-dist"
    f1_case_env "$pxii_a"
    f1_acquire_lock || return 1
    f1_cleanup_armed='true'
    f1_state_py init || return 1
    f1_create_owned_dir "$f1_work_dir" work || return 1
    f1_create_owned_dir "$f1_dist_dir" dist || return 1
    printf 'PROBE-OWNED\n' > "$f1_work_dir/notice-probe.php" || return 1
    f1_state_record_file "$f1_work_dir/notice-probe.php" || return 1
    mv "$f1_work_dir/notice-probe.php" "$pxii_a/orig-probe.php" || return 1
    printf 'FOREIGN-PROBE\n' > "$f1_work_dir/notice-probe.php" || return 1
    mv "$f1_dist_dir" "$pxii_a/dist-orig-aside" || return 1
    mkdir "$f1_dist_dir" || return 1
    rc=0
    f1_cleanup_run || rc=$?
    [[ "$rc" -ne 0 && "$f1_cleanup_ok" == 'false' ]] || return 1
    [[ -d "$f1_dist_dir" && ! -L "$f1_dist_dir" ]] || return 1
    [[ -d "$pxii_a/dist-orig-aside" && ! -L "$pxii_a/dist-orig-aside" ]] || return 1
    grep -qx 'FOREIGN-PROBE' "$f1_work_dir/notice-probe.php" || return 1
    [[ -f "$f1_state_file" && ! -L "$f1_state_file" ]] || return 1
    exec 9>&-
    f1_lock_held='false'
    # (xii-b) owned dist replaced by a symlink to a foreign directory: the
    # non-following stat sees a non-directory and refuses without rmdir, so
    # the symlink and the foreign target sentinel survive.
    local pxii_b="$sandbox/r5-symlink-dist-swap" foreign_dist="$sandbox/r5-symlink-dist-swap/foreign-dist-target"
    f1_case_env "$pxii_b"
    f1_acquire_lock || return 1
    f1_cleanup_armed='true'
    f1_state_py init || return 1
    f1_create_owned_dir "$f1_work_dir" work || return 1
    f1_create_owned_dir "$f1_dist_dir" dist || return 1
    mv "$f1_dist_dir" "$pxii_b/dist-orig-aside" || return 1
    mkdir "$foreign_dist" || return 1
    printf 'FOREIGN-TARGET\n' > "$foreign_dist/sentinel.txt" || return 1
    ln -s "$foreign_dist" "$f1_dist_dir" || return 1
    rc=0
    f1_cleanup_run || rc=$?
    [[ "$rc" -ne 0 && "$f1_cleanup_ok" == 'false' ]] || return 1
    [[ -L "$f1_dist_dir" ]] || return 1
    grep -qx 'FOREIGN-TARGET' "$foreign_dist/sentinel.txt" || return 1
    [[ -d "$foreign_dist" && ! -L "$foreign_dist" ]] || return 1
    [[ -f "$f1_state_file" && ! -L "$f1_state_file" ]] || return 1
    exec 9>&-
    f1_lock_held='false'
    # (xiii) hard-link leaf substitution: a replacement regular file with a
    # different inode (same as a foreign hard link) is refused by the leaf
    # inode check in both unlink_file and full cleanup; a hard link to the
    # genuine owned inode stays harmless.
    local pxiii="$sandbox/r5-hardlink-leaf-substitution"
    f1_case_env "$pxiii"
    f1_acquire_lock || return 1
    f1_cleanup_armed='true'
    f1_state_py init || return 1
    f1_create_owned_dir "$f1_work_dir" work || return 1
    printf 'OWNED-ORIG\n' > "$f1_work_dir/notice-probe.php" || return 1
    f1_state_record_file "$f1_work_dir/notice-probe.php" || return 1
    mv "$f1_work_dir/notice-probe.php" "$pxiii/moved-orig.php" || return 1
    printf 'FOREIGN-HL\n' > "$pxiii/foreign-hl" || return 1
    ln "$pxiii/foreign-hl" "$f1_work_dir/notice-probe.php" || return 1
    local hl_pid hl_rc=0
    hl_pid="$(f1_state_py get_parent_id "$f1_work_dir/notice-probe.php" 2>/dev/null || true)"
    [[ -n "$hl_pid" ]] || return 1
    f1_state_py unlink_file "$f1_work_dir/notice-probe.php" "$hl_pid" || hl_rc=$?
    [[ "$hl_rc" -ne 0 ]] || return 1
    grep -qx 'FOREIGN-HL' "$f1_work_dir/notice-probe.php" || return 1
    [[ "$(stat -c '%i' "$f1_work_dir/notice-probe.php")" == "$(stat -c '%i' "$pxiii/foreign-hl")" ]] || return 1
    rc=0
    f1_cleanup_run || rc=$?
    [[ "$rc" -ne 0 && "$f1_cleanup_ok" == 'false' ]] || return 1
    [[ -f "$f1_work_dir/notice-probe.php" && ! -L "$f1_work_dir/notice-probe.php" ]] || return 1
    grep -qx 'FOREIGN-HL' "$f1_work_dir/notice-probe.php" || return 1
    grep -qx 'FOREIGN-HL' "$pxiii/foreign-hl" || return 1
    grep -qx 'OWNED-ORIG' "$pxiii/moved-orig.php" || return 1
    [[ -f "$f1_state_file" && ! -L "$f1_state_file" ]] || return 1
    exec 9>&-
    f1_lock_held='false'
    # Positive: a hard link to the genuine owned inode keeps the same inode
    # and still cleans up normally; the external alias is unowned and stays.
    local pxiii_pos="$sandbox/r5-hardlink-owned-positive"
    f1_case_env "$pxiii_pos"
    f1_acquire_lock || return 1
    f1_cleanup_armed='true'
    f1_state_py init || return 1
    f1_create_owned_dir "$f1_work_dir" work || return 1
    printf 'OWNED-SAME-INODE\n' > "$f1_work_dir/notice-probe.php" || return 1
    f1_state_record_file "$f1_work_dir/notice-probe.php" || return 1
    ln "$f1_work_dir/notice-probe.php" "$pxiii_pos/alias-link" || return 1
    f1_cleanup_run || return 1
    [[ "$f1_cleanup_ok" == 'true' ]] || return 1
    [[ ! -e "$f1_work_dir" && ! -e "$f1_zip_path" ]] || return 1
    [[ ! -e "$f1_state_file" && ! -L "$f1_state_file" ]] || return 1
    grep -qx 'OWNED-SAME-INODE' "$pxiii_pos/alias-link" || return 1
    exec 9>&-
    f1_lock_held='false'
    # (xiv) owned work replaced by an empty foreign directory during the
    # traversal, after the entry identity check: the production Python runs
    # unmodified behind a test-only prelude that swaps the directory when a
    # marker is unlinked. The replacement and the ownership state survive.
    local pxiv="$sandbox/r6-post-traversal-swap" swap_prelude swap_genuine
    swap_prelude="$(cat <<'PY'
import os as swap_os

swap_real_unlink = swap_os.unlink


def swap_unlink(entry, *args, **kwargs):
    swap_real_unlink(entry, *args, **kwargs)
    if entry == 'swap-marker.txt':
        swap_os.rename(swap_os.environ['F1_ST_SWAP_DIR'], swap_os.environ['F1_ST_SWAP_ASIDE'])
        swap_os.mkdir(swap_os.environ['F1_ST_SWAP_DIR'])


swap_os.unlink = swap_unlink
PY
)"
    f1_case_env "$pxiv"
    f1_acquire_lock || return 1
    f1_cleanup_armed='true'
    f1_state_py init || return 1
    f1_create_owned_dir "$f1_work_dir" work || return 1
    mkdir "$f1_work_dir/deep" || return 1
    printf 'OWNED\n' > "$f1_work_dir/deep/swap-marker.txt" || return 1
    printf 'OWNED\n' > "$f1_work_dir/other.txt" || return 1
    swap_genuine="$(stat -c '%d:%i' "$f1_work_dir")" || return 1
    (
      python3() {
        if [[ "${F1_STATE_MODE:-}" == 'remove_dir' ]]; then
          { printf '%s\n' "$swap_prelude"; cat; } \
            | F1_ST_SWAP_DIR="$f1_work_dir" F1_ST_SWAP_ASIDE="$pxiv/work-orig-aside" command python3 -
        else
          command python3 "$@"
        fi
      }
      rc=0
      f1_cleanup_run || rc=$?
      [[ "$rc" -ne 0 && "$f1_cleanup_ok" == 'false' ]] || exit 1
    ) || return 1
    [[ "$(stat -c '%d:%i' "$pxiv/work-orig-aside")" == "$swap_genuine" ]] || return 1
    [[ -d "$f1_work_dir" && ! -L "$f1_work_dir" ]] || return 1
    [[ "$(stat -c '%d:%i' "$f1_work_dir")" != "$swap_genuine" ]] || return 1
    [[ -f "$f1_state_file" && ! -L "$f1_state_file" ]] || return 1
    exec 9>&-
    f1_lock_held='false'
    # (xv) a failed ledger list read refuses cleanup instead of looking like
    # an empty list; without the owned_files list no directory is removed.
    local pxv failed_list
    f1_st_refuses_failed_list() (
      failed_list="$1"
      eval "$(declare -f f1_state_py | sed '1s/^f1_state_py/f1_state_py_real/')"
      f1_state_py() {
        if [[ "$1" == 'get_list' && "${2:-}" == "$failed_list" ]]; then
          return 1
        fi
        f1_state_py_real "$@"
      }
      rc=0
      f1_cleanup_run || rc=$?
      [[ "$rc" -ne 0 && "$f1_cleanup_ok" == 'false' ]]
    )
    for failed_list in owned_files owned_dirs owned_tables; do
      pxv="$sandbox/r6-get-list-failure-$failed_list"
      f1_case_env "$pxv"
      f1_acquire_lock || return 1
      f1_cleanup_armed='true'
      f1_state_py init || return 1
      f1_create_owned_dir "$f1_work_dir" work || return 1
      f1_create_owned_dir "$f1_dist_dir" dist || return 1
      printf 'LEDGERED\n' > "$f1_work_dir/notice-probe.php" || return 1
      f1_state_record_file "$f1_work_dir/notice-probe.php" || return 1
      f1_st_refuses_failed_list "$failed_list" || return 1
      [[ -f "$f1_state_file" && ! -L "$f1_state_file" ]] || return 1
      if [[ "$failed_list" == 'owned_files' ]]; then
        grep -qx 'LEDGERED' "$f1_work_dir/notice-probe.php" || return 1
      fi
      if [[ "$failed_list" != 'owned_tables' ]]; then
        [[ -d "$f1_work_dir" && ! -L "$f1_work_dir" ]] || return 1
        [[ -d "$f1_dist_dir" && ! -L "$f1_dist_dir" ]] || return 1
      fi
      exec 9>&-
      f1_lock_held='false'
    done
    # With only an owned dist in the ledger no other post-cleanup check can
    # fail, so the refusal must come from the failed owned_dirs read itself.
    f1_case_env "$sandbox/r6-get-list-failure-dist-only"
    f1_acquire_lock || return 1
    f1_cleanup_armed='true'
    f1_state_py init || return 1
    f1_create_owned_dir "$f1_dist_dir" dist || return 1
    f1_st_refuses_failed_list owned_dirs || return 1
    [[ -d "$f1_dist_dir" && ! -L "$f1_dist_dir" ]] || return 1
    [[ -f "$f1_state_file" && ! -L "$f1_state_file" ]] || return 1
    exec 9>&-
    f1_lock_held='false'
    # (xvi) foreign objects that appear at ledgered paths while cleanup runs
    # survive and refuse completion. Variants 1-3, 5 and 6 inject at the
    # owned_dirs read, after the owned files were unlinked and before any
    # directory is removed. Variant 4 injects at the unexplained_ever_detected
    # read, the first call after the target absence loop and before close_state.
    f1_st_refuses_injection() (
      local inject_mode="$1" inject_key="$2" inject_command="$3"
      eval "$(declare -f f1_state_py | sed '1s/^f1_state_py/f1_state_py_real/')"
      f1_state_py() {
        if [[ "$1" == "$inject_mode" && "${2:-}" == "$inject_key" ]]; then
          "$inject_command" || return 1
        fi
        f1_state_py_real "$@"
      }
      rc=0
      f1_cleanup_run || rc=$?
      [[ "$rc" -ne 0 && "$f1_cleanup_ok" == 'false' ]]
    )
    f1_st_inject_file() {
      printf 'FOREIGN-REPLACED-LEAF\n' > "$f1_work_dir/notice-probe.php"
    }
    f1_st_inject_directory() {
      mkdir "$f1_work_dir/notice-probe.php" \
        && printf 'FOREIGN-INNER\n' > "$f1_work_dir/notice-probe.php/foreign-inner.txt"
    }
    f1_st_inject_renamed_parent() {
      mv "$f1_site_dir/wp-content/mu-plugins" "$f1_site_dir/wp-content/mu-hold" \
        && printf 'FOREIGN-MU-MOVED\n' > "$f1_site_dir/wp-content/mu-hold/requirement-missing-adapter.php"
    }
    f1_st_inject_after_check() {
      mkdir "$f1_site_dir" \
        && printf 'FOREIGN-AFTER-CHECK\n' > "$f1_site_dir/foreign-after-check.txt"
    }
    f1_st_inject_replaced_parent() {
      mkdir -p "$sandbox/r8-outside-hold" \
        && mv "$f1_site_dir/wp-content/mu-plugins" "$sandbox/r8-outside-hold/mu-orig" \
        && mkdir "$f1_site_dir/wp-content/mu-plugins" \
        && printf 'FOREIGN-REPLACED-PARENT\n' > "$f1_site_dir/wp-content/mu-plugins/requirement-missing-adapter.php"
    }
    local occupant genuine_id
    # Variants 1 and 2: a file or a directory at the ledgered probe path.
    for occupant in file directory; do
      f1_case_env "$sandbox/r7-ledgered-path-$occupant"
      f1_acquire_lock || return 1
      f1_cleanup_armed='true'
      f1_state_py init || return 1
      f1_create_owned_dir "$f1_work_dir" work || return 1
      printf 'LEDGERED\n' > "$f1_work_dir/notice-probe.php" || return 1
      f1_state_record_file "$f1_work_dir/notice-probe.php" || return 1
      genuine_id="$(stat -c '%d:%i' "$f1_work_dir")" || return 1
      f1_st_refuses_injection get_list owned_dirs "f1_st_inject_$occupant" || return 1
      if [[ "$occupant" == 'file' ]]; then
        [[ -f "$f1_work_dir/notice-probe.php" && ! -L "$f1_work_dir/notice-probe.php" ]] || return 1
        grep -qx 'FOREIGN-REPLACED-LEAF' "$f1_work_dir/notice-probe.php" || return 1
      else
        [[ -d "$f1_work_dir/notice-probe.php" && ! -L "$f1_work_dir/notice-probe.php" ]] || return 1
        grep -qx 'FOREIGN-INNER' "$f1_work_dir/notice-probe.php/foreign-inner.txt" || return 1
      fi
      [[ -d "$f1_work_dir" && ! -L "$f1_work_dir" ]] || return 1
      [[ "$(stat -c '%d:%i' "$f1_work_dir")" == "$genuine_id" ]] || return 1
      [[ -f "$f1_state_file" && ! -L "$f1_state_file" ]] || return 1
      exec 9>&-
      f1_lock_held='false'
    done
    # Variant 3: the MU fixture is unlinked early but stays in the ledger, as
    # in a real run. Its parent is then renamed inside the owned site, so only
    # the recorded parent inode still identifies the protected name.
    f1_case_env "$sandbox/r7-renamed-mu-parent"
    f1_acquire_lock || return 1
    f1_cleanup_armed='true'
    f1_state_py init || return 1
    f1_create_owned_dir "$f1_site_dir" site || return 1
    mkdir -p "$f1_site_dir/wp-content/mu-plugins" || return 1
    local mu_early="$f1_site_dir/wp-content/mu-plugins/requirement-missing-adapter.php" mu_early_pid
    local mu_hold="$f1_site_dir/wp-content/mu-hold"
    printf 'OWNED-MU\n' > "$mu_early" || return 1
    f1_state_record_file "$mu_early" || return 1
    mu_early_pid="$(f1_state_py get_parent_id "$mu_early")" || return 1
    f1_state_py unlink_file "$mu_early" "$mu_early_pid" || return 1
    [[ ! -e "$mu_early" && "$(f1_state_py get_list owned_files)" == "$mu_early" ]] || return 1
    genuine_id="$(stat -c '%d:%i' "$f1_site_dir")" || return 1
    f1_st_refuses_injection get_list owned_dirs f1_st_inject_renamed_parent || return 1
    [[ -d "$mu_hold" && ! -L "$mu_hold" ]] || return 1
    [[ "$(stat -c '%d:%i' "$mu_hold")" == "$mu_early_pid" ]] || return 1
    grep -qx 'FOREIGN-MU-MOVED' "$mu_hold/requirement-missing-adapter.php" || return 1
    [[ -d "$f1_site_dir" && ! -L "$f1_site_dir" ]] || return 1
    [[ "$(stat -c '%d:%i' "$f1_site_dir")" == "$genuine_id" ]] || return 1
    [[ -f "$f1_state_file" && ! -L "$f1_state_file" ]] || return 1
    exec 9>&-
    f1_lock_held='false'
    # Variant 4: a foreign site directory created after the absence loop. All
    # earlier checks passed, so only the close_state recheck can refuse.
    f1_case_env "$sandbox/r7-target-after-check"
    f1_acquire_lock || return 1
    f1_cleanup_armed='true'
    f1_state_py init || return 1
    f1_create_owned_dir "$f1_work_dir" work || return 1
    f1_create_owned_dir "$f1_site_dir" site || return 1
    f1_st_refuses_injection get_flag unexplained_ever_detected f1_st_inject_after_check || return 1
    [[ ! -e "$f1_work_dir" && ! -L "$f1_work_dir" ]] || return 1
    [[ -d "$f1_site_dir" && ! -L "$f1_site_dir" ]] || return 1
    grep -qx 'FOREIGN-AFTER-CHECK' "$f1_site_dir/foreign-after-check.txt" || return 1
    [[ -f "$f1_state_file" && ! -L "$f1_state_file" ]] || return 1
    exec 9>&-
    f1_lock_held='false'
    # Variants 5 and 6: the MU parent is moved outside the site and a foreign
    # directory takes its path, so its inode was never recorded and only the
    # recorded path identifies the protected name. In variant 5 the first
    # cleanup pass unlinks the fixture; in variant 6 it was unlinked early, as
    # in a real run, so the pass finds it absent.
    local mu_case mu_file mu_parent_pid mu_replacement
    local mu_outside="$sandbox/r8-outside-hold"
    for mu_case in r8-replaced-mu-parent r8-replaced-mu-parent-early; do
      f1_case_env "$sandbox/$mu_case"
      f1_acquire_lock || return 1
      f1_cleanup_armed='true'
      f1_state_py init || return 1
      f1_create_owned_dir "$f1_work_dir" work || return 1
      f1_create_owned_dir "$f1_site_dir" site || return 1
      mkdir -p "$f1_site_dir/wp-content/mu-plugins" || return 1
      mu_file="$f1_site_dir/wp-content/mu-plugins/requirement-missing-adapter.php"
      printf 'OWNED-MU\n' > "$mu_file" || return 1
      f1_state_record_file "$mu_file" || return 1
      genuine_id="$(stat -c '%d:%i' "$f1_site_dir")" || return 1
      mu_parent_pid="$(f1_state_py get_parent_id "$mu_file")" || return 1
      if [[ "$mu_case" == *-early ]]; then
        f1_state_py unlink_file "$mu_file" "$mu_parent_pid" || return 1
        [[ ! -e "$mu_file" && ! -L "$mu_file" ]] || return 1
      fi
      f1_st_refuses_injection get_list owned_dirs f1_st_inject_replaced_parent || return 1
      [[ -f "$mu_file" && ! -L "$mu_file" ]] || return 1
      grep -qx 'FOREIGN-REPLACED-PARENT' "$mu_file" || return 1
      mu_replacement="$(stat -c '%d:%i' "$f1_site_dir/wp-content/mu-plugins")" || return 1
      [[ "${mu_replacement#*:}" != "${mu_parent_pid#*:}" ]] || return 1
      [[ -d "$mu_outside/mu-orig" && ! -L "$mu_outside/mu-orig" ]] || return 1
      [[ "$(stat -c '%d:%i' "$mu_outside/mu-orig")" == "$mu_parent_pid" ]] || return 1
      [[ ! -e "$mu_outside/mu-orig/requirement-missing-adapter.php" ]] || return 1
      [[ -d "$f1_site_dir" && ! -L "$f1_site_dir" ]] || return 1
      [[ "$(stat -c '%d:%i' "$f1_site_dir")" == "$genuine_id" ]] || return 1
      [[ -f "$f1_state_file" && ! -L "$f1_state_file" ]] || return 1
      # Free the shared hold path for the next variant.
      mv "$mu_outside" "$sandbox/$mu_case-outside" || return 1
      exec 9>&-
      f1_lock_held='false'
    done
  }

  f1_self_case 'f1_preflight_refuses_existing_table' f1_st_case_a1
  f1_self_case 'f1_preflight_refuses_occupied_site' f1_st_case_a2
  f1_self_case 'f1_preflight_refuses_occupied_archive_and_symlink' f1_st_case_b
  f1_self_case 'f1_lock_contention_refuses_second' f1_st_case_c
  f1_self_case 'f1_denied_first_creation' f1_st_case_d1
  f1_self_case 'f1_denied_second_creation' f1_st_case_d2
  f1_self_case 'f1_sigterm_cleans_owned_only' f1_st_case_e
  f1_self_case 'f1_preflight_query_failure_refuses' f1_st_case_f
  f1_self_case 'f1_unexpected_table_sticky_preserved' f1_st_case_f2
  f1_self_case 'f1_phase_disallowed_permanent' f1_st_case_f3
  f1_self_case 'f1_clean_run_ok' f1_st_case_g
  f1_self_case 'f1_failed_cleanup_preserves_state' f1_st_case_f4
  f1_self_case 'f1_late1a_success' f1_st_late1a
  f1_self_case 'f1_late1b_partial_failure' f1_st_late1b
  f1_self_case 'f1_late1c_other_suffix' f1_st_late1c
  f1_self_case 'late_dist_sentinel' f1_st_late_dist_sentinel
  printf 'run-requirement-cases self-test: %s passed, %s failed.\n' "$passed" "$failed"
  [[ "$failed" -eq 0 ]]
}

f1_run_self_test() {
  [[ $# -eq 0 ]] || { printf 'Usage: run-requirement-cases.sh --self-test\n' >&2; exit 2; }
  local tool
  for tool in bash python3 php; do
    if ! command -v "$tool" >/dev/null 2>&1 || [[ ! -x "$(command -v "$tool")" ]]; then
      printf 'self-test requires executable %s\n' "$tool" >&2
      exit 3
    fi
  done
  local sandbox
  sandbox="$(mktemp -d)" || exit 3
  chmod 0700 "$sandbox"
  trap 'rm -rf -- "$sandbox"' EXIT INT TERM
  local rc=0
  f1_self_test_run "$sandbox" || rc=$?
  exit "$rc"
}

case "${1:-}" in
  --self-test)
    if [[ $# -ne 1 ]]; then
      printf 'Usage: run-requirement-cases.sh --self-test\n' >&2
      exit 2
    fi
    f1_run_self_test
    ;;
  '')
    ;;
  *)
    printf 'Usage: run-requirement-cases.sh\n' >&2
    exit 2
    ;;
esac

[[ "${XNETVN_RTL:-}" == '1' ]] || { printf 'Remote lab required.\n' >&2; exit 2; }
if [[ $# -eq 0 ]]; then
  cd /work
  f1_run_main
else
  printf 'Usage: run-requirement-cases.sh\n' >&2
  exit 2
fi
