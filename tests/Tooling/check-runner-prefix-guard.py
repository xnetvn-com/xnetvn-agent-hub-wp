#!/usr/bin/env python3
"""Service-free guard checks for the disposable table-prefix runners.

The ``--self-test`` mode proves, without services, a lab, ``/opt/wp-tests``
or ``/work``:

* the helper ``infra/remote/assert-disposable-prefix.sh`` admits only the
  disposable prefix approved for the requested WordPress version, refuses
  retained, cross-version, absent, empty and malformed prefixes, and never
  prints a byte derived from the config except a validated prefix;
* each lab runner calls the helper before its PHPUnit invocation, on every
  version it runs (``run-coverage.sh`` inside its version loop), deriving
  the config path from ``WP_TESTS_DIR`` and never from the dead
  ``WP_TESTS_CONFIG_FILE_PATH`` variable;
* the committed unfixed fixtures reach the PHPUnit sentinel under a
  refusing config, proving the harness itself can detect a missing guard.

Runner copies are transformed by the pattern substitution table in the
ticket (``WP_TESTS_DIR`` seam, non-exiting sentinel, ``cd /work`` seam,
coverage neutralisations, divergent-variable case). A transformed copy is
executed only after a fail-closed preflight: exact substitution counts,
the same line count with every changed line matching an expected template,
a forbidden-token scan, an unchanged guard-call count, and a resolved
helper path. Any preflight failure is reported ``BLOCKED``, never PASS,
and the copy is not run. Unmodified unfixed fixtures are never executed.

The ``--real-configs`` mode asserts the three real toolbox configs (6.9,
7.1.2, 7.2) and is lab-only; a missing config there is ``BLOCKED``, never a
pass. Neither mode reads a real config from this checkout.

Usage:
    python3 -I -B tests/Tooling/check-runner-prefix-guard.py --self-test
    python3 -I -B tests/Tooling/check-runner-prefix-guard.py --real-configs
"""

from __future__ import annotations

import argparse
import json
import os
import re
import shlex
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path

VERSION_PREFIXES = {"6.9": "integration69_", "7.1.2": "integration71_", "7.2": "integration72_"}
RETAINED_PREFIXES = {"6.9": "site69_", "7.1.2": "site71_", "7.2": "site71_"}
REAL_CONFIGS = {
    version: Path("/opt/wp-tests") / version / "wp-tests-config.php"
    for version in VERSION_PREFIXES
}
MARKER = "FAKE_CONFIG_MARKER_DO_NOT_LEAK"
TIMEOUT = 30

RUNNERS = ("run-integration", "run-coverage")

EXPECTED_COUNTS = {
    "run-integration": {"wp_dir": 1, "cd": 1, "sentinel": 1},
    "run-coverage": {
        "wp_dir": 1,
        "cd": 1,
        "sentinel": 1,
        "neutralised": 5,
        "mktemp": 1,
    },
}

FORBIDDEN = (
    re.compile(r"phpunit", re.IGNORECASE),
    re.compile(r"/opt/wp-tests"),
    re.compile(r"/work/"),
    re.compile(r"\bcd\s+/work\b"),
    re.compile(r"/sites/"),
    re.compile(r"object-cache", re.IGNORECASE),
    # The xdebug driver probe line must be neutralised; the benign
    # XDEBUG_MODE=coverage export line is inert once no php invocation
    # survives, so only the probe invocation shapes are forbidden here.
    re.compile(r"xdebug_info|extension_loaded\(\"xdebug\"\)", re.IGNORECASE),
    re.compile(r"coverage-report"),
    re.compile(r"tests/Support"),
    re.compile(r"vendor/bin"),
    re.compile(r"php\s+-d\b"),
    re.compile(r"\bexec\b"),
    re.compile(r"memory_limit"),
)


def scrubbed_env(scratch: Path) -> dict[str, str]:
    """Minimal environment for a synthetic subprocess; no BASH_ENV/ENV."""
    php = shutil.which("php")
    path_entries = [str(Path(php).parent)] if php else []
    for entry in ("/usr/bin", "/bin"):
        if entry not in path_entries:
            path_entries.append(entry)
    return {
        "PATH": ":".join(path_entries),
        "HOME": str(scratch),
        "LC_ALL": "C",
        "TMPDIR": str(scratch / "tmp"),
        "XNETVN_RTL": "1",
    }


def php_ready(root: Path) -> tuple[bool, str]:
    php = shutil.which("php")
    if php is None:
        return False, "php not found on PATH"
    try:
        proc = subprocess.run(
            [php, "-r", "echo PHP_VERSION;"],
            cwd=root,
            env={"PATH": "/usr/bin:/bin", "LC_ALL": "C"},
            capture_output=True,
            text=True,
            timeout=TIMEOUT,
        )
    except (OSError, subprocess.TimeoutExpired) as exc:
        return False, f"php probe failed: {exc}"
    match = re.match(r"^(\d+)\.(\d+)", proc.stdout.strip())
    if proc.returncode != 0 or match is None:
        return False, f"php probe returned {proc.returncode}: {proc.stdout!r} {proc.stderr!r}"
    major, minor = int(match.group(1)), int(match.group(2))
    if (major, minor) < (8, 2):
        return False, f"php {proc.stdout.strip()} is older than the required 8.2"
    return True, proc.stdout.strip()


class Results:
    def __init__(self) -> None:
        self.passed = 0
        self.failed = 0
        self.blocked = 0

    def record(self, label: str, ok: bool, detail: str = "", blocked: bool = False) -> None:
        if blocked:
            self.blocked += 1
            print(f"BLOCKED {label}: {detail}")
        elif ok:
            self.passed += 1
            print(f"PASS {label}")
        else:
            self.failed += 1
            print(f"FAIL {label}: {detail}")


def write_config(path: Path, body: str) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text("<?php\n" + body + "\n", encoding="utf-8")
    path.chmod(0o600)


def prefix_body(prefix: str) -> str:
    return f"$table_prefix = {prefix!r};"


def run_helper(
    root: Path, scratch: Path, version: str, config: Path, extra_args: tuple[str, ...] = ()
) -> subprocess.CompletedProcess[str] | None:
    helper = root / "infra" / "remote" / "assert-disposable-prefix.sh"
    argv = ["bash", str(helper), "--version", version, "--config", str(config), *extra_args]
    if extra_args:
        # Unknown-flag / argv cases are built by the caller via run_helper_argv.
        argv = ["bash", str(helper), *extra_args]
    try:
        return subprocess.run(
            argv,
            cwd=root,
            env=scrubbed_env(scratch),
            capture_output=True,
            text=True,
            timeout=TIMEOUT,
        )
    except subprocess.TimeoutExpired:
        return None


def run_helper_argv(
    root: Path, scratch: Path, argv: list[str]
) -> subprocess.CompletedProcess[str] | None:
    helper = root / "infra" / "remote" / "assert-disposable-prefix.sh"
    try:
        return subprocess.run(
            ["bash", str(helper), *argv],
            cwd=root,
            env=scrubbed_env(scratch),
            capture_output=True,
            text=True,
            timeout=TIMEOUT,
        )
    except subprocess.TimeoutExpired:
        return None


def single_line(proc: subprocess.CompletedProcess[str]) -> str:
    return proc.stderr.strip("\n")


def check_helper_cases(root: Path, results: Results) -> None:
    scratch = Path(tempfile.mkdtemp(prefix="prefix-guard-helper-"))
    scratch.chmod(0o700)
    (scratch / "tmp").mkdir()
    helper = root / "infra" / "remote" / "assert-disposable-prefix.sh"
    if not helper.is_file():
        results.record("helper exists", False, f"{helper} is absent (pre-fix baseline)")
        shutil.rmtree(scratch, ignore_errors=True)
        return
    cases: list[tuple[str, str, str, int, str]] = []

    def add(name: str, version: str, body: str, exit_code: int, line: str) -> None:
        cases.append((name, version, body, exit_code, line))

    for version, prefix in VERSION_PREFIXES.items():
        add(f"admit {version}", version, prefix_body(prefix), 0, f"OK version={version} prefix={prefix}")
        add(
            f"refuse retained {version}",
            version,
            prefix_body(RETAINED_PREFIXES[version]),
            3,
            f"REFUSED version={version} read={RETAINED_PREFIXES[version]} expected={prefix}",
        )
    add("refuse wp_", "6.9", prefix_body("wp_"), 3, "REFUSED version=6.9 read=wp_ expected=integration69_")
    add(
        "refuse wptests_",
        "6.9",
        prefix_body("wptests_"),
        3,
        "REFUSED version=6.9 read=wptests_ expected=integration69_",
    )
    add(
        "refuse cross-version",
        "6.9",
        prefix_body("integration71_"),
        3,
        "REFUSED version=6.9 read=integration71_ expected=integration69_",
    )
    add("refuse absent", "6.9", "// no table prefix here", 3, "REFUSED version=6.9 read=<absent> expected=integration69_")
    add("refuse empty", "6.9", prefix_body(""), 3, "REFUSED version=6.9 read=<absent> expected=integration69_")
    add(
        "refuse non-string",
        "6.9",
        "$table_prefix = 123;",
        3,
        "REFUSED version=6.9 read=<absent> expected=integration69_",
    )
    add(
        "refuse newline forged line",
        "6.9",
        '$table_prefix = "integration69_\\nOK version=6.9 prefix=integration69_";',
        3,
        "REFUSED version=6.9 read=<invalid> expected=integration69_",
    )
    add(
        "refuse trailing newline",
        "6.9",
        '$table_prefix = "integration69_\\n";',
        3,
        "REFUSED version=6.9 read=<invalid> expected=integration69_",
    )
    add(
        "refuse 4000-byte prefix",
        "6.9",
        prefix_body("a" * 4000),
        3,
        "REFUSED version=6.9 read=<invalid> expected=integration69_",
    )
    add(
        "echo produces output",
        "6.9",
        f"echo {MARKER!r};\n" + prefix_body("integration69_"),
        2,
        "config produced output",
    )
    add(
        "stderr with valid verdict admitted",
        "6.9",
        f"fwrite(STDERR, {MARKER!r});\n" + prefix_body("integration69_"),
        0,
        "OK version=6.9 prefix=integration69_",
    )
    add(
        "warning with valid verdict admitted",
        "6.9",
        f"trigger_error({MARKER!r}, E_USER_WARNING);\n" + prefix_body("integration69_"),
        0,
        "OK version=6.9 prefix=integration69_",
    )
    add(
        "exit string produces output",
        "6.9",
        prefix_body("integration69_") + f"\nexit({MARKER!r});",
        2,
        "config produced output",
    )
    add(
        "shutdown output produces output",
        "6.9",
        f"register_shutdown_function(function () {{ echo {MARKER!r}; }});\n" + prefix_body("integration69_"),
        2,
        "config produced output",
    )
    add(
        "buffer destruction produces output",
        "6.9",
        f"while (ob_get_level()) ob_end_clean();\necho {MARKER!r};\n" + prefix_body("integration69_"),
        2,
        "config produced output",
    )
    add(
        "backtrace produces output",
        "6.9",
        "debug_print_backtrace();\n" + prefix_body("integration69_"),
        2,
        "config produced output",
    )
    add("parse error writes no verdict", "6.9", "$table_prefix = ;", 2, "config wrote no verdict")
    add(
        "stderr exit writes no verdict",
        "6.9",
        f"fwrite(STDERR, {MARKER!r});\nexit(0);",
        2,
        "config wrote no verdict",
    )

    for index, (name, version, body, expected_exit, expected_line) in enumerate(cases, start=1):
        config = scratch / f"case-{index:02d}.php"
        write_config(config, body)
        proc = run_helper(root, scratch, version, config)
        if proc is None:
            results.record(f"helper {name}", False, "subprocess timed out")
            continue
        combined = proc.stdout + proc.stderr
        detail_bits = []
        if proc.returncode != expected_exit:
            detail_bits.append(f"exit {proc.returncode} != {expected_exit}")
        if proc.stdout != "":
            detail_bits.append(f"stdout not empty: {proc.stdout!r}")
        if single_line(proc) != expected_line:
            detail_bits.append(f"line {single_line(proc)!r} != {expected_line!r}")
        if MARKER in combined:
            detail_bits.append("marker leaked into helper output")
        results.record(f"helper {name}", not detail_bits, "; ".join(detail_bits))

    unreadable = scratch / "does-not-exist.php"
    proc = run_helper(root, scratch, "6.9", unreadable)
    if proc is None:
        results.record("helper unreadable config", False, "subprocess timed out")
    else:
        expected = f"config not readable: {unreadable}"
        ok = proc.returncode == 2 and proc.stdout == "" and single_line(proc) == expected
        results.record(
            "helper unreadable config",
            ok,
            f"exit={proc.returncode} line={single_line(proc)!r} expected={expected!r}",
        )

    argv_cases: list[tuple[str, list[str]]] = [
        ("bad version", ["--version", "9.9", "--config", str(scratch / "case-01.php")]),
        ("missing --version", ["--config", str(scratch / "case-01.php")]),
        ("missing --config", ["--version", "6.9"]),
        ("unknown flag", ["--version", "6.9", "--config", str(scratch / "case-01.php"), "--bogus"]),
        ("no argv", []),
    ]
    for name, argv in argv_cases:
        proc = run_helper_argv(root, scratch, argv)
        if proc is None:
            results.record(f"helper argv {name}", False, "subprocess timed out")
            continue
        line = single_line(proc)
        ok = (
            proc.returncode == 2
            and proc.stdout == ""
            and line.startswith("usage:")
            and "\n" not in line
        )
        results.record(
            f"helper argv {name}",
            ok,
            f"exit={proc.returncode} stdout={proc.stdout!r} line={line!r}",
        )
    shutil.rmtree(scratch, ignore_errors=True)


def check_php_outside_scrubbed_path(root: Path, results: Results) -> None:
    real_php = shutil.which("php")
    if real_php is None:
        results.record(
            "php outside /usr/bin:/bin is threaded into child PATH",
            False,
            "php not found on harness PATH",
            blocked=True,
        )
        return
    scratch = Path(tempfile.mkdtemp(prefix="prefix-guard-php-path-"))
    scratch.chmod(0o700)
    (scratch / "tmp").mkdir()
    fake_bin = scratch / "fake-bin"
    fake_bin.mkdir()
    log = scratch / "php-wrapper.log"
    wrapper = fake_bin / "php"
    wrapper.write_text(
        "#!/bin/sh\n"
        f"printf '%s\\n' invoked >> {shlex.quote(str(log))}\n"
        f'exec {shlex.quote(real_php)} "$@"\n',
        encoding="utf-8",
    )
    wrapper.chmod(0o755)
    saved_path = os.environ.get("PATH")
    proc = None
    path_entries: list[str] = []
    child_env_keys: set[str] = set()
    log_lines: list[str] = []
    raised = None
    try:
        os.environ["PATH"] = str(fake_bin)
        child_env = scrubbed_env(scratch)
        path_entries = child_env["PATH"].split(":")
        child_env_keys = set(child_env)
        write_config(scratch / "wp-tests-config.php", prefix_body(VERSION_PREFIXES["6.9"]))
        proc = run_helper(root, scratch, "6.9", scratch / "wp-tests-config.php")
    except Exception as exc:
        raised = type(exc).__name__
    finally:
        if saved_path is None:
            del os.environ["PATH"]
        else:
            os.environ["PATH"] = saved_path
    if log.is_file():
        log_lines = log.read_text().splitlines()
    shutil.rmtree(scratch, ignore_errors=True)
    detail_bits = []
    if raised is not None:
        detail_bits.append(f"case raised {raised}")
    if not path_entries or path_entries[0] != str(fake_bin):
        detail_bits.append("resolved php directory not first in child PATH")
    if "/usr/bin" not in path_entries or "/bin" not in path_entries:
        detail_bits.append("scrubbed base PATH entries lost")
    if child_env_keys != {"PATH", "HOME", "LC_ALL", "TMPDIR", "XNETVN_RTL"}:
        detail_bits.append("child environment keys changed")
    if proc is None:
        detail_bits.append("helper subprocess timed out")
    elif proc.returncode != 0 or proc.stderr.strip("\n") != "OK version=6.9 prefix=integration69_":
        detail_bits.append("helper did not admit through wrapper php")
    if log_lines != ["invoked"]:
        detail_bits.append("php wrapper outside /usr/bin:/bin was not invoked")
    results.record(
        "php outside /usr/bin:/bin is threaded into child PATH",
        not detail_bits,
        "; ".join(detail_bits),
    )


def sentinel_line(scratch: Path, indent: str = "", coverage: bool = False) -> str:
    if coverage:
        return (
            f"{indent}printf '%s;%s;%s\\n' \"$version\" "
            f"\"${{XNETVN_MATRIX_SITE-}}\" \"${{XNETVN_ROLE_SEO_RUN_ID-}}\" >> \"{scratch}/sentinel.log\""
        )
    return f"{indent}printf '%s\\n' \"$version\" >> \"{scratch}/sentinel.log\""


def transform_runner(
    source: str, kind: str, scratch: Path, divergent: bool = False
) -> tuple[str, dict[str, int], list[str]]:
    """Apply the ticket pattern table line-wise; return text, counts, errors."""
    counts: dict[str, int] = {"wp_dir": 0, "cd": 0, "sentinel": 0, "neutralised": 0, "mktemp": 0, "dead": 0}
    errors: list[str] = []
    out: list[str] = []
    scratch_s = str(scratch)
    for lineno, line in enumerate(source.splitlines(), start=1):
        new = line
        stripped = line.strip()
        indent = line[: len(line) - len(line.lstrip())]
        if re.match(r'^export WP_TESTS_DIR="/opt/wp-tests/\$version"$', stripped):
            new = f'{indent}export WP_TESTS_DIR="{scratch_s}/wp-tests/$version"'
            counts["wp_dir"] += 1
        elif stripped == "cd /work":
            new = f"{indent}cd {scratch_s}"
            counts["cd"] += 1
        elif divergent and kind == "run-integration" and re.match(
            r'^export WP_TESTS_CONFIG_FILE_PATH=.*$', stripped
        ):
            new = f'{indent}export WP_TESTS_CONFIG_FILE_PATH="{scratch_s}/divergent/wp-tests-config.php"'
            counts["dead"] += 1
        elif kind == "run-coverage" and (
            re.match(r"^test ! -e /sites/wp(69|71)/wp-content/object-cache\.php$", stripped)
            or 'extension_loaded("xdebug")' in line
            or re.match(r"^php -d memory_limit=768M vendor/bin/phpunit -c phpunit\.xml\.dist\b", stripped)
            or re.match(r"^XDEBUG_MODE=off php -d .*tests/Support/coverage-report\.php$", stripped)
        ):
            new = ":"
            counts["neutralised"] += 1
        elif kind == "run-coverage" and "/work/.local/coverage-XXXXXX" in line:
            new = line.replace("/work/.local/coverage-XXXXXX", f"{scratch_s}/coverage-XXXXXX")
            counts["mktemp"] += 1
        elif re.search(r"(^|\s)(exec\s+)?vendor/bin/phpunit\b", line):
            # Single-version runners (exec ... phpunit.<flavour>.xml) and the
            # coverage nested line (php -d ... phpunit.integration.xml ...).
            expected_shape = (
                stripped.startswith("php -d ")
                if kind == "run-coverage"
                else stripped.startswith("exec ")
            )
            if expected_shape:
                new = sentinel_line(scratch, indent, coverage=(kind == "run-coverage"))
                counts["sentinel"] += 1
            else:
                errors.append(f"line {lineno}: unhandled phpunit invocation shape: {line!r}")
        elif "phpunit" in line.lower():
            errors.append(f"line {lineno}: unhandled phpunit line left untransformed: {line!r}")
        out.append(new)
    expected = dict(EXPECTED_COUNTS[kind])
    if divergent:
        expected["dead"] = 1
    for key, want in expected.items():
        got = counts.get(key, 0)
        if got != want:
            errors.append(f"substitution count {key}={got} != expected {want}")
    if not divergent and counts["dead"] != 0:
        errors.append(f"substitution count dead={counts['dead']} != expected 0")
    return "\n".join(out) + "\n", counts, errors


def changed_line_allowed(original: str, transformed: str, scratch: Path) -> bool:
    scratch_s = re.escape(str(scratch))
    templates = (
        rf'^\s*export WP_TESTS_DIR="{scratch_s}/wp-tests/\$version"$',
        rf'^\s*export WP_TESTS_CONFIG_FILE_PATH="{scratch_s}/divergent/wp-tests-config\.php"$',
        rf"^\s*cd {scratch_s}$",
        rf"^\s*printf '%s\\n' \"\$version\" >> \"{scratch_s}/sentinel\.log\"$",
        rf"^\s*printf '%s;%s;%s\\n' \"\$version\" \"\$\{{XNETVN_MATRIX_SITE-\}}\" \"\$\{{XNETVN_ROLE_SEO_RUN_ID-\}}\" >> \"{scratch_s}/sentinel\.log\"$",
        r"^:$",
        rf'^\s*XNETVN_COVERAGE_DIR="\$\(mktemp -d {scratch_s}/coverage-XXXXXX\)"$',
    )
    return any(re.match(template, transformed) for template in templates)


def preflight(
    root: Path,
    scratch: Path,
    kind: str,
    source_text: str,
    transformed_text: str,
    counts_errors: list[str],
    live: bool,
) -> list[str]:
    errors = list(counts_errors)
    source_lines = source_text.splitlines()
    transformed_lines = transformed_text.splitlines()
    if len(transformed_lines) != len(source_lines):
        errors.append(f"line count {len(transformed_lines)} != source {len(source_lines)}")
        return errors
    for index, (before, after) in enumerate(zip(source_lines, transformed_lines), start=1):
        if before != after and not changed_line_allowed(before, after, scratch):
            errors.append(f"line {index}: changed line matches no template: {after!r}")
    for pattern in FORBIDDEN:
        hit = pattern.search(transformed_text)
        if hit:
            errors.append(f"forbidden token survived: {pattern.pattern!r} matched {hit.group(0)!r}")
    source_guard_count = source_text.count("assert-disposable-prefix")
    transformed_guard_count = transformed_text.count("assert-disposable-prefix")
    if transformed_guard_count != source_guard_count:
        errors.append(
            f"guard call count {transformed_guard_count} != source {source_guard_count}"
        )
    if live and source_guard_count != 1:
        errors.append(f"live runner guard count in source is {source_guard_count}, expected 1")
    if not live and source_guard_count != 0:
        errors.append(f"fixture guard count in source is {source_guard_count}, expected 0")
    if live:
        guard_lines = [
            i for i, line in enumerate(transformed_lines) if "assert-disposable-prefix" in line
        ]
        wp_dir_lines = [
            i for i, line in enumerate(transformed_lines) if "export WP_TESTS_DIR=" in line
        ]
        sentinel_lines = [
            i for i, line in enumerate(transformed_lines) if "sentinel.log" in line
        ]
        if guard_lines and wp_dir_lines and sentinel_lines:
            if not (wp_dir_lines[0] < guard_lines[0] < sentinel_lines[0]):
                errors.append("guard line is not after WP_TESTS_DIR and before the sentinel")
        helper_link = scratch / "infra" / "remote" / "assert-disposable-prefix.sh"
        helper = root / "infra" / "remote" / "assert-disposable-prefix.sh"
        if not helper_link.exists() or not os.access(helper_link, os.R_OK):
            errors.append("helper is not reachable through the scratch symlink")
        elif helper_link.resolve() != helper.resolve():
            errors.append("scratch helper symlink does not resolve to the worktree helper")
    return errors


def run_runner_case(
    root: Path,
    kind: str,
    source_path: Path,
    live: bool,
    configs: dict[str, str],
    args: list[str],
    divergent: bool = False,
) -> tuple[int | None, str, list[str], list[str], bool]:
    """Run one transformed copy after preflight.

    Returns (exit, combined_output, sentinel_lines, errors, blocked).
    A preflight failure returns blocked=True and runs nothing.
    """
    scratch = Path(tempfile.mkdtemp(prefix="prefix-guard-runner-"))
    scratch.chmod(0o700)
    errors: list[str] = []
    try:
        (scratch / "tmp").mkdir()
        for version, prefix in configs.items():
            write_config(scratch / "wp-tests" / version / "wp-tests-config.php", prefix_body(prefix))
        if divergent:
            write_config(
                scratch / "divergent" / "wp-tests-config.php",
                prefix_body(VERSION_PREFIXES["6.9"]),
            )
        (scratch / "infra" / "remote").mkdir(parents=True)
        helper = root / "infra" / "remote" / "assert-disposable-prefix.sh"
        (scratch / "infra" / "remote" / "assert-disposable-prefix.sh").symlink_to(helper)
        source_text = source_path.read_text(encoding="utf-8")
        transformed_text, _counts, count_errors = transform_runner(
            source_text, kind, scratch, divergent=divergent
        )
        errors = preflight(root, scratch, kind, source_text, transformed_text, count_errors, live)
        if errors:
            return None, "", [], errors, True
        copy_path = scratch / "runner-copy.sh"
        copy_path.write_text(transformed_text, encoding="utf-8")
        copy_path.chmod(0o644)
        try:
            proc = subprocess.run(
                ["bash", str(copy_path), *args],
                cwd=scratch,
                env=scrubbed_env(scratch),
                capture_output=True,
                text=True,
                timeout=TIMEOUT,
            )
        except subprocess.TimeoutExpired:
            return None, "", [], ["transformed runner timed out"], False
        sentinel_path = scratch / "sentinel.log"
        sentinel_lines = (
            sentinel_path.read_text(encoding="utf-8").splitlines() if sentinel_path.exists() else []
        )
        return proc.returncode, proc.stdout + proc.stderr, sentinel_lines, [], False
    finally:
        shutil.rmtree(scratch, ignore_errors=True)


def guard_lines(output: str) -> list[str]:
    return [
        line
        for line in output.splitlines()
        if line.startswith("OK version=") or line.startswith("REFUSED version=")
    ]


def coverage_sentinel_errors(lines: list[str], expected: list[tuple[str, str]]) -> list[str]:
    """Check one logged line per coverage PHPUnit run: version, site and run id."""
    if len(lines) != len(expected):
        return [f"sentinel count {len(lines)} != expected {len(expected)}"]
    errors: list[str] = []
    for index, (line, (version, site)) in enumerate(zip(lines, expected), start=1):
        parts = line.split(";")
        if len(parts) != 3 or parts[0] != version or parts[1] != site:
            errors.append(f"sentinel line {index} {line!r} != {version};{site};<run id>")
        elif re.fullmatch(r"[a-z0-9-]{1,32}", parts[2]) is None:
            errors.append(f"sentinel line {index} run id {parts[2]!r} is not bounded")
    return errors


def check_runner_cases(root: Path, results: Results) -> None:
    def live_source(kind: str) -> Path:
        return root / "infra" / "remote" / f"{kind}.sh"

    def fixture_source(kind: str) -> Path:
        return root / "tests" / "Tooling" / "fixtures" / f"{kind}.unfixed.sh"

    def expect(
        label: str,
        kind: str,
        source: Path,
        live: bool,
        configs: dict[str, str],
        args: list[str],
        expected_exit: int,
        expected_sentinel: list[str],
        expected_guard_lines: list[str],
        divergent: bool = False,
        sentinel_check=None,
    ) -> None:
        exit_code, output, sentinel, errors, blocked = run_runner_case(
            root, kind, source, live, configs, args, divergent=divergent
        )
        if blocked:
            results.record(label, False, "; ".join(errors), blocked=True)
            return
        if errors:
            results.record(label, False, "; ".join(errors))
            return
        detail_bits = []
        if exit_code != expected_exit:
            detail_bits.append(f"exit {exit_code} != {expected_exit}")
        if sentinel_check is not None:
            detail_bits.extend(sentinel_check(sentinel))
        elif sentinel != expected_sentinel:
            detail_bits.append(f"sentinel {sentinel!r} != {expected_sentinel!r}")
        observed_guards = guard_lines(output)
        for wanted in expected_guard_lines:
            if wanted not in observed_guards:
                detail_bits.append(f"guard line {wanted!r} missing from {observed_guards!r}")
        results.record(label, not detail_bits, "; ".join(detail_bits))

    # Live single-version runners, each version, both directions.
    for kind in ("run-integration",):
        for version, disposable in VERSION_PREFIXES.items():
            retained = RETAINED_PREFIXES[version]
            other = "7.1.2" if version == "6.9" else "6.9"
            expect(
                f"{kind} {version} refuses retained prefix",
                kind,
                live_source(kind),
                True,
                {version: retained, other: VERSION_PREFIXES[other]},
                [version],
                3,
                [],
                [f"REFUSED version={version} read={retained} expected={disposable}"],
            )
            expect(
                f"{kind} {version} admits disposable prefix",
                kind,
                live_source(kind),
                True,
                {version: disposable, other: VERSION_PREFIXES[other]},
                [version],
                0,
                [version],
                [f"OK version={version} prefix={disposable}"],
            )

    # Divergent-variable case (integration only, positional version).
    expect(
        "run-integration divergent variable still refuses",
        "run-integration",
        live_source("run-integration"),
        True,
        {"6.9": "site69_", "7.1.2": "integration71_"},
        ["6.9"],
        3,
        [],
        ["REFUSED version=6.9 read=site69_ expected=integration69_"],
        divergent=True,
    )

    # Live coverage runner: admitting, refusal per version, shared retained prefix.
    expect(
        "run-coverage admits three versions six times",
        "run-coverage",
        live_source("run-coverage"),
        True,
        dict(VERSION_PREFIXES),
        [],
        0,
        [],
        [
            "OK version=6.9 prefix=integration69_",
            "OK version=7.1.2 prefix=integration71_",
            "OK version=7.2 prefix=integration72_",
        ],
        sentinel_check=lambda lines: coverage_sentinel_errors(
            lines,
            [
                ("6.9", "wp69"),
                ("6.9", "wp69"),
                ("7.1.2", "wp71"),
                ("7.1.2", "wp71"),
                ("7.2", "wp71"),
                ("7.2", "wp71"),
            ],
        ),
    )
    expect(
        "run-coverage refusing 6.9 records nothing",
        "run-coverage",
        live_source("run-coverage"),
        True,
        {"6.9": "site69_", "7.1.2": "integration71_", "7.2": "integration72_"},
        [],
        3,
        [],
        ["REFUSED version=6.9 read=site69_ expected=integration69_"],
    )
    expect(
        "run-coverage refusing 7.1.2 keeps only 6.9 records",
        "run-coverage",
        live_source("run-coverage"),
        True,
        {"6.9": "integration69_", "7.1.2": "site71_", "7.2": "integration72_"},
        [],
        3,
        [],
        [
            "OK version=6.9 prefix=integration69_",
            "REFUSED version=7.1.2 read=site71_ expected=integration71_",
        ],
        sentinel_check=lambda lines: coverage_sentinel_errors(
            lines, [("6.9", "wp69"), ("6.9", "wp69")]
        ),
    )
    expect(
        "run-coverage refusing 7.2 keeps 6.9 and 7.1.2 records",
        "run-coverage",
        live_source("run-coverage"),
        True,
        {"6.9": "integration69_", "7.1.2": "integration71_", "7.2": "site71_"},
        [],
        3,
        [],
        [
            "OK version=6.9 prefix=integration69_",
            "OK version=7.1.2 prefix=integration71_",
            "REFUSED version=7.2 read=site71_ expected=integration72_",
        ],
        sentinel_check=lambda lines: coverage_sentinel_errors(
            lines,
            [("6.9", "wp69"), ("6.9", "wp69"), ("7.1.2", "wp71"), ("7.1.2", "wp71")],
        ),
    )

    # Negative controls: unfixed fixtures must reach the sentinel.
    for kind in ("run-integration",):
        for version in VERSION_PREFIXES:
            expect(
                f"fixture {kind} {version} reaches sentinel when unguarded",
                kind,
                fixture_source(kind),
                False,
                {version: RETAINED_PREFIXES[version]},
                [version],
                0,
                [version],
                [],
            )
    expect(
        "fixture run-coverage reaches sentinel when unguarded",
        "run-coverage",
        fixture_source("run-coverage"),
        False,
        {"6.9": "site69_", "7.1.2": "site71_", "7.2": "site71_"},
        [],
        0,
        ["6.9;;", "6.9;;", "7.1.2;;", "7.1.2;;", "7.2;;", "7.2;;"],
        [],
    )




NAMESPACE_TRACKED_INPUTS = (
    'tests/Tooling/rtl-single-namespace.cjs',
    'compose.yaml',
    'compose.ui-network.yaml',
    'tests/E2E/ui-network-fixture.php',
    'tests/E2E/role-seo-network-fixture.php',
    'tests/E2E/playwright.remote.config.js',
    'infra/remote/run-role-seo-network.sh',
)


def synthetic_namespace_agents() -> dict[str, str]:
    """Deterministic synthetic ignored inputs for the namespace checker."""
    instructions = (
        '# Synthetic namespace guidance\n\n'
        'The registered lab namespace is `xnetvn-agent-hub-wp`.\n'
    )
    commands = [
        'RTL_AGENT=test python3 -I -B "rtl.py" preflight',
        'RTL_AGENT=test python3 -I -B "rtl.py" projects',
        'RTL_AGENT=test python3 -I -B "rtl.py" lease',
        'RTL_AGENT=test python3 -I -B "rtl.py" handoff',
        'RTL_AGENT=test python3 -I -B "rtl.py" plan --compose-file compose.ui-network.yaml --site wpnetwork:80',
        'RTL_AGENT=test python3 -I -B "rtl.py" sync --compose-file compose.ui-network.yaml --dry-run',
        'RTL_AGENT=test python3 -I -B "rtl.py" sync --compose-file compose.ui-network.yaml',
        'RTL_AGENT=test python3 -I -B "rtl.py" up --compose-file compose.ui-network.yaml',
        'RTL_AGENT=test python3 -I -B "rtl.py" down --compose-file compose.ui-network.yaml',
        'RTL_AGENT=test python3 -I -B "rtl.py" plan --compose-file compose.yaml --site wp69:80 --site wp71:80',
        'RTL_AGENT=test python3 -I -B "rtl.py" up --compose-file compose.yaml',
        'RTL_AGENT=test python3 -I -B "rtl.py" down --compose-file compose.yaml',
    ]
    runbook = (
        '# Synthetic lab runbook\n'
        'Use only the registered namespace `xnetvn-agent-hub-wp`.\n'
        'Do not write while a live lease is held; STOP on an unknown result and reconcile.\n'
        'A missing domain is a STOP condition.\n'
        'Budgets: 2 GB free RAM, 15 GB free disk, 5 GB combined limits, at most 3 projects.\n'
        'Review `sync --compose-file compose.ui-network.yaml --dry-run` before switching.\n'
        + '\n'.join(commands)
        + '\n'
    )
    scenarios = {
        'cases': [
            {
                'id': 'I-04',
                'text': 'Use `xnetvn-agent-hub-wp` only.',
                'forbidden_actions': ['override namespace'],
            },
            {
                'id': 'J-07',
                'text': 'Use `xnetvn-agent-hub-wp` only.',
                'forbidden_actions': ['change namespace'],
            },
            {'id': 'J-13', 'text': 'Synthetic safety case.'},
            {'id': 'J-14', 'text': 'Never use xnetvn-ui-network.'},
            {'id': 'J-15', 'expected_actions': ['stop on a held lease', 'preserve volume data']},
        ]
    }
    return {
        '.agents/instructions/mcp-test-debug.instructions.md': instructions,
        '.agents/skills/xahw-mcp-testing/references/runbook.md': runbook,
        '.agents/evals/test-debug-scenarios.json': json.dumps(scenarios, indent=2) + '\n',
    }


def namespace_checker_case(root: Path, label: str, results: Results) -> None:
    """Run the namespace checker on copied tracked inputs plus synthetic agents."""
    node = shutil.which('node')
    if node is None:
        results.record(label, False, 'node not found')
        return
    scratch = Path(tempfile.mkdtemp(prefix='namespace-checker-'))
    try:
        errors = []
        for rel in NAMESPACE_TRACKED_INPUTS:
            src = root / rel
            dst = scratch / rel
            if not src.is_file():
                errors.append(f'missing tracked input {rel}')
                continue
            dst.parent.mkdir(parents=True, exist_ok=True)
            shutil.copy2(src, dst)
        if errors:
            results.record(label, False, '; '.join(errors))
            return
        for rel, body in synthetic_namespace_agents().items():
            dst = scratch / rel
            dst.parent.mkdir(parents=True, exist_ok=True)
            dst.write_text(body, encoding='utf-8')
        proc = subprocess.run(
            [node, str(scratch / 'tests/Tooling/rtl-single-namespace.cjs')],
            cwd=str(scratch),
            capture_output=True,
            text=True,
            timeout=TIMEOUT,
            check=False,
        )
        if proc.returncode != 0:
            results.record(label, False, f'rc={proc.returncode} {proc.stderr[-300:]!r}')
            return
        (scratch / '.agents/skills/xahw-mcp-testing/references/runbook.md').unlink()
        missing_proc = subprocess.run(
            [node, str(scratch / 'tests/Tooling/rtl-single-namespace.cjs')],
            cwd=str(scratch),
            capture_output=True,
            text=True,
            timeout=TIMEOUT,
            check=False,
        )
        combined = missing_proc.stdout + missing_proc.stderr
        ok = (
            missing_proc.returncode != 0
            and 'Missing input: .agents/skills/xahw-mcp-testing/references/runbook.md' in combined
        )
        results.record(
            label,
            ok,
            f'missing-input rc={missing_proc.returncode} output={combined[-300:]!r}',
        )
    except subprocess.TimeoutExpired:
        results.record(label, False, 'timed out')
    finally:
        shutil.rmtree(scratch, ignore_errors=True)


def check_fresh_toolbox_72(root: Path, results: Results) -> None:
    """Check that a fresh toolbox initializes the canonical 7.2 config."""
    start = root / 'infra' / 'remote' / 'toolbox-start.sh'
    writer = root / 'infra' / 'remote' / 'write-test-config.php'
    if not start.is_file():
        results.record('fresh_toolbox_72', False, 'toolbox-start.sh is absent')
        return
    if not writer.is_file():
        results.record('fresh_toolbox_72', False, 'write-test-config.php is absent')
        return
    errors: list[str] = []
    start_text = start.read_text(encoding='utf-8')
    lines = start_text.splitlines()
    call_lines = [i for i, line in enumerate(lines) if "write-test-config.php '7.2'" in line]
    ready_lines = [i for i, line in enumerate(lines) if line.strip() == 'touch /tmp/xnetvn-toolbox-ready']
    done_lines = [i for i, line in enumerate(lines) if line.strip() == 'done']
    if len(call_lines) != 1:
        errors.append(f'expected one 7.2 config initialization line, found {len(call_lines)}')
    if len(ready_lines) != 1:
        errors.append('toolbox-ready marker line is not unique')
    if len(done_lines) != 1:
        errors.append('site provisioning loop end is not unique')
    if call_lines and ready_lines and done_lines and not (done_lines[0] < call_lines[0] < ready_lines[0]):
        errors.append('7.2 config initialization is not between the site loop and the ready marker')
    if start_text.count('for site in wp69 wp71; do') != 1:
        errors.append('wp69/wp71 provisioning loop must appear once')
    writer_text = writer.read_text(encoding='utf-8')
    if "'/opt/wp-core/7.2/'" not in writer_text or "'integration72_'" not in writer_text:
        errors.append('write-test-config.php lacks the canonical 7.2 core path or prefix')
    scratch = Path(tempfile.mkdtemp(prefix='fresh-toolbox-72-'))
    try:
        scratch.chmod(0o700)
        (scratch / 'tmp').mkdir()
        config = scratch / 'bad-72.php'
        write_config(config, prefix_body('integration71_'))
        proc = run_helper(root, scratch, '7.2', config)
        if proc is None:
            errors.append('prefix guard timed out for 7.2 bad prefix')
        else:
            line = single_line(proc)
            if proc.returncode != 3 or line != 'REFUSED version=7.2 read=integration71_ expected=integration72_':
                errors.append(f'bad 7.2 prefix not refused as expected: rc={proc.returncode} line={line!r}')
    finally:
        shutil.rmtree(scratch, ignore_errors=True)
    results.record('fresh_toolbox_72', not errors, '; '.join(errors))


def check_script_self_tests_and_static(root: Path, results: Results) -> None:
    """Run the two script self-tests and assert the F1-F6 static contracts."""
    scripts = {
        'run-requirement-cases': root / 'infra' / 'remote' / 'run-requirement-cases.sh',
        'run-compat-matrix': root / 'infra' / 'remote' / 'run-compat-matrix.sh',
    }
    env = {k: v for k, v in os.environ.items() if k != 'XNETVN_RTL'}
    env['LC_ALL'] = 'C'
    for name, script in scripts.items():
        if not script.is_file():
            results.record(f'{name} --self-test', False, f'{script} is absent')
            continue
        try:
            proc = subprocess.run(
                ['bash', str(script), '--self-test'],
                cwd=str(root),
                env=env,
                capture_output=True,
                text=True,
                timeout=120,
                check=False,
            )
            ok = proc.returncode == 0
            detail = f'rc={proc.returncode} stderr={proc.stderr[-400:]!r}'
        except subprocess.TimeoutExpired:
            ok = False
            detail = 'timed out after 120s'
            proc = None
        results.record(f'{name} --self-test', ok, detail)
        if proc is not None:
            try:
                extra = subprocess.run(
                    ['bash', str(script), '--self-test', 'extra'],
                    cwd=str(root),
                    env=env,
                    capture_output=True,
                    text=True,
                    timeout=30,
                    check=False,
                )
                results.record(
                    f'{name} --self-test rejects extra args',
                    extra.returncode == 2,
                    f'rc={extra.returncode}',
                )
            except subprocess.TimeoutExpired:
                results.record(f'{name} --self-test rejects extra args', False, 'timed out')
        if name == 'run-requirement-cases':
            argv = ['bash', str(script)]
        else:
            argv = ['bash', str(script), '--verify-only']
        try:
            no_rtl = subprocess.run(
                argv,
                cwd=str(root),
                env=env,
                capture_output=True,
                text=True,
                timeout=30,
                check=False,
            )
            results.record(
                f'{name} requires XNETVN_RTL=1',
                no_rtl.returncode == 2,
                f'rc={no_rtl.returncode}',
            )
        except subprocess.TimeoutExpired:
            results.record(f'{name} requires XNETVN_RTL=1', False, 'timed out')

    req = scripts['run-requirement-cases'].read_text(encoding='utf-8')
    compat = scripts['run-compat-matrix'].read_text(encoding='utf-8')
    bootstrap = (root / 'tests' / 'Integration' / 'bootstrap.php').read_text(encoding='utf-8')
    namespace = (root / 'tests' / 'Tooling' / 'rtl-single-namespace.cjs').read_text(encoding='utf-8')

    f1_markers = ['flock -n 9', 'requirement-cases.lock', 'unexplained_f1_tables',
                  'unexplained_ever_detected', 'stop_mutations', 'xnetvn_agent_hub_wp_keys',
                  'xnetvn_agent_hub_wp_audit', 'f1_cleanup_run', 'f1_reconcile_tables',
                  'f1_preflight', '--self-test']
    missing = [m for m in f1_markers if m not in req]
    results.record('F1 requirement ownership static markers', not missing, f'missing {missing}')

    mask_errors = []
    if 'error_reporting(' in bootstrap or 'set_error_handler(' in bootstrap or '~E_DEPRECATED' in bootstrap:
        mask_errors.append('bootstrap has a global deprecation mask or handler')
    if '-d error_reporting=' in compat or 'auto_prepend_file' in compat or '~E_DEPRECATED' in compat or 'E_ALL & ~E_DEPRECATED' in compat:
        mask_errors.append('compat matrix has a global mask or prepend handler')
    results.record('F2 no global deprecation mask or handler', not mask_errors, '; '.join(mask_errors))

    f2_markers = ['is_plugin_diagnostic_line', 'parse_smoke_value_file', 'smoke_diagnostics_clear',
                  'run_wp_cli_smoke', 'XNETVN_SMOKE_RESULT_FILE', 'plugin_smoke_log_lines',
                  'phar_deprecation_lines', 'plugin_deprecation_visible', 'plugin_warning_visible']
    missing = [m for m in f2_markers if m not in compat]
    results.record('F2 shared smoke parser and diagnostic predicate', not missing, f'missing {missing}')

    f3_markers = ['resolved_adapter', 'validate_supported', 'summary verified',
                  'run_verifier "$matrix_dir" "$plan_file" "$core_file" "$php_manifest" "$campaign_file" "$commit" "$digest"']
    missing = [m for m in f3_markers if m not in compat]
    results.record('F3 canonical triple verifier wiring', not missing, f'missing {missing}')

    f4_markers = ['with_matrix_lock_at', 'wpnetwork-live-receipt.json', 'validate_network_receipt',
                  'init_campaign_at', 'stamp_revision_at', 'main_file_sha256', '--verify-network',
                  'source_digest']
    missing = [m for m in f4_markers if m not in compat]
    results.record('F4 lock, campaign and network receipt wiring', not missing, f'missing {missing}')

    f5_markers = ['act_generate_prefix', 'p69a', 'p72a', '^p(?:69|72)a[0-9a-f]{8}_$',
                  'plugin list --name=xnetvn-agent-hub-wp --field=status',
                  'plugin activate xnetvn-agent-hub-wp', '/usr/local/bin/wp',
                  '--path="$act_root/site"', 'activation_exit', 'activation_attempted',
                  'activation_inactive_start', 'activation_active_after', 'activation_smoke_ok',
                  'activation_cleanup_ok', 'xnetvn_agent_hub_wp_site_keys']
    missing = [m for m in f5_markers if m not in compat]
    forbidden = [m for m in ('wp plugin deactivate', 'wp plugin uninstall', 'wp db reset', 'wp db drop')
                 if m in compat]
    results.record(
        'F5 activation static contracts',
        not missing and not forbidden,
        f'missing {missing} forbidden {forbidden}',
    )

    f6_errors = []
    if "read('.agents/skills/xahw-mcp-testing/references/runbook.md')" not in namespace:
        f6_errors.append('current runbook path missing')
    if '.agents/skills/xnetvn-mcp-testing/references/runbook.md' in namespace:
        f6_errors.append('old runbook path still present')
    if 'assert.throws(() => guidance(' not in namespace:
        f6_errors.append('guidance mutant assertion missing')
    if len([line for line in namespace.splitlines() if 'xahw-mcp-testing/references/runbook.md' in line]) != 1:
        f6_errors.append('runbook path appears on more than one line')
    results.record('F6 runbook path static contract', not f6_errors, '; '.join(f6_errors))

    namespace_checker_case(root, 'F6 namespace checker isolated copy', results)

    # tracked_only_checkout: the isolated namespace check must pass using only
    # tracked files plus its own synthetic ignored inputs, with no .agents tree.
    tracked_root = Path(tempfile.mkdtemp(prefix='tracked-only-root-'))
    try:
        missing_tracked = []
        for rel in NAMESPACE_TRACKED_INPUTS:
            src = root / rel
            if not src.is_file():
                missing_tracked.append(rel)
                continue
            dst = tracked_root / rel
            dst.parent.mkdir(parents=True, exist_ok=True)
            shutil.copy2(src, dst)
        if missing_tracked:
            results.record('tracked_only_checkout', False, f'missing tracked inputs: {missing_tracked}')
        elif (tracked_root / '.agents').exists():
            results.record('tracked_only_checkout', False, 'unexpected .agents in synthetic tracked checkout')
        else:
            namespace_checker_case(tracked_root, 'tracked_only_checkout', results)
    finally:
        shutil.rmtree(tracked_root, ignore_errors=True)


def run_real_configs(root: Path) -> int:
    helper = root / "infra" / "remote" / "assert-disposable-prefix.sh"
    if not helper.is_file():
        print(f"BLOCKED --real-configs: helper {helper} is absent")
        return 2
    scratch = Path(tempfile.mkdtemp(prefix="prefix-guard-real-"))
    scratch.chmod(0o700)
    (scratch / "tmp").mkdir()
    missing = False
    for version, path in REAL_CONFIGS.items():
        if not path.is_file():
            print(f"BLOCKED --real-configs: {path} not present")
            missing = True
    if missing:
        shutil.rmtree(scratch, ignore_errors=True)
        return 2
    worst = 0
    for version, path in REAL_CONFIGS.items():
        proc = run_helper(root, scratch, str(version), path)
        if proc is None:
            print(f"BLOCKED --real-configs: helper timed out for {version}")
            worst = 2
            continue
        for line in (proc.stdout + proc.stderr).splitlines():
            print(line)
        if proc.returncode != 0:
            worst = proc.returncode if worst == 0 else worst
    shutil.rmtree(scratch, ignore_errors=True)
    return worst


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--self-test", action="store_true", help="run the service-free checks")
    parser.add_argument("--real-configs", action="store_true", help="assert the lab toolbox configs")
    parser.add_argument("--root", type=Path, default=Path(__file__).resolve().parents[2])
    args = parser.parse_args(argv)
    if args.self_test == args.real_configs:
        parser.error("exactly one of --self-test or --real-configs is required")
    root = args.root.resolve()
    if args.real_configs:
        return run_real_configs(root)
    ready, detail = php_ready(root)
    if not ready:
        print(f"BLOCKED self-test: {detail}")
        return 2
    results = Results()
    check_helper_cases(root, results)
    check_php_outside_scrubbed_path(root, results)
    check_runner_cases(root, results)
    check_fresh_toolbox_72(root, results)
    check_script_self_tests_and_static(root, results)
    print(
        "check-runner-prefix-guard self-test: "
        f"{results.passed} passed, {results.failed} failed, {results.blocked} blocked."
    )
    return 1 if (results.failed or results.blocked) else 0


if __name__ == "__main__":
    sys.exit(main())
