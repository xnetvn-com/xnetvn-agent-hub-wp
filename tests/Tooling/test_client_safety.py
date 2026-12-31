"""Service-free regression tests for private client evidence boundaries."""
import importlib.util
from pathlib import Path
import tempfile
import unittest

SPEC = importlib.util.spec_from_file_location("client_safety", Path(__file__).parents[1] / "E2E/client_safety.py")
safety = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(safety)


class ClientSafetyTest(unittest.TestCase):
    def test_unrelated_cli_failure_never_proves_revocation(self):
        self.assertFalse(safety.revocation_confirmed(1, {}))
        self.assertFalse(safety.revocation_confirmed(1, {"status": "401", "revoked": True, "anonymous": True}))
        self.assertFalse(safety.revocation_confirmed(1, {"status": 401, "revoked": True, "anonymous": False}))
        self.assertFalse(safety.revocation_confirmed(0, {"status": 401, "revoked": True, "anonymous": True}))
        self.assertFalse(safety.revocation_confirmed(1, {"status": 500, "revoked": True, "anonymous": True}))
        self.assertFalse(safety.revocation_confirmed(1, {"status": 401, "revoked": False, "anonymous": True}))
        self.assertTrue(safety.revocation_confirmed(1, {"status": 401, "revoked": True, "anonymous": True}))

    def test_environment_cannot_disable_tls_or_inject_runtime(self):
        env = safety.client_environment({"PATH": "/usr/bin", "NODE_TLS_REJECT_UNAUTHORIZED": "0", "NODE_OPTIONS": "--require attacker", "PYTHONPATH": "/tmp", "SSLKEYLOGFILE": "/tmp/keys", "HTTPS_PROXY": "attacker"})
        self.assertEqual(env, {"PATH": "/usr/bin"})

    def test_private_path_rejects_symlink_ancestor(self):
        with tempfile.TemporaryDirectory() as root:
            base = Path(root)
            (base / "real").mkdir()
            (base / "link").symlink_to(base / "real", target_is_directory=True)
            with self.assertRaises(ValueError):
                safety.require_plain_path(base / "link/new")
            safety.require_plain_path(base / "real/new")
            with self.assertRaises(ValueError):
                safety.require_plain_path(base / "real/../new")

    def test_revoked_call_needs_every_server_record_refused(self):
        refused = {"status": 401, "revoked": True, "anonymous": True, "response": "other"}
        self.assertTrue(safety.revoked_call_refused(1, [refused, refused]))
        self.assertFalse(safety.revoked_call_refused(0, [refused]))
        self.assertFalse(safety.revoked_call_refused(1, []))
        self.assertFalse(safety.revoked_call_refused(1, [refused, {**refused, "status": 200}]))
        self.assertFalse(safety.revoked_call_refused(1, [{**refused, "revoked": False}]))

    def test_execution_delta_counts_only_changed_tools(self):
        before = {"xnetvn/list-posts": 2, "xnetvn/get-site-info": 1}
        self.assertEqual(safety.execution_delta(before, before), {})
        after = {"xnetvn/list-posts": 3, "xnetvn/get-site-info": 1, "xnetvn/create-term": 1}
        self.assertEqual(safety.execution_delta(before, after), {"list-posts": 1, "create-term": 1})
        # PHP encodes an empty array as a list.
        self.assertEqual(safety.execution_delta([], {"xnetvn/list-posts": 1}), {"list-posts": 1})

    def test_group_output_must_match_the_request(self):
        arguments = {"name": "P11 client a"}
        self.assertTrue(safety.group_output_ok("create-term", {"id": 4, "name": "P11 client a"}, arguments, 7))
        self.assertFalse(safety.group_output_ok("create-term", {"id": 4, "name": "other"}, arguments, 7))
        self.assertFalse(safety.group_output_ok("create-term", {"id": "4", "name": "P11 client a"}, arguments, 7))
        self.assertTrue(safety.group_output_ok("get-my-profile", {"id": 7}, {}, 7))
        self.assertFalse(safety.group_output_ok("get-my-profile", {"id": 8}, {}, 7))
        self.assertTrue(safety.group_output_ok("list-terms", {"items": []}, {}, 7))
        self.assertFalse(safety.group_output_ok("list-terms", {"items": None}, {}, 7))
        self.assertFalse(safety.group_output_ok("list-terms", None, {}, 7))
        self.assertFalse(safety.group_output_ok("unknown-tool", {"id": 1}, {}, 7))


if __name__ == "__main__":
    unittest.main()
