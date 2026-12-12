#!/usr/bin/env python3
"""AC-005(A) declaration gate: catalog rows, ternary, matrix allowlist.

Parses declared literals only; it does not execute the mapper. Fails closed
when an expected ID block is absent or duplicated, when any reason
expression (literal or ternary) yields internal_error, or when the matrix
reason allowlist lacks tool_unavailable.
"""

import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
CASES = ROOT / "tests/E2E/catalog-role-cases.php"
MATRIX = ROOT / "tests/E2E/catalog-role-matrix.php"
IDS = (
    "CAT-wrapper-system-execute-ability-editor-denied",
    "CAT-hidden-system-get-ability-info-editor-denied",
)


def main() -> int:
    fails = []
    try:
        cases = CASES.read_text(encoding="utf-8")
    except OSError as exc:
        print(f"FAIL: cannot read {CASES}: {exc}")
        return 1
    try:
        matrix = MATRIX.read_text(encoding="utf-8")
    except OSError as exc:
        print(f"FAIL: cannot read {MATRIX}: {exc}")
        return 1

    # Clauses (i)/(ii): each named ID block exists exactly once and declares
    # tool_unavailable as its first following reason literal.
    for row_id in IDS:
        occurrences = cases.count(f"'{row_id}'")
        if occurrences != 1:
            fails.append(f"row {row_id}: expected exactly 1 id block, found {occurrences}")
            continue
        match = re.search(
            r"'id'\s*=>\s*'" + re.escape(row_id) + r"'.*?'reason'\s*=>\s*'(\w+)'",
            cases,
            re.S,
        )
        if not match:
            fails.append(f"row {row_id}: no reason literal found in its block")
        elif match.group(1) != "tool_unavailable":
            fails.append(f"row {row_id}: declares {match.group(1)!r}, expected 'tool_unavailable'")

    # Clause (iii): whitespace-tolerant literal count.
    literal_count = len(re.findall(r"'reason'\s*=>\s*'internal_error'", cases))
    if literal_count != 0:
        fails.append(f"expected 0 rows with reason internal_error, found {literal_count}")

    # Clause (vi): generated ternary hidden branch, exactly one ternary.
    ternary = re.findall(
        r"'reason'\s*=>\s*\$visible\s*\?\s*'(\w+)'\s*:\s*'(\w+)'", cases
    )
    if len(ternary) != 1:
        fails.append(f"expected exactly 1 generated reason ternary, found {len(ternary)}")
    else:
        visible, hidden = ternary[0]
        if visible != "unavailable":
            fails.append(f"generated ternary visible branch declares {visible!r}, expected 'unavailable'")
        if hidden != "tool_unavailable":
            fails.append(
                f"generated ternary hidden branch still declares {hidden!r} (expected tool_unavailable)"
            )

    # Clause (vi), expression level: every 'reason' => RHS in the file.
    for rhs in re.findall(r"'reason'\s*=>\s*([^\n]+)", cases):
        if "'internal_error'" in rhs:
            fails.append(f"a reason expression still yields internal_error: {rhs.strip()!r}")

    # Clause (iv): the matrix parser allowlist (the foreach array feeding
    # $reason) accepts tool_unavailable.
    allowlist = re.search(r"foreach\s*\(\s*array\((.*?)\)\s*as\s*\$reason\s*\)", matrix, re.S)
    if not allowlist:
        fails.append("tests/E2E/catalog-role-matrix.php: reason allowlist not found")
    else:
        tokens = re.findall(r"'(\w+)'", allowlist.group(1))
        if "internal_error" not in tokens:
            fails.append("tests/E2E/catalog-role-matrix.php: scoped allowlist sanity failed (internal_error missing)")
        if "tool_unavailable" not in tokens:
            fails.append("tests/E2E/catalog-role-matrix.php: the reason allowlist still lacks tool_unavailable")

    if fails:
        for fail in fails:
            print(f"FAIL: {fail}")
        return 1
    print(
        "PASS: 2 ids declare their expected reason, 0 rows declare internal_error, "
        "generated ternary hidden branch declares tool_unavailable, no reason "
        "expression yields internal_error, and the matrix parser accepts tool_unavailable"
    )
    return 0


if __name__ == "__main__":
    sys.exit(main())
