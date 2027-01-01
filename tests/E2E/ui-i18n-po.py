#!/usr/bin/env python3
"""Write a temporary Vietnamese PO that prefixes every string of a POT with "Việt ".

usage: ui-i18n-po.py <pot> <po>. Lab evidence only; languages/ ships the POT alone.
"""

import re
import sys


def field(block, name):
    """Return the quoted lines of one PO field, or an empty list."""
    found = re.search(r'^%s (".*"(?:\n".*")*)$' % name, block, re.M)
    return found.group(1).split("\n") if found else []


def prefixed(name, lines):
    """Build a translated field that keeps every line and placeholder."""
    return "\n".join([name + ' "Việt ' + lines[0][1:], *lines[1:]])


blocks = open(sys.argv[1], encoding="utf-8").read().split("\n\n")
out = ['msgid ""\nmsgstr ""\n"Content-Type: text/plain; charset=UTF-8\\n"\n"Language: vi\\n"\n"Plural-Forms: nplurals=1; plural=0;\\n"']
for block in blocks[1:]:
    block = block.rstrip("\n")
    plural = field(block, "msgid_plural")
    comments = block[: re.search(r"^msg", block, re.M).start()]
    context = field(block, "msgctxt")
    parts = ["msgctxt " + "\n".join(context)] if context else []
    parts.append("msgid " + "\n".join(field(block, "msgid")))
    if plural:
        parts += ["msgid_plural " + "\n".join(plural), prefixed("msgstr[0]", plural)]
    else:
        parts.append(prefixed("msgstr", field(block, "msgid")))
    out.append(comments + "\n".join(parts))
with open(sys.argv[2], "w", encoding="utf-8") as handle:
    handle.write("\n\n".join(out) + "\n")
