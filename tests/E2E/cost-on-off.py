#!/usr/bin/env python3
"""Measure queries, peak memory and server time with the plugin off and on.

Runs in the lab toolbox: cost-on-off.py <wp69|wp71>. Alternates inactive and
active rounds, only ever deactivates (never uninstalls) and leaves the plugin
active. Installs cost-probe-mu-plugin.php for the run and removes it afterwards.
Prints numbers only.
"""

import fcntl
import http.cookiejar
import json
import os
import pathlib
import shutil
import signal
import ssl
import statistics
import subprocess
import sys
import urllib.parse
import urllib.request

site = sys.argv[1]
if os.environ.get("XNETVN_RTL") != "1" or site not in ("wp69", "wp71"):
    sys.exit(2)
env = dict(os.environ)
for line in pathlib.Path("/work/.env").read_text().splitlines():
    if "=" in line and not line.startswith("#"):
        name, value = line.split("=", 1)
        env.setdefault(name, value)
base = "https://" + env["RTL_ALIAS_" + site.upper()]
content = pathlib.Path("/sites") / site / "wp-content"
probe = content / "mu-plugins" / "xnetvn-cost.php"
log = content / "xnetvn-cost.log"
ROUNDS, SAMPLES, WARMUP = 5, 30, 5


def wp(*args):
    return subprocess.run(["bash", "/work/infra/remote/run-wp.sh", site, *args], check=True, capture_output=True, text=True).stdout.strip()


def opener(login):
    context = ssl._create_unverified_context()  # Self-signed lab certificate.
    built = urllib.request.build_opener(urllib.request.HTTPSHandler(context=context), urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
    if login:
        built.open(base + "/wp-login.php", timeout=30).read()
        form = urllib.parse.urlencode({"log": "admin", "pwd": env["RTL_ADMIN_PASSWORD"], "testcookie": "1"}).encode()
        page = built.open(base + "/wp-login.php", form, timeout=30)
        if "wp-admin" not in page.geturl():
            sys.exit("lab administrator login failed")
    return built


# One run per site; a termination must still reach the cleanup below.
lock = open("/work/.local/cost-on-off-" + site + ".lock", "w")
fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
signal.signal(signal.SIGTERM, lambda *_: sys.exit(1))
assert wp("plugin", "is-active", "xnetvn-agent-hub-wp") == ""
url = wp("post", "list", "--post_type=post", "--post_status=publish", "--posts_per_page=1", "--field=url")
if not url:
    sys.exit("no published post to measure")
post = urllib.parse.urlsplit(url)
pages = {
    "front": ("/?", False),
    "post": (post.path + ("?" + post.query + "&" if post.query else "?"), False),
    "admin": ("/wp-admin/index.php?", True),
    "rest": ("/index.php?rest_route=/wp/v2/posts&", False),
}
results = {}
try:
    shutil.copy("/work/tests/E2E/cost-probe-mu-plugin.php", probe)
    for _ in range(ROUNDS):
        for state in ("off", "on"):
            wp("plugin", "deactivate" if state == "off" else "activate", "xnetvn-agent-hub-wp")
            for name, (path, login) in pages.items():
                client = opener(login)
                log.unlink(missing_ok=True)
                for number in range(WARMUP + SAMPLES):
                    tag = name if number >= WARMUP else "warm"
                    client.open(base + path + "xnetvn_cost=" + tag, timeout=30).read()
                for line in log.read_text().splitlines():
                    tag, status, queries, memory, millis, loaded = line.split()
                    if tag != name:
                        continue
                    # The probe must agree with the state being measured.
                    assert status == "200" and int(loaded) == (state == "on"), (name, state, status, loaded)
                    results.setdefault(name, {}).setdefault(state, []).append((int(queries), int(memory), float(millis)))
finally:
    # Files first: a failed activation must not leave the probe behind.
    try:
        probe.unlink(missing_ok=True)
        log.unlink(missing_ok=True)
    finally:
        wp("plugin", "activate", "xnetvn-agent-hub-wp")

report = {"site": site, "rounds": ROUNDS, "samples_per_round": SAMPLES, "pages": {}}
assert sorted(results) == sorted(pages)
for name, states in results.items():
    for state, rows in states.items():
        assert len(rows) == ROUNDS * SAMPLES, (name, state, len(rows))
        queries, memory, millis = zip(*rows)
        quartiles = statistics.quantiles(millis, n=4)
        report["pages"].setdefault(name, {})[state] = {
            "n": len(rows),
            "queries_median": statistics.median(queries),
            "queries_range": [min(queries), max(queries)],
            "peak_kib_median": round(statistics.median(memory) / 1024, 1),
            "server_ms_median": round(statistics.median(millis), 2),
            "server_ms_quartiles": [round(quartiles[0], 2), round(quartiles[2], 2)],
        }
print(json.dumps(report, indent=1))
