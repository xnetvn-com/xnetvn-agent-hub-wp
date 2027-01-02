#!/usr/bin/env python3
"""Accept or reject a Plugin Check report against the reviewed warning list.

The report is the standard output of `wp plugin check` with
`--format=strict-json --fields=file,line,column,type,code,message`. It is either
exactly the success line or one JSON array of findings; anything else is
rejected. An error is always rejected. Each group of warnings with the same file
and code needs one allowlist entry with the same count and a reason.

Usage: python3 -I -B bin/check-plugin-check-report.py REPORT --allowlist FILE [--summary OUT]
       python3 -I -B bin/check-plugin-check-report.py --self-test
Exit status: 0 accepted, 1 rejected, 2 wrong usage or unreadable file.

Copyright (c) 2026 xNetVN Inc.
License: GPL-2.0-or-later
"""

import argparse
import contextlib
import io
import json
import sys
import tempfile
from pathlib import Path

SUCCESS = "Success: Checks complete. No errors found."
FINDING_KEYS = ("file", "line", "column", "type", "code", "message")
TEXT_KEYS = ("file", "type", "code", "message")
ENTRY_KEYS = {"file", "code", "count", "reason"}


class Rejected(Exception):
    """The report or the allowlist does not have the accepted form."""


def unique_object(pairs):
    """Build a JSON object and refuse a repeated key."""
    result = {}
    for key, value in pairs:
        if key in result:
            raise Rejected(f"repeated JSON key {key!r}")
        result[key] = value
    return result


def decode(data, label):
    """Decode UTF-8 bytes and parse them as exactly one JSON value."""
    try:
        return json.loads(data.decode("utf-8"), object_pairs_hook=unique_object)
    except (ValueError, RecursionError) as error:
        # The raw report is deleted after the run, so keep enough of it to find the cause.
        start = data[:500].decode("utf-8", "replace")
        raise Rejected(f"{label} is not one JSON document: {error}; it starts with {start!r}") from error


def parse_report(data):
    """Return the findings of a report; the success line has none."""
    if data in (SUCCESS.encode(), SUCCESS.encode() + b"\n"):
        return []
    findings = decode(data, "the report")
    if not isinstance(findings, list) or not findings:
        raise Rejected("the report is not a JSON array with at least one finding")
    for number, finding in enumerate(findings, 1):
        if not isinstance(finding, dict):
            raise Rejected(f"finding {number} is not a JSON object")
        missing = [key for key in FINDING_KEYS if key not in finding]
        if missing:
            raise Rejected(f"finding {number} has no {', '.join(missing)}")
        if any(not isinstance(finding[key], str) for key in TEXT_KEYS):
            raise Rejected(f"finding {number} has a file, type, code or message that is not text")
        if finding["type"] not in ("ERROR", "WARNING"):
            raise Rejected(f"finding {number} has the unknown type {finding['type']!r}")
    return findings


def parse_allowlist(data):
    """Return the listed count for each (file, code)."""
    document = decode(data, "the allowlist")
    if not isinstance(document, dict) or set(document) != {"warnings"} or not isinstance(document["warnings"], list):
        raise Rejected('the allowlist is not {"warnings": [...]}')
    listed = {}
    for number, entry in enumerate(document["warnings"], 1):
        if not isinstance(entry, dict) or set(entry) != ENTRY_KEYS:
            raise Rejected(f"allowlist entry {number} does not have exactly file, code, count and reason")
        for key in ("file", "code", "reason"):
            if not isinstance(entry[key], str) or not entry[key].strip():
                raise Rejected(f"allowlist entry {number} has no {key}")
        if type(entry["count"]) is not int or entry["count"] < 1:
            raise Rejected(f"allowlist entry {number} has no positive whole count")
        group = (entry["file"], entry["code"])
        if group in listed:
            raise Rejected(f"allowlist entry {number} repeats {group[0]} {group[1]}")
        listed[group] = entry["count"]
    return listed


def printable(value):
    """Return a value on one line without control characters."""
    return "".join(char if char.isprintable() else ascii(char)[1:-1] for char in str(value))


def evaluate(findings, listed):
    """Return the summary and the lines that explain each rejected group."""
    groups = {}
    for finding in findings:
        groups.setdefault((finding["type"], finding["file"], finding["code"]), []).append(finding)
    lines = []
    unexplained = 0
    for (kind, file, code), members in sorted(groups.items()):
        count = listed.get((file, code), 0)
        if kind == "WARNING" and count == len(members):
            continue
        if kind == "WARNING":
            unexplained += len(members)
        lines.append(f"REJECTED {kind} file={printable(file)} code={printable(code)} found={len(members)} listed={count}")
        lines.extend(
            f"  line {printable(item['line'])}, column {printable(item['column'])}: {printable(item['message'])}"
            for item in members
        )
    for (file, code), count in sorted(listed.items()):
        if ("WARNING", file, code) not in groups:
            lines.append(f"REJECTED unused allowlist entry file={printable(file)} code={printable(code)} found=0 listed={count}")
    summary = {
        "format": "strict-json",
        "errors": sum(finding["type"] == "ERROR" for finding in findings),
        "warnings_total": sum(finding["type"] == "WARNING" for finding in findings),
        "unexplained_warnings": unexplained,
    }
    return summary, lines


def check(report, allowlist, summary_path=None):
    """Check one report file and return the exit status."""
    try:
        report_data = Path(report).read_bytes()
        allowlist_data = Path(allowlist).read_bytes()
    except OSError as error:
        print(f"Unreadable input: {error}", file=sys.stderr)
        return 2
    try:
        summary, lines = evaluate(parse_report(report_data), parse_allowlist(allowlist_data))
    except Rejected as error:
        print(f"REJECTED {printable(error)}")
        return 1
    if summary_path is not None:
        try:
            Path(summary_path).write_text(json.dumps(summary) + "\n", encoding="utf-8")
        except OSError as error:
            print(f"Unwritable summary: {error}", file=sys.stderr)
            return 2
    for line in lines:
        print(line)
    print(
        f"Plugin Check report {'rejected' if lines else 'accepted'}: {summary['errors']} errors, "
        f"{summary['warnings_total']} warnings, {summary['unexplained_warnings']} unexplained."
    )
    return 1 if lines else 0


def self_test():
    """Check the planted samples in a temporary directory and return the exit status."""

    def finding(kind="WARNING", file="src/A.php", code="Sample.Code", line=7):
        return {"file": file, "line": line, "column": 3, "type": kind, "code": code, "message": "Planted finding."}

    def entry(count=1, file="src/A.php", code="Sample.Code", reason="Reviewed."):
        return {"file": file, "code": code, "count": count, "reason": reason}

    warning = json.dumps([finding()])
    twelve = [finding(line=number) for number in range(1, 13)]
    without_line = {key: value for key, value in finding().items() if key != "line"}
    group = "REJECTED WARNING file=src/A.php code=Sample.Code found=1 listed=0"
    planted_error = json.dumps([finding("ERROR")])
    # label, report, allowlist entries, expected status, expected output text
    samples = [
        ("clean", SUCCESS + "\n", [], 0, "0 errors, 0 warnings, 0 unexplained"),
        ("clean without a newline", SUCCESS, [], 0, "accepted"),
        ("clean with two newlines", SUCCESS + "\n\n", [], 1, "not one JSON document"),
        ("warning", warning, [], 1, group),
        ("warning detail", warning, [], 1, "  line 7, column 3: Planted finding."),
        ("error", planted_error, [], 1, "REJECTED ERROR file=src/A.php code=Sample.Code found=1 listed=0"),
        ("listed error", planted_error, [entry()], 1, "REJECTED ERROR file=src/A.php code=Sample.Code found=1 listed=1"),
        ("garbage", "PHP Warning: planted", [], 1, "starts with 'PHP Warning: planted'"),
        ("not UTF-8", b"\xff\xfe", [], 1, "not one JSON document"),
        ("empty", "", [], 1, "not one JSON document"),
        ("empty array", "[]", [], 1, "at least one finding"),
        ("object", "{}", [], 1, "at least one finding"),
        ("array of text", '["x"]', [], 1, "not a JSON object"),
        ("text before the array", "FILE: a.php\n" + warning, [entry()], 1, "not one JSON document"),
        ("text after the array", warning + "\nDone.", [entry()], 1, "not one JSON document"),
        ("second array", warning + "\n" + warning, [entry()], 1, "not one JSON document"),
        ("missing key", json.dumps([without_line]), [entry()], 1, "has no line"),
        ("unknown type", json.dumps([finding("NOTICE")]), [entry()], 1, "unknown type"),
        ("repeated key", warning.replace('"line"', '"type": "ERROR", "line"', 1), [entry()], 1, "repeated JSON key"),
        ("listed warning", warning + "\n", [entry()], 0, "0 errors, 1 warnings, 0 unexplained"),
        ("twelve listed and found", json.dumps(twelve), [entry(12)], 0, "12 warnings, 0 unexplained"),
        ("thirteen found", json.dumps(twelve + [finding(line=13)]), [entry(12)], 1, "found=13 listed=12"),
        ("eleven found", json.dumps(twelve[:11]), [entry(12)], 1, "found=11 listed=12"),
        ("other file", json.dumps([finding(file="src/B.php")]), [entry()], 1, "file=src/B.php"),
        ("unused entry", SUCCESS, [entry()], 1, "unused allowlist entry file=src/A.php"),
        ("entry without a reason", warning, [entry(reason=" ")], 1, "has no reason"),
        ("entry count as text", warning, [entry("1")], 1, "positive whole count"),
        ("entry count as true", warning, [entry(True)], 1, "positive whole count"),
        ("repeated entry", warning, [entry(), entry()], 1, "repeats src/A.php"),
        ("control character", json.dumps([finding(file="a\nREJECTED")]), [], 1, r"file=a\nREJECTED"),
    ]
    failures = 0

    def expect(label, passed, detail):
        nonlocal failures
        if not passed:
            failures += 1
            print(f"FAIL: self-test {label}: {detail}", file=sys.stderr)

    with tempfile.TemporaryDirectory() as directory:
        report = Path(directory, "report")
        allowlist = Path(directory, "allowlist.json")
        summary = Path(directory, "summary.json")

        def run(summary_path=None):
            output = io.StringIO()
            with contextlib.redirect_stdout(output), contextlib.redirect_stderr(output):
                status = check(report, allowlist, summary_path)
            return status, output.getvalue()

        for label, text, entries, expected, fragment in samples:
            report.write_bytes(text if isinstance(text, bytes) else text.encode())
            allowlist.write_text(json.dumps({"warnings": entries}), encoding="utf-8")
            status, output = run()
            expect(label, status == expected and fragment in output, f"exit {status}, output {output!r}")

        report.write_text(json.dumps(twelve + [finding("ERROR"), finding(code="Other.Code")]), encoding="utf-8")
        allowlist.write_text(json.dumps({"warnings": [entry(12)]}), encoding="utf-8")
        status, _ = run(summary)
        written = json.loads(summary.read_text(encoding="utf-8"))
        wanted = {"format": "strict-json", "errors": 1, "warnings_total": 13, "unexplained_warnings": 1}
        expect("summary", status == 1 and written == wanted, f"exit {status}, summary {written}")

        allowlist.write_text("[]", encoding="utf-8")
        status, _ = run()
        expect("allowlist form", status == 1, f"exit {status}")
        allowlist.unlink()
        status, _ = run()
        expect("unreadable file", status == 2, f"exit {status}")

    if failures:
        return 1
    print(f"PASS: Plugin Check report self-test passed ({len(samples) + 3} cases)")
    return 0


def main():
    parser = argparse.ArgumentParser(description="Check a Plugin Check report against the reviewed warning list.")
    parser.add_argument("report", nargs="?", metavar="REPORT")
    parser.add_argument("--allowlist", metavar="FILE")
    parser.add_argument("--summary", metavar="OUT")
    parser.add_argument("--self-test", action="store_true")
    options = parser.parse_args()
    if options.self_test:
        if options.report or options.allowlist or options.summary:
            parser.error("--self-test takes no other argument")
        return self_test()
    if not options.report or not options.allowlist:
        parser.error("REPORT and --allowlist are required")
    return check(options.report, options.allowlist, options.summary)


if __name__ == "__main__":
    sys.exit(main())
