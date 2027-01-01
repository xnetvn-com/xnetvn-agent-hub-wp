"""Service-free failure injection for the cleanup of the remote runners."""
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
import os
import shutil
import signal
import subprocess
import tempfile
import time
import unittest

ROOT = Path(__file__).parents[2]
RUNNER = ROOT / "infra/remote/run-real-clients.sh"
REVISION = "a" * 40
# Each runner, the driver it starts and the state file that makes its trap restore.
RUNNERS = {
    "run-settings-privacy-e2e.sh": ("settings-privacy-e2e.php", "settings-privacy/private/wp69/{run}/state.json"),
    "run-key-lifecycle-e2e.sh": ("key-lifecycle-e2e.php", "key-lifecycle/private/wp69/{run}/state.json"),
    "run-http-matrix.sh": ("http-matrix.php", None),
    "run-stolen-key.sh": ("stolen-key-e2e.php", "stolen-key/private/wp69/{run}/state.json"),
}


class ClientCleanupTest(unittest.TestCase):
    def run_fixture(self, remove_fails=False, client_fails=False):
        """Map only fixed lab paths into an isolated disposable directory."""
        with tempfile.TemporaryDirectory() as temporary:
            base = Path(temporary)
            work = base / "work"
            sites = base / "sites"
            commands = base / "commands"
            commands.mkdir()
            (work / "infra/remote").mkdir(parents=True)
            trust = work / ".local/mcp-clients-trust"
            trust.mkdir(parents=True)
            cert = trust / "lab-public-cert.pem"
            cert.write_text("Public certificate fixture; no network use")
            cert.chmod(0o600)
            shutil.copy(RUNNER.parent / "driver-group.sh", work / "infra/remote/driver-group.sh")
            cli = work / "infra/remote/run-wp.sh"
            cli.write_text("#!/bin/bash\nexit 0\n")
            fake_python = commands / "python3"
            fake_python.write_text("#!/bin/bash\nif [[ \"$*\" == *real-clients.py* ]]; then\nmkdir -p '" + str(work / ".local/mcp-clients-run") + "'\nprintf fixture > '" + str(work / ".local/mcp-clients-run/client.json") + "'\nexit " + ("1" if client_fails else "0") + "\nfi\nexec /usr/bin/python3 \"$@\"\n")
            fake_python.chmod(0o700)
            if remove_fails:
                fake_rm = commands / "rm"
                fake_rm.write_text("#!/bin/bash\nexit 1\n")
                fake_rm.chmod(0o700)
            runner = base / "runner.sh"
            runner.write_text(RUNNER.read_text().replace("/work/", str(work) + "/").replace("/sites/", str(sites) + "/"))
            result = subprocess.run(["bash", str(runner)], env={"PATH": str(commands) + ":/usr/bin:/bin", "XNETVN_RTL": "1", "RTL_ALIAS_WP69": "example.test"}, capture_output=True, text=True, timeout=10)
            return result.returncode, (work / ".local/mcp-clients-run").exists()

    def test_success_requires_private_files_absent(self):
        self.assertEqual(self.run_fixture(), (0, False))

    def test_failed_removal_cannot_report_success(self):
        self.assertEqual(self.run_fixture(remove_fails=True), (2, True))

    def test_client_failure_remains_failure_after_cleanup(self):
        self.assertEqual(self.run_fixture(client_fails=True), (1, False))


class DriverGroupTest(unittest.TestCase):
    """A stopped runner must end its driver before it restores the site."""

    def stop_runner(self, runner_name, number):
        """Signal only the runner process, then report the value a late driver leaves behind."""
        driver, state = RUNNERS[runner_name]
        with tempfile.TemporaryDirectory() as temporary:
            base = Path(temporary)
            work, sites, commands = base / "work", base / "sites", base / "commands"
            commands.mkdir()
            (work / "infra/remote").mkdir(parents=True)
            (work / ".local").mkdir()
            (work / ".local/sync-revision").write_text(REVISION)
            (sites / "wp69/wp-content/mu-plugins").mkdir(parents=True)
            value, ready = base / "value", base / "ready"
            value.write_text("ORIGINAL")
            state_path = work / ".local" / state.format(run="run-test") if state else None
            make_state = f"mkdir -p '{state_path.parent}'; printf '{{}}' > '{state_path}'" if state else ":"
            drop_state = f"rm -f '{state_path}'" if state else ":"
            # The driver writes its baseline again and again, like the real catch block.
            (commands / "php").write_text(
                f"#!/bin/bash\n[[ \"$1\" == *{driver} ]] || exit 0\n"
                # A PHP driver restores through its own cleanup action instead of run-wp.sh.
                f"if [[ \"$2\" == cleanup ]]; then printf ORIGINAL > '{value}'; {drop_state}; exit 0; fi\n{make_state}\n"
                f"for _ in $(seq 1 30); do printf BASELINE > '{value}'; printf 1 > '{ready}'; sleep 0.1; done\n"
            )
            (commands / "php").chmod(0o700)
            (work / "infra/remote/run-cached-concurrency.sh").write_text("exit 0\n")
            (work / "infra/remote/run-wp.sh").write_text(
                f"#!/bin/bash\ncase \" $* \" in *' cleanup '*) printf ORIGINAL > '{value}'; {drop_state};; esac\n"
            )
            for name in (runner_name, "driver-group.sh"):
                source = ROOT / "infra/remote" / name
                if source.exists():
                    text = source.read_text().replace("/work/", f"{work}/").replace("/sites/", f"{sites}/")
                    (work / "infra/remote" / name).write_text(text)
            env = {
                "PATH": f"{commands}:/usr/bin:/bin", "XNETVN_RTL": "1", "RTL_ALIAS_WP69": "example.test",
                "XNETVN_REVISION": REVISION, "XNETVN_SP_RUN": "run-test", "XNETVN_KEY_RUN": "run-test",
                "RTL_ALIAS_WP71": "other.test", "XNETVN_SK_RUN": "run-test",
            }
            process = subprocess.Popen(
                ["bash", str(work / "infra/remote" / runner_name), "wp69"],
                env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True,
            )
            try:
                deadline = time.monotonic() + 10
                while not ready.exists() and time.monotonic() < deadline:
                    time.sleep(0.02)
                self.assertTrue(ready.exists(), "the driver never started")
                os.kill(process.pid, number)
                code = process.wait(timeout=20)
                time.sleep(0.5)
                return code, value.read_text()
            finally:
                if process.poll() is None:
                    os.killpg(process.pid, signal.SIGKILL)
                    process.wait()

    def test_a_stopped_runner_leaves_the_original_value(self):
        cases = [(name, number) for name in RUNNERS for number in (signal.SIGTERM, signal.SIGHUP, signal.SIGINT)]
        with ThreadPoolExecutor(max_workers=3) as pool:
            for (name, number), result in zip(cases, pool.map(lambda case: self.stop_runner(*case), cases)):
                with self.subTest(runner=name, signal=number.name):
                    self.assertEqual(result, (128 + number, "ORIGINAL"))

    def test_a_nested_runner_restores_before_the_outer_one_gives_up(self):
        """The inner driver ignores TERM; the outer limit is longer, so the inner restore still runs."""
        with tempfile.TemporaryDirectory() as temporary:
            base = Path(temporary)
            ready, log = base / "ready", base / "log"
            head = f"set -euo pipefail\n. '{ROOT}/infra/remote/driver-group.sh'\n"
            (base / "stuck.sh").write_text(f"trap '' TERM; printf 1 > '{ready}'; for _ in $(seq 1 100); do sleep 0.1; done\n")
            (base / "inner.sh").write_text(
                f"{head}driver_stop_seconds=1\nend() {{ trap - EXIT; stop_driver || true; sleep 1; echo inner >> '{log}'; }}\n"
                f"trap end EXIT\nrun_driver bash '{base}/stuck.sh'\n"
            )
            (base / "outer.sh").write_text(
                f"{head}driver_stop_seconds=8\nend() {{ trap - EXIT; stop_driver || echo survived >> '{log}'; echo outer >> '{log}'; }}\n"
                f"trap end EXIT\nrun_driver bash '{base}/inner.sh'\n"
            )
            process = subprocess.Popen(
                ["bash", str(base / "outer.sh")], stdout=subprocess.DEVNULL, stderr=subprocess.PIPE, text=True, start_new_session=True,
            )
            deadline = time.monotonic() + 10
            while not ready.exists() and time.monotonic() < deadline:
                time.sleep(0.02)
            self.assertTrue(ready.exists(), "the inner driver never started")
            os.kill(process.pid, signal.SIGTERM)
            errors = process.communicate(timeout=30)[1]
            self.assertEqual(log.read_text().split(), ["inner", "outer"])
            self.assertIn("had to be killed", errors)

    def test_a_kept_state_file_blocks_the_next_run(self):
        """A run that could not restore keeps its state; the next run must not take that state as the original."""
        for runner_name, (_, state) in RUNNERS.items():
            if state is None:
                continue
            with self.subTest(runner=runner_name), tempfile.TemporaryDirectory() as temporary:
                base = Path(temporary)
                work, sites = base / "work", base / "sites"
                (work / "infra/remote").mkdir(parents=True)
                (sites / "wp69/wp-content").mkdir(parents=True)
                kept = work / ".local" / state.format(run="run-old")
                kept.parent.mkdir(parents=True)
                kept.write_text("{}")
                (work / ".local/sync-revision").write_text(REVISION)
                for name in (runner_name, "driver-group.sh"):
                    text = (ROOT / "infra/remote" / name).read_text().replace("/work/", f"{work}/").replace("/sites/", f"{sites}/")
                    (work / "infra/remote" / name).write_text(text)
                result = subprocess.run(
                    ["bash", str(work / "infra/remote" / runner_name), "wp69"], text=True, capture_output=True, timeout=20,
                    env={"PATH": "/usr/bin:/bin", "XNETVN_RTL": "1", "RTL_ALIAS_WP69": "example.test", "RTL_ALIAS_WP71": "other.test", "XNETVN_REVISION": REVISION},
                )
                self.assertEqual(result.returncode, 2)
                self.assertIn(str(kept), result.stderr)
                self.assertTrue(kept.exists())


if __name__ == "__main__":
    unittest.main()
