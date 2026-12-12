#!/usr/bin/env python3
"""AC-006 vocabulary gate: reviewed-reasons list, H3 sentence, changelog.

Each clause prints its own PASS/FAIL line. Clause (a) parses the
`Reviewed reasons:` comma list (a prose mention does not count). Clause (b)
requires the H3 bare-reason / prefixed-WP_Error-code sentence co-located on
one line in both trees, so removing only that sentence fails clause (b).
Clause (c) counts bullets naming tool_unavailable inside the `### Changed`
section under `## [Unreleased]` only.
"""

import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
DOCS = (
    ROOT / "docs/en/standards/api-standards.md",
    ROOT / "docs/vi/standards/api-standards.md",
)
CHANGELOG = ROOT / "CHANGELOG.md"


def clause_a() -> bool:
    for doc in DOCS:
        try:
            text = doc.read_text(encoding="utf-8")
        except OSError:
            print(f"FAIL: clause (a) cannot read {doc}")
            return False
        match = re.search(r"Reviewed reasons:([^.]*)\.", text)
        if not match:
            print(f"FAIL: clause (a) no Reviewed reasons list in {doc.name} tree")
            return False
        tokens = [token.strip() for token in match.group(1).split(",")]
        if "tool_unavailable" not in tokens:
            print(
                f"FAIL: clause (a) tool_unavailable missing from the Reviewed "
                f"reasons comma list of {doc} (prose mention does not count)"
            )
            return False
    print("PASS: clause (a) tool_unavailable is in the reviewed-reasons comma list of 2 doc trees")
    return True


def clause_b() -> bool:
    for doc in DOCS:
        try:
            lines = doc.read_text(encoding="utf-8").splitlines()
        except OSError:
            print(f"FAIL: clause (b) cannot read {doc}")
            return False
        found = any(
            "reason word is bare" in line
            and "`WP_Error`" in line
            and "`xnetvn_agent_hub_wp_`" in line
            and "prefix" in line
            for line in lines
        )
        if not found:
            print(f"FAIL: clause (b) H3 bare-reason / prefixed-code sentence missing in {doc}")
            return False
    print("PASS: clause (b) the H3 bare-reason / prefixed-code sentence is present in 2 doc trees")
    return True


def clause_c() -> bool:
    try:
        text = CHANGELOG.read_text(encoding="utf-8")
    except OSError:
        print(f"FAIL: clause (c) cannot read {CHANGELOG}")
        return False
    unreleased = re.search(r"^## \[Unreleased\]\s*\n(.*?)(?=^## |\Z)", text, re.S | re.M)
    if not unreleased:
        print("FAIL: clause (c) no [Unreleased] section in CHANGELOG.md")
        return False
    changed = re.search(r"^### Changed\s*\n(.*?)(?=^### |\Z)", unreleased.group(1), re.S | re.M)
    if not changed:
        print("FAIL: clause (c) no ### Changed section under [Unreleased]")
        return False
    bullets = [
        line
        for line in changed.group(1).splitlines()
        if line.startswith("- ") and "tool_unavailable" in line
    ]
    if len(bullets) != 1:
        print(f"FAIL: clause (c) expected exactly 1 ### Changed bullet naming tool_unavailable, found {len(bullets)}")
        return False
    print("PASS: clause (c) exactly 1 [Unreleased] ### Changed bullet names the reason")
    return True


def main() -> int:
    results = [clause_a(), clause_b(), clause_c()]
    return 0 if all(results) else 1


if __name__ == "__main__":
    sys.exit(main())
