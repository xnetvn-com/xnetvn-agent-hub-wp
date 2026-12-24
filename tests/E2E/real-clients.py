"""Run published MCP CLI applications; export only bounded boolean evidence."""
import base64
import hashlib
import json
import os
import re
import subprocess
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
from client_safety import client_environment, require_plain_path, revocation_confirmed

UNIFORM_TEXT = "The tool is unavailable."
CLIENTS = ("inspector", "fastmcp")
RECORD_KEYS = (
    "method",
    "tool",
    "status",
    "response",
    "revoked",
    "anonymous",
    "site_unbound",
    "human_user",
    "site_blog",
)
RECORD_KEY_SET = frozenset(RECORD_KEYS)
METHODS = frozenset(("tools/call", "tools/list", "other"))
RESPONSES = frozenset(("uniform_unavailable", "coded_unavailable", "jsonrpc_error", "result", "other"))
PHASE_RE = re.compile(r"[a-f0-9]{32}")
TOOL_RE = re.compile(r"(?:agent_)?xnetvn-(?:delete-user|create-user|get-ability-info|get-site-info)")
MAX_RECORDS = 8
MAX_PHASES = 64
BOOL_KEYS = (
    "server_phase_match",
    "server_client_match",
    "server_tool_match",
    "server_unavailable_envelope",
    "server_overflow",
    "client_json_parsed",
    "client_exact_refusal",
    "client_protocol_error",
    "client_transport_failure",
)
EXIT_CLASSES = frozenset(
    ("not_run", "zero", "inspector_pinned_5", "fastmcp_pinned_1", "other_nonzero")
)
NEGATIVE_CASES = (
    "generic_jsonrpc_error",
    "generic_is_error",
    "wrong_json_path",
    "wrong_tool",
    "wrong_phase",
    "wrong_client",
    "duplicate_records",
    "local_usage_exit",
    "nonzero_no_body",
    "transport_no_json",
    "overflow",
    "server_unavailable_mismatch",
    "inspector_unlisted_local_refusal",
    "fastmcp_unlisted_local_refusal",
)
LISTED_POSITIVE_PROBES = (
    "xnetvn-get-site-info",
    "xnetvn-list-posts",
    "xnetvn-get-session-info",
)
# A listed tool that must refuse this argument: the envelope permits the target,
# but the tier of the read key hides it.
LISTED_DENIED_PROBE = "xnetvn-get-ability-info"
LISTED_DENIED_ARGUMENTS = {"name": "xnetvn/create-post"}
LISTED_DENIED_CONTROL = {"name": "xnetvn/get-site-info"}
UNLISTED_PROBES = ("xnetvn-delete-user", "xnetvn-create-user")
# The tier of the read key hides the real write tools; the envelope hides the other names from every key.
LISTED_REQUIRED_ABSENT_PROBES = (
    "xnetvn-create-post",
    "xnetvn-bulk-update-posts",
    "xnetvn-delete-post",
    "xnetvn-fixture-read",
    "xnetvn-fixture-write",
    "xnetvn-fixture-bulk",
    *UNLISTED_PROBES,
)
UNLISTED_ALLOWED_METHODS = frozenset(("tools/list", "other"))
# The envelope refusal is uniform; the ability layer prefixes its reason code.
CODED_TEXT = "tool_unavailable: " + UNIFORM_TEXT
REFUSAL_TEXTS = {"uniform_unavailable": UNIFORM_TEXT, "coded_unavailable": CODED_TEXT}


# The inspector prints the server identity of the protocol, fastmcp does not.
PLUGIN_VERSION = re.search(
    r"^ \* Version:\s+(\S+)$",
    (Path(__file__).resolve().parents[2] / "xnetvn-agent-hub-wp.php").read_text(),
    re.MULTILINE,
).group(1)
SERVER_META = {
    "io.modelcontextprotocol/serverInfo": {"name": "xNetVN Agent Hub WP", "version": PLUGIN_VERSION}
}
# Requests one pinned client sends with a revoked key: fastmcp falls back to a second handshake.
HUMAN_REVOCATION_REQUESTS = {"inspector": 1, "fastmcp": 2}


def inspector_refusal(text):
    result = {"content": [{"type": "text", "text": text}], "isError": True}
    return {"result": {"_meta": SERVER_META, **result} if text == CODED_TEXT else result}


def fastmcp_refusal(text):
    return {"content": [{"type": "text", "text": text}], "is_error": True}


INSPECTOR_EXPECTED = inspector_refusal(UNIFORM_TEXT)
FASTMCP_EXPECTED = fastmcp_refusal(UNIFORM_TEXT)

RUN = None
TOOLS = None
env = {}
state = {}
phase = "startup"


class EvidenceError(RuntimeError):
    """Bounded failure classification without raw output or credentials."""

    def __init__(self, classification, *, flags=None, exit_class="not_run"):
        super().__init__(classification)
        self.classification = classification
        self.flags = _default_bool_flags()
        if isinstance(flags, dict):
            for key in BOOL_KEYS:
                if type(flags.get(key)) is bool:
                    self.flags[key] = flags[key]
        self.exit_class = exit_class if exit_class in EXIT_CLASSES else "other_nonzero"


class ClientRun:
    """One bounded client process result; raw output never leaves verification."""

    __slots__ = ("client", "code", "stdout", "stderr", "body", "json_parsed")

    def __init__(self, client, code, stdout, stderr):
        self.client = client
        self.code = code
        self.stdout = stdout
        self.stderr = stderr
        self.body = None
        self.json_parsed = False
        if isinstance(stdout, str) and stdout:
            try:
                self.body = json.loads(stdout)
                self.json_parsed = True
            except (TypeError, ValueError):
                self.body = None
                self.json_parsed = False


def _default_bool_flags():
    return {key: False for key in BOOL_KEYS}


def _is_int(value):
    return type(value) is int


def _is_bool(value):
    return type(value) is bool


def _strict_json_equal(actual, expected):
    if type(actual) is not type(expected):
        return False
    if isinstance(expected, dict):
        if set(actual.keys()) != set(expected.keys()):
            return False
        return all(_strict_json_equal(actual[key], expected[key]) for key in expected)
    if isinstance(expected, list):
        return len(actual) == len(expected) and all(
            _strict_json_equal(left, right) for left, right in zip(actual, expected)
        )
    return actual == expected


def listed_probe_required_absent(listed_targets, required_absent):
    absent = frozenset(required_absent)
    return [target for target in listed_targets if target in absent]


def listed_probe_plan_issues(canonical_names):
    if not isinstance(canonical_names, (list, tuple)) or any(
        not isinstance(name, str) for name in canonical_names
    ):
        return list(LISTED_POSITIVE_PROBES), list(LISTED_REQUIRED_ABSENT_PROBES)
    present = set(canonical_names)
    missing = [name for name in LISTED_POSITIVE_PROBES if name not in present]
    exposed = [name for name in LISTED_REQUIRED_ABSENT_PROBES if name in present]
    return missing, exposed


def select_listed_positive_probes(canonical_names):
    if not isinstance(canonical_names, (list, tuple)):
        return []
    present = {name for name in canonical_names if isinstance(name, str)}
    return [name for name in LISTED_POSITIVE_PROBES if name in present]


def verify_list_posts_output(data):
    if not isinstance(data, dict):
        return False
    return (
        isinstance(data.get("items"), list)
        and _is_int(data.get("total"))
        and data["total"] >= 0
        and _is_int(data.get("total_pages"))
        and data["total_pages"] >= 0
        and _is_int(data.get("page"))
        and data["page"] >= 1
    )


def verify_listed_positive_output(name, data, principal, expected_user, expected_site_blog):
    if name == "xnetvn-get-site-info":
        return (
            isinstance(data, dict)
            and isinstance(data.get("name"), str)
            and bool(data["name"])
            and isinstance(data.get("wp_version"), str)
            and bool(data["wp_version"])
            and isinstance(data.get("url"), str)
            and data["url"].startswith("http")
        )
    if name == "xnetvn-list-posts":
        return verify_list_posts_output(data)
    if name == "xnetvn-get-session-info":
        if not isinstance(data, dict):
            return False
        if principal == "user":
            user = data.get("user")
            session_principal = data.get("principal")
            key = data.get("key")
            return (
                _is_int(expected_user)
                and expected_user > 0
                and isinstance(user, dict)
                and _is_int(user.get("id"))
                and user["id"] == expected_user
                and isinstance(session_principal, dict)
                and session_principal.get("type") == "user"
                and _is_int(session_principal.get("user_id"))
                and session_principal["user_id"] == expected_user
                and isinstance(key, dict)
                and key.get("tier_max") == "read"
            )
        if principal == "site":
            session_principal = data.get("principal")
            return (
                _is_int(expected_site_blog)
                and expected_site_blog > 0
                and data.get("user") is None
                and isinstance(session_principal, dict)
                and session_principal.get("type") == "site"
                and _is_int(session_principal.get("blog_id"))
                and session_principal["blog_id"] == expected_site_blog
            )
    return False


def exit_class_for(client, code):
    if not _is_int(code):
        return "not_run"
    if client == "inspector" and code == 5:
        return "inspector_pinned_5"
    if client == "fastmcp" and code == 1:
        return "fastmcp_pinned_1"
    if code == 0:
        return "zero"
    return "other_nonzero"


def fresh_phase_token(symbolic_phase, control):
    if not isinstance(symbolic_phase, str) or not symbolic_phase or not isinstance(control, str) or not control:
        raise EvidenceError("invalid_phase", exit_class="not_run")
    return hashlib.sha256((symbolic_phase + control).encode("utf-8")).hexdigest()[:32]


def evidence_headers(client, control, token):
    return {
        "X-Xnetvn-Test-Control": control,
        "X-Xnetvn-Test-Client": client,
        "X-Xnetvn-Test-Phase": token,
    }


def merge_headers(config, extra):
    if not isinstance(config, dict) or not isinstance(extra, dict):
        raise EvidenceError("harness_error", exit_class="not_run")
    servers = config.get("mcpServers")
    if not isinstance(servers, dict):
        raise EvidenceError("harness_error", exit_class="not_run")
    agent = servers.get("agent")
    if not isinstance(agent, dict):
        raise EvidenceError("harness_error", exit_class="not_run")
    headers = agent.get("headers")
    if not isinstance(headers, dict):
        raise EvidenceError("harness_error", exit_class="not_run")
    headers.update(extra)
    return config


def add_headers(config_file, extra):
    """Add only fixed evidence headers to a private 0600 client config."""
    config = json.loads(Path(config_file).read_text())
    config = merge_headers(config, extra)
    Path(config_file).write_text(json.dumps(config))


def invoke(client, method, name=None, config=None, arguments=None):
    """Only fixed application/config arguments; no credential-bearing argv or output."""
    global RUN, TOOLS, env
    config = RUN / (client + ".json") if config is None else Path(config)
    if client == "inspector":
        argv = [
            str(TOOLS / "node/node_modules/.bin/mcp-inspector"),
            "--cli",
            "--config",
            str(config),
            "--server",
            "agent",
            "--method",
            method,
            "--format",
            "json",
            "--stored-auth-only",
        ]
        if name:
            argv += ["--tool-name", name]
            for key, value in (arguments or {}).items():
                argv += ["--tool-arg", key + "=" + value]
    else:
        argv = [
            str(TOOLS / "python/bin/fastmcp"),
            "list" if method == "tools/list" else "call",
            str(config),
        ]
        if name:
            argv += [name]
            if arguments:
                argv += ["--input-json", json.dumps(arguments)]
        argv += ["--json", "--timeout", "15", "--auth", "none"]
    try:
        result = subprocess.run(argv, env=env, capture_output=True, text=True, timeout=40)
    except subprocess.TimeoutExpired:
        raise EvidenceError(
            "client_transport_failure",
            flags={"client_transport_failure": True},
            exit_class="not_run",
        )
    except OSError:
        raise EvidenceError(
            "client_transport_failure",
            flags={"client_transport_failure": True},
            exit_class="not_run",
        )
    if len(result.stdout) > 1048576 or len(result.stderr) > 1048576:
        raise EvidenceError(
            "client_output_limit",
            flags={"client_transport_failure": True},
            exit_class="not_run",
        )
    return ClientRun(client, result.returncode, result.stdout, result.stderr)


def logical(client, body):
    """Use each published application's verified JSON shape only."""
    record = body.get("result", {}) if client == "inspector" else body
    return record.get("structuredContent", record.get("structured_content")) if isinstance(record, dict) else None


def fixture(action, *extra):
    """Invoke one fixed owned fixture action, never with a credential argument."""
    argv = [
        "bash",
        "/work/infra/remote/run-wp.sh",
        "wp69",
        "eval-file",
        "/work/tests/E2E/http-fixture.php",
        action,
    ]
    argv += [str(item) for item in extra]
    argv += ["--use-include"]
    try:
        result = subprocess.run(argv, capture_output=True, text=True, timeout=20)
    except (OSError, subprocess.TimeoutExpired):
        raise EvidenceError("fixture_action_failed", exit_class="not_run")
    if result.returncode != 0:
        raise EvidenceError("fixture_action_failed", exit_class="not_run")
    return result.stdout


def fixture_json(action, *extra):
    """Parse only the final bounded JSON line of a fixed fixture action."""
    lines = [line for line in fixture(action, *extra).splitlines() if line.strip()]
    if not lines:
        raise EvidenceError("fixture_action_failed", exit_class="not_run")
    try:
        return json.loads(lines[-1])
    except ValueError:
        raise EvidenceError("fixture_action_failed", exit_class="not_run")


def validate_record(record):
    if not isinstance(record, dict) or set(record.keys()) != RECORD_KEY_SET:
        return False
    if record["method"] not in METHODS:
        return False
    if not isinstance(record["tool"], str):
        return False
    if record["tool"] != "" and TOOL_RE.fullmatch(record["tool"]) is None:
        return False
    if not _is_int(record["status"]):
        return False
    if record["response"] not in RESPONSES:
        return False
    for key in ("revoked", "anonymous", "site_unbound"):
        if not _is_bool(record[key]):
            return False
    for key in ("human_user", "site_blog"):
        if not _is_int(record[key]):
            return False
    return True


def parse_option(raw):
    if raw == []:
        return {}
    if not isinstance(raw, dict):
        raise ValueError("malformed option")
    for client, bucket in raw.items():
        if client not in CLIENTS:
            raise ValueError("unknown client")
        if not isinstance(bucket, dict) or set(bucket.keys()) != {"phases", "overflow"}:
            raise ValueError("malformed client bucket")
        if not _is_bool(bucket["overflow"]):
            raise ValueError("malformed client overflow")
        phases = bucket["phases"]
        if not isinstance(phases, dict) or len(phases) > MAX_PHASES:
            raise ValueError("malformed phases")
        for phase_token, phase_bucket in phases.items():
            if not isinstance(phase_token, str) or PHASE_RE.fullmatch(phase_token) is None:
                raise ValueError("malformed phase key")
            if not isinstance(phase_bucket, dict) or set(phase_bucket.keys()) != {"records", "overflow"}:
                raise ValueError("malformed phase bucket")
            if not _is_bool(phase_bucket["overflow"]):
                raise ValueError("malformed phase overflow")
            records = phase_bucket["records"]
            if not isinstance(records, list) or len(records) > MAX_RECORDS:
                raise ValueError("malformed records")
            for record in records:
                if not validate_record(record):
                    raise ValueError("malformed record")
    return raw


def _server_flags(raw, client, token, tool=None):
    flags = _default_bool_flags()
    if not isinstance(raw, dict) or raw == []:
        return flags
    if client in raw:
        flags["server_client_match"] = True
    for bucket in raw.values():
        if not isinstance(bucket, dict):
            continue
        if bucket.get("overflow") is True:
            flags["server_overflow"] = True
        phases = bucket.get("phases")
        if not isinstance(phases, dict):
            continue
        if len(phases) > MAX_PHASES:
            flags["server_overflow"] = True
        for phase_bucket in phases.values():
            if not isinstance(phase_bucket, dict):
                continue
            if phase_bucket.get("overflow") is True:
                flags["server_overflow"] = True
            records = phase_bucket.get("records")
            if isinstance(records, list) and len(records) > MAX_RECORDS:
                flags["server_overflow"] = True
    bucket = raw.get(client)
    if isinstance(bucket, dict):
        phases = bucket.get("phases")
        if isinstance(phases, dict) and token in phases:
            flags["server_phase_match"] = True
            phase_bucket = phases[token]
            if isinstance(phase_bucket, dict):
                if phase_bucket.get("overflow") is True:
                    flags["server_overflow"] = True
                records = phase_bucket.get("records")
                if isinstance(records, list):
                    for record in records:
                        if not isinstance(record, dict):
                            continue
                        if tool is not None and record.get("method") == "tools/call" and record.get("tool") == tool:
                            flags["server_tool_match"] = True
                        if record.get("response") in REFUSAL_TEXTS:
                            flags["server_unavailable_envelope"] = True
    return flags


def _select_bucket(raw, client, token, tool=None):
    flags = _server_flags(raw, client, token, tool)
    if not isinstance(token, str) or PHASE_RE.fullmatch(token) is None:
        raise EvidenceError("invalid_phase", flags=flags, exit_class="not_run")
    try:
        parsed = parse_option(raw)
    except (TypeError, ValueError):
        raise EvidenceError("server_evidence_malformed", flags=flags, exit_class="not_run")
    if flags["server_overflow"]:
        flags["server_overflow"] = True
        raise EvidenceError("server_evidence_overflow", flags=flags, exit_class="not_run")
    if client not in parsed:
        raise EvidenceError("wrong_client", flags=flags, exit_class="not_run")
    phases = parsed[client]["phases"]
    if token not in phases:
        raise EvidenceError("wrong_phase", flags=flags, exit_class="not_run")
    phase_bucket = phases[token]
    if phase_bucket["overflow"]:
        flags["server_overflow"] = True
        raise EvidenceError("server_evidence_overflow", flags=flags, exit_class="not_run")
    return phase_bucket["records"], flags


def select_higher_tier(
    raw, client, token, tool, *, expected_user=None, expected_site_blog=None, refusal="uniform_unavailable"
):
    records, flags = _select_bucket(raw, client, token, tool)
    call_records = [record for record in records if record["method"] == "tools/call"]
    if not call_records:
        raise EvidenceError("wrong_tool", flags=flags, exit_class="not_run")
    if len(call_records) > 1:
        raise EvidenceError("duplicate_records", flags=flags, exit_class="not_run")
    record = call_records[0]
    if record["tool"] != tool:
        raise EvidenceError("wrong_tool", flags=flags, exit_class="not_run")
    if record["response"] == "jsonrpc_error":
        raise EvidenceError("generic_jsonrpc_error", flags=flags, exit_class="not_run")
    if record["response"] != refusal:
        raise EvidenceError("server_unavailable_mismatch", flags=flags, exit_class="not_run")
    if (
        record["status"] != 200
        or record["revoked"] is not False
        or record["anonymous"] is not False
        or record["site_unbound"] is not False
    ):
        raise EvidenceError("server_unavailable_mismatch", flags=flags, exit_class="not_run")
    if expected_user is not None:
        if not _is_int(expected_user) or expected_user <= 0:
            raise EvidenceError("principal_evidence_missing", flags=flags, exit_class="not_run")
        if record["human_user"] != expected_user:
            raise EvidenceError("server_identity_mismatch", flags=flags, exit_class="not_run")
    if expected_site_blog is not None:
        if not _is_int(expected_site_blog) or expected_site_blog <= 0:
            raise EvidenceError("principal_evidence_missing", flags=flags, exit_class="not_run")
        if record["human_user"] != 0 or record["site_blog"] != expected_site_blog:
            raise EvidenceError("server_identity_mismatch", flags=flags, exit_class="not_run")
    return record


def select_revocation(raw, client, token, *, site=False, expected_tool=None):
    records, flags = _select_bucket(raw, client, token, expected_tool)
    if site:
        if not isinstance(expected_tool, str) or not expected_tool:
            raise EvidenceError("revocation_unconfirmed", flags=flags, exit_class="not_run")
        matches = [
            record
            for record in records
            if record["status"] == 401
            and record["site_unbound"] is True
            and record["anonymous"] is True
            and (
                (record["method"] == "tools/call" and record["tool"] == expected_tool)
                or (record["method"] == "other" and record["tool"] == "")
            )
        ]
    else:
        matches = [
            record
            for record in records
            if record["method"] in ("tools/list", "other")
            and record["tool"] == ""
            and record["status"] == 401
            and record["revoked"] is True
            and record["anonymous"] is True
        ]
    expected = 1 if site else HUMAN_REVOCATION_REQUESTS[client]
    if len(matches) > expected:
        raise EvidenceError("duplicate_records", flags=flags, exit_class="not_run")
    # Every request of a revoked human key must be refused, not only one of them.
    if len(matches) != expected or (not site and len(records) != expected):
        raise EvidenceError("revocation_unconfirmed", flags=flags, exit_class="not_run")
    return matches[0]


def site_revocation_confirmed(code, evidence):
    return (
        code != 0
        and isinstance(evidence, dict)
        and _is_int(evidence.get("status"))
        and evidence["status"] == 401
        and evidence.get("site_unbound") is True
        and evidence.get("anonymous") is True
    )


def _inspector_stderr_code(stderr):
    if not isinstance(stderr, str):
        return None
    payload = []
    for line in stderr.splitlines():
        stripped = line.strip()
        if not stripped or stripped.startswith("[mcp-inspector]"):
            continue
        payload.append(stripped)
    if len(payload) != 1:
        return None
    try:
        body = json.loads(payload[0])
    except ValueError:
        return None
    if not isinstance(body, dict):
        return None
    error = body.get("error")
    if not isinstance(error, dict):
        return None
    code = error.get("code")
    return code if isinstance(code, str) else None


def _looks_like_usage(run):
    for text in (run.stdout, run.stderr):
        if not isinstance(text, str):
            continue
        for line in text.splitlines():
            if line.strip().lower().startswith("usage:"):
                return True
    return False


def _fastmcp_unlisted_text(stdout):
    if not isinstance(stdout, str):
        return False
    stripped = stdout.strip()
    return stripped.startswith("Error: Tool ") and "not found" in stripped


def classify_client_refusal(client, run, refusal="uniform_unavailable"):
    flags = {
        "client_json_parsed": bool(run.json_parsed),
        "client_exact_refusal": False,
        "client_protocol_error": False,
        "client_transport_failure": False,
    }
    exit_class = exit_class_for(client, run.code)
    if client == "inspector":
        stderr_code = _inspector_stderr_code(run.stderr)
        if run.code == 5 and run.stdout.strip() == "" and stderr_code == "tool_not_found":
            return "client_local_unlisted_refusal", flags, exit_class
        if run.code == 2 or _looks_like_usage(run):
            return "local_usage_exit", flags, exit_class
        if run.code != 5:
            if run.stdout.strip() == "" and run.stderr.strip() == "" and run.code != 0:
                return "nonzero_no_body", flags, exit_class
            if not run.json_parsed:
                if run.code == 0:
                    return "exit_class_mismatch", flags, exit_class
                flags["client_transport_failure"] = True
                return "transport_no_json", flags, exit_class
            flags["client_protocol_error"] = True
            return "exit_class_mismatch", flags, exit_class
        if not run.json_parsed:
            if run.stdout.strip() == "" and run.stderr.strip() == "":
                return "nonzero_no_body", flags, exit_class
            if run.stdout.strip() == "" and stderr_code in ("tool_is_error", "tool_not_found"):
                return "nonzero_no_body", flags, exit_class
            flags["client_transport_failure"] = True
            return "transport_no_json", flags, exit_class
        body = run.body
        if _strict_json_equal(body, inspector_refusal(REFUSAL_TEXTS[refusal])) and stderr_code == "tool_is_error":
            flags["client_exact_refusal"] = True
            return None, flags, exit_class
        flags["client_protocol_error"] = True
        if isinstance(body, dict):
            if "error" in body:
                return "generic_jsonrpc_error", flags, exit_class
            result = body.get("result")
            if isinstance(result, dict) and result.get("isError") is True:
                return "generic_is_error", flags, exit_class
        return "wrong_json_path", flags, exit_class
    if run.code == 2 or _looks_like_usage(run):
        return "local_usage_exit", flags, exit_class
    if run.code == 1 and run.stderr == "" and not run.json_parsed and _fastmcp_unlisted_text(run.stdout):
        return "client_local_unlisted_refusal", flags, exit_class
    if run.code != 1:
        if run.stdout.strip() == "" and run.stderr.strip() == "" and run.code != 0:
            return "nonzero_no_body", flags, exit_class
        if not run.json_parsed:
            if run.code == 0:
                return "exit_class_mismatch", flags, exit_class
            flags["client_transport_failure"] = True
            return "transport_no_json", flags, exit_class
        flags["client_protocol_error"] = True
        return "exit_class_mismatch", flags, exit_class
    if run.stderr != "":
        if not run.json_parsed and run.stdout.strip() != "":
            flags["client_transport_failure"] = True
            return "transport_no_json", flags, exit_class
        flags["client_protocol_error"] = True
        return "client_protocol_error", flags, exit_class
    if not run.json_parsed:
        if run.stdout.strip() == "":
            return "nonzero_no_body", flags, exit_class
        flags["client_transport_failure"] = True
        return "transport_no_json", flags, exit_class
    body = run.body
    if _strict_json_equal(body, fastmcp_refusal(REFUSAL_TEXTS[refusal])) and run.stderr == "":
        flags["client_exact_refusal"] = True
        return None, flags, exit_class
    flags["client_protocol_error"] = True
    if isinstance(body, dict):
        if "error" in body:
            return "generic_jsonrpc_error", flags, exit_class
        if body.get("is_error") is True:
            return "generic_is_error", flags, exit_class
    return "wrong_json_path", flags, exit_class


def verify_listed_probe(
    raw, client, token, tool, run, *, expected_user=None, expected_site_blog=None, refusal="uniform_unavailable"
):
    server_error = None
    selected = None
    try:
        selected = select_higher_tier(
            raw,
            client,
            token,
            tool,
            expected_user=expected_user,
            expected_site_blog=expected_site_blog,
            refusal=refusal,
        )
    except EvidenceError as error:
        server_error = error
    classification, client_flags, exit_class = classify_client_refusal(client, run, refusal)
    base_flags = server_error.flags if server_error is not None else _server_flags(raw, client, token, tool)
    merged = {key: bool(base_flags.get(key, False) or client_flags.get(key, False)) for key in BOOL_KEYS}
    if classification == "client_local_unlisted_refusal":
        raise EvidenceError("client_local_unlisted_refusal", flags=merged, exit_class=exit_class)
    if server_error is not None:
        raise EvidenceError(server_error.classification, flags=merged, exit_class=exit_class)
    if classification is not None:
        raise EvidenceError(classification, flags=merged, exit_class=exit_class)
    return selected


def verify_unlisted_probe(raw, client, token, tool, run):
    classification, client_flags, exit_class = classify_client_refusal(client, run)
    server_error = None
    records = None
    base_flags = _server_flags(raw, client, token, tool)
    try:
        records, base_flags = _select_bucket(raw, client, token, tool)
    except EvidenceError as error:
        server_error = error
        base_flags = error.flags
    merged = {
        key: bool(base_flags.get(key, False) or client_flags.get(key, False))
        for key in BOOL_KEYS
    }
    if classification is None:
        raise EvidenceError("unexpected_listed_refusal", flags=merged, exit_class=exit_class)
    if classification != "client_local_unlisted_refusal":
        raise EvidenceError(classification, flags=merged, exit_class=exit_class)
    if server_error is not None:
        raise EvidenceError(server_error.classification, flags=merged, exit_class=exit_class)
    methods = [record["method"] for record in records]
    if "tools/call" in methods or merged["server_tool_match"]:
        raise EvidenceError("unexpected_server_call", flags=merged, exit_class=exit_class)
    if not methods or any(method not in UNLISTED_ALLOWED_METHODS for method in methods):
        raise EvidenceError("unlisted_phase_mismatch", flags=merged, exit_class=exit_class)
    if (
        merged["server_tool_match"] is not False
        or merged["server_unavailable_envelope"] is not False
    ):
        raise EvidenceError("unexpected_server_denial", flags=merged, exit_class=exit_class)
    return "client_local_unlisted_refusal", merged, exit_class


def failure_diagnostic(phase_label, error):
    if not isinstance(error, EvidenceError):
        error = EvidenceError("harness_error", exit_class="not_run")
    safe_phase = (
        phase_label
        if isinstance(phase_label, str) and re.fullmatch(r"[a-z0-9_-]{1,128}", phase_label)
        else "unknown_phase"
    )
    classification = (
        error.classification
        if isinstance(error.classification, str) and re.fullmatch(r"[a-z0-9_]{1,64}", error.classification)
        else "harness_error"
    )
    diagnostic = {
        "failed_phase": safe_phase,
        "failure_classification": classification,
    }
    for key in BOOL_KEYS:
        value = error.flags.get(key, False)
        diagnostic[key] = value if type(value) is bool else False
    diagnostic["exit_class"] = error.exit_class if error.exit_class in EXIT_CLASSES else "other_nonzero"
    return diagnostic


def main():
    global phase, RUN, TOOLS, env, state
    phase = "startup"
    RUN = Path("/work/.local/mcp-clients-run")
    TOOLS = Path("/work/.local/mcp-clients-tools-v2")
    state = json.loads(Path("/work/.local/http-matrix/state.json").read_text())
    host = "wp69" if os.environ.get("XNETVN_CLIENT_TLS_FIXTURE") == "1" else os.environ["RTL_ALIAS_WP69"]
    env = client_environment(os.environ)
    env.update(
        {
            "MCP_INSPECTOR_SECRET_STORE": "memory",
            "MCP_STORAGE_DIR": str(RUN / "storage"),
            "MCP_CLIENT_CONFIG_PATH": str(RUN / "client.json"),
            "NO_COLOR": "1",
            "HOME": str(RUN),
            "XDG_CONFIG_HOME": str(RUN / "config"),
            "XDG_CACHE_HOME": str(RUN / "cache"),
        }
    )
    require_plain_path(RUN)
    require_plain_path(TOOLS)
    if RUN.is_symlink() or not RUN.is_dir() or RUN.stat().st_mode & 0o777 != 0o700:
        raise EvidenceError("client_transport_failure", exit_class="not_run")
    for client in CLIENTS:
        config = RUN / (client + ".json")
        if config.is_symlink() or config.stat().st_mode & 0o777 != 0o600:
            raise EvidenceError("client_transport_failure", exit_class="not_run")
    phase = "certificate"
    # Provision this public certificate via the trusted lab/operator channel, never from the peer.
    certificate = Path("/work/.local/mcp-clients-trust/lab-public-cert.pem")
    require_plain_path(certificate)
    if not certificate.is_file() or certificate.stat().st_mode & 0o777 != 0o600:
        raise EvidenceError("client_transport_failure", exit_class="not_run")
    import socket
    import ssl

    context = ssl.create_default_context(cafile=str(certificate))
    # Pin the protocol floor explicitly so the reviewed policy does not depend on
    # the interpreter default.
    context.minimum_version = ssl.TLSVersion.TLSv1_2
    with socket.create_connection((host, 443), timeout=10) as connection:
        with context.wrap_socket(connection, server_hostname=host):
            pass
    env["NODE_EXTRA_CA_CERTS"] = str(certificate)
    env["SSL_CERT_FILE"] = str(certificate)
    reports = {}
    control = state.get("control")
    if not isinstance(control, str) or not control:
        raise EvidenceError("principal_evidence_missing", exit_class="not_run")
    for client in CLIENTS:
        config = RUN / (client + ".json")
        phase = client + "_list"
        result = invoke(client, "tools/list", config=config)
        if result.code != 0 or not isinstance(result.body, dict):
            raise EvidenceError(
                "client_protocol_error",
                flags={
                    "client_json_parsed": result.json_parsed,
                    "client_protocol_error": result.json_parsed,
                    "client_transport_failure": not result.json_parsed,
                },
                exit_class=exit_class_for(client, result.code),
            )
        tools = result.body.get("result", result.body).get("tools", []) if isinstance(result.body.get("result", result.body), dict) else []
        names = [item.get("name") for item in tools if isinstance(item, dict) and isinstance(item.get("name"), str)]
        prefix = "agent_" if names and all(name.startswith("agent_") for name in names) else ""
        canonical = [name[len(prefix):] if prefix and name.startswith(prefix) else name for name in names]
        selected_listed = select_listed_positive_probes(canonical)
        missing_listed, exposed_listed = listed_probe_plan_issues(canonical)
        if listed_probe_required_absent(LISTED_POSITIVE_PROBES, LISTED_REQUIRED_ABSENT_PROBES):
            raise EvidenceError(
                "listed_probe_required_absent",
                flags={"client_json_parsed": bool(result.json_parsed)},
                exit_class=exit_class_for(client, result.code),
            )
        if (
            missing_listed
            or exposed_listed
            or LISTED_DENIED_PROBE not in canonical
            or selected_listed != list(LISTED_POSITIVE_PROBES)
        ):
            raise EvidenceError(
                "client_protocol_error",
                flags={
                    "client_json_parsed": bool(result.json_parsed),
                    "client_protocol_error": True,
                },
                exit_class=exit_class_for(client, result.code),
            )
        expected_user = state.get("users", {}).get("owner")
        phase_labels = {
            "xnetvn-get-site-info": client + "_site_info",
            "xnetvn-list-posts": client + "_list_posts",
            "xnetvn-get-session-info": client + "_session",
        }
        for listed_probe in selected_listed:
            phase = phase_labels[listed_probe]
            result = invoke(client, "tools/call", prefix + listed_probe, config=config)
            data = logical(client, result.body) if isinstance(result.body, dict) else None
            if result.code != 0 or not verify_listed_positive_output(
                listed_probe,
                data,
                "user",
                expected_user,
                None,
            ):
                if listed_probe == "xnetvn-get-session-info":
                    classification = "principal_evidence_missing"
                    protocol_error = bool(result.json_parsed)
                else:
                    classification = "client_protocol_error"
                    protocol_error = True
                raise EvidenceError(
                    classification,
                    flags={
                        "client_json_parsed": bool(result.json_parsed),
                        "client_protocol_error": protocol_error,
                    },
                    exit_class=exit_class_for(client, result.code),
                )
        # The same listed tool succeeds for a visible ability and refuses a hidden one.
        requested_tool = prefix + LISTED_DENIED_PROBE
        phase = client + "_listed_control"
        result = invoke(client, "tools/call", requested_tool, config=config, arguments=LISTED_DENIED_CONTROL)
        data = logical(client, result.body) if isinstance(result.body, dict) else None
        if result.code != 0 or not isinstance(data, dict) or data.get("name") != LISTED_DENIED_CONTROL["name"]:
            raise EvidenceError(
                "client_protocol_error",
                flags={
                    "client_json_parsed": bool(result.json_parsed),
                    "client_protocol_error": True,
                },
                exit_class=exit_class_for(client, result.code),
            )
        phase = client + "_listed_denied"
        token = fresh_phase_token(phase, control)
        add_headers(config, evidence_headers(client, control, token))
        result = invoke(client, "tools/call", requested_tool, config=config, arguments=LISTED_DENIED_ARGUMENTS)
        verify_listed_probe(
            fixture_json("client-denials"),
            client,
            token,
            requested_tool,
            result,
            expected_user=expected_user,
            refusal="coded_unavailable",
        )
        for probe in UNLISTED_PROBES:
            phase = client + "_denied_" + probe
            token = fresh_phase_token(phase, control)
            add_headers(config, evidence_headers(client, control, token))
            requested_tool = prefix + probe
            result = invoke(client, "tools/call", requested_tool, config=config)
            raw = fixture_json("client-denials")
            verify_unlisted_probe(
                raw,
                client,
                token,
                requested_tool,
                result,
            )
        reports[client] = {
            "scoped_list": True,
            "site_info": True,
            "list_posts": True,
            "session_info": True,
            "higher_tiers_hidden": True,
            "listed_denied": True,
            "unlisted_client_local_refusal": True,
        }
    phase = "revoke"
    fixture("revoke-read")
    for client in CLIENTS:
        phase = client + "_revoked"
        token = fresh_phase_token(phase, control)
        config_file = RUN / (client + ".json")
        add_headers(config_file, evidence_headers(client, control, token))
        result = invoke(client, "tools/list", config=config_file)
        raw = fixture_json("client-denials")
        try:
            selected = select_revocation(raw, client, token, site=False)
        except EvidenceError as error:
            flags = dict(error.flags)
            flags["client_json_parsed"] = bool(result.json_parsed)
            raise EvidenceError(
                error.classification,
                flags=flags,
                exit_class=exit_class_for(client, result.code),
            )
        if not revocation_confirmed(result.code, selected):
            flags = _server_flags(raw, client, token)
            flags["client_json_parsed"] = bool(result.json_parsed)
            raise EvidenceError(
                "revocation_unconfirmed",
                flags=flags,
                exit_class=exit_class_for(client, result.code),
            )
        reports[client]["revoked"] = True
    sys.stdout.write(
        json.dumps(
            {
                "clients": len(reports),
                "listed_denials": True,
                "revocations": True,
                "unlisted_local_refusals": True,
            },
            sort_keys=True,
        )
        + "\n"
    )


SELF_TEST_PHP = r'''<?php
declare(strict_types=1);

namespace XNetVN\AgentHubWP\Http {
	final class RequestScope {
		public mixed $context = null;
		public mixed $site_context = null;
		public mixed $failure = null;
		public function current(): mixed { return $this->context; }
		public function site_current(): mixed { return $this->site_context; }
	}
}
namespace XNetVN\AgentHubWP\Abilities {
	final class Registry {
		public function add( mixed $definition ): void {}
	}
	final class DefinitionFactory {
		public function create( array $data ): array { return $data; }
	}
	final class SchemaFactory {
		public static function object( array $properties = array(), array $required = array(), bool $output = false ): array {
			return array( 'type' => 'object', 'properties' => $properties, 'required' => $required, 'output' => $output );
		}
	}
}
namespace XNetVN\AgentHubWP\Auth {
	final class Authenticator {
		public function __construct( private \XNetVN\AgentHubWP\Http\RequestScope $request ) {}
	}
}
namespace XNetVN\AgentHubWP\Mcp {
	final class ServerGateway {}
}
namespace {
	final class SelfTestKernel {
		private array $providers;
		public function __construct( array $providers ) { $this->providers = $providers; }
	}
	final class SelfTestActor {
		public function __construct( public int $user_id ) {}
	}
	final class SelfTestSite {
		public function __construct( private int $blog_id ) {}
		public function blog_id(): int { return $this->blog_id; }
	}
	class WP_REST_Server {}
	class WP_REST_Request {
		private string $route;
		private string $body = '';
		public function __construct( string $method = '', string $route = '' ) { $this->route = $route; }
		public function get_route(): string { return $this->route; }
		public function get_body(): string { return $this->body; }
		public function set_body( string $body ): void { $this->body = $body; }
	}
	class WP_REST_Response {
		private array $headers = array();
		public function __construct( private mixed $data = null, private int $status = 200 ) {}
		public function get_status(): int { return $this->status; }
		public function set_status( int $status ): void { $this->status = $status; }
		public function get_data(): mixed { return $this->data; }
		public function set_data( mixed $data ): void { $this->data = $data; }
		public function header( string $name, string $value ): void { $this->headers[ $name ] = $value; }
	}
	$GLOBALS['self_test_hooks'] = array();
	$GLOBALS['self_test_options'] = array();
	$GLOBALS['self_test_current_user'] = 0;
	function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		$GLOBALS['self_test_hooks'][ $hook ][ $priority ][] = array( $callback, $accepted_args );
		return true;
	}
	function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		return add_filter( $hook, $callback, $priority, $accepted_args );
	}
	function do_action( string $hook, mixed ...$args ): void {
		$groups = $GLOBALS['self_test_hooks'][ $hook ] ?? array();
		ksort( $groups );
		foreach ( $groups as $callbacks ) {
			foreach ( $callbacks as $entry ) {
				$count = max( 1, (int) $entry[1] );
				call_user_func_array( $entry[0], array_slice( $args, 0, $count ) );
			}
		}
	}
	function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
		$all = array_merge( array( $value ), $args );
		$groups = $GLOBALS['self_test_hooks'][ $hook ] ?? array();
		ksort( $groups );
		foreach ( $groups as $callbacks ) {
			foreach ( $callbacks as $entry ) {
				$count = max( 1, (int) $entry[1] );
				$value = call_user_func_array( $entry[0], array_slice( $all, 0, $count ) );
				$all[0] = $value;
			}
		}
		return $value;
	}
	function get_option( string $name, mixed $default = false ): mixed {
		return array_key_exists( $name, $GLOBALS['self_test_options'] ) ? $GLOBALS['self_test_options'][ $name ] : $default;
	}
	function update_option( string $name, mixed $value, mixed $autoload = null ): bool {
		$GLOBALS['self_test_options'][ $name ] = $value;
		return true;
	}
	function wp_get_environment_type(): string { return 'local'; }
	function wp_json_encode( mixed $value ): string|false { return json_encode( $value ); }
	function get_current_user_id(): int { return (int) $GLOBALS['self_test_current_user']; }
	$payload = json_decode( base64_decode( '__SELF_TEST_PAYLOAD__', true ), true, 64, JSON_THROW_ON_ERROR );
	define( 'ABSPATH', $payload['root'] . '/' );
	define( 'XNETVN_AGENT_HUB_WP_VERSION', $payload['version'] );
	foreach ( array(
		'/src/Domain/RiskTier.php',
		'/src/Auth/FailureReason.php',
		'/src/Mcp/ErrorMapper.php',
	) as $relative ) {
		require_once $payload['root'] . $relative;
	}
	$GLOBALS['self_test_options']['xnetvn_agent_hub_wp_http_fixture'] = array( 'control' => $payload['control'] );
	$GLOBALS['self_test_options']['xnetvn_agent_hub_wp_http_client_denials'] = array();
	$scope = new \XNetVN\AgentHubWP\Http\RequestScope();
	$kernel = new SelfTestKernel(
		array(
			new \XNetVN\AgentHubWP\Abilities\Registry(),
			new \XNetVN\AgentHubWP\Auth\Authenticator( $scope ),
			new \XNetVN\AgentHubWP\Mcp\ServerGateway(),
		)
	);
	require $payload['plugin'];
	do_action( 'xnetvn_agent_hub_wp_loaded', $kernel );
	$results = array();
	foreach ( $payload['groups'] as $group ) {
		$GLOBALS['self_test_options']['xnetvn_agent_hub_wp_http_client_denials'] = array();
		foreach ( $group['dispatches'] as $dispatch ) {
			$GLOBALS['self_test_current_user'] = (int) ( $dispatch['current_user'] ?? 0 );
			$scope->context = array_key_exists( 'human_user', $dispatch ) && null !== $dispatch['human_user'] ? new SelfTestActor( (int) $dispatch['human_user'] ) : null;
			$scope->site_context = array_key_exists( 'site_blog', $dispatch ) && null !== $dispatch['site_blog'] ? new SelfTestSite( (int) $dispatch['site_blog'] ) : null;
			$scope->failure = ! empty( $dispatch['revoked'] ) ? \XNetVN\AgentHubWP\Auth\FailureReason::Revoked : null;
			unset( $_SERVER['HTTP_X_XNETVN_TEST_CLIENT'], $_SERVER['HTTP_X_XNETVN_TEST_PHASE'] );
			$_SERVER['HTTP_X_XNETVN_TEST_CONTROL'] = $payload['control'];
			if ( isset( $dispatch['client'] ) && is_string( $dispatch['client'] ) && '' !== $dispatch['client'] ) {
				$_SERVER['HTTP_X_XNETVN_TEST_CLIENT'] = $dispatch['client'];
			}
			if ( isset( $dispatch['phase'] ) && is_string( $dispatch['phase'] ) && '' !== $dispatch['phase'] ) {
				$_SERVER['HTTP_X_XNETVN_TEST_PHASE'] = $dispatch['phase'];
			}
			$request = new WP_REST_Request( 'POST', '/xnetvn-agent-hub-wp/mcp' );
			$request->set_body( (string) $dispatch['body'] );
			$response = new WP_REST_Response( $dispatch['data'], (int) $dispatch['status'] );
			apply_filters( 'rest_post_dispatch', $response, new WP_REST_Server(), $request );
		}
		$results[ $group['name'] ] = $GLOBALS['self_test_options']['xnetvn_agent_hub_wp_http_client_denials'];
	}
	echo json_encode( $results, JSON_THROW_ON_ERROR );
}
'''


def _self_test_failed(case):
    return {"self_test": "failed", "case": case}


def _selftest_groups(plugin, root, control):
    def token(value):
        return f"{value:032x}"

    def call_body(name):
        return json.dumps(
            {"jsonrpc": "2.0", "id": 1, "method": "tools/call", "params": {"name": name, "arguments": {}}},
            separators=(",", ":"),
        )

    def list_body():
        return json.dumps(
            {"jsonrpc": "2.0", "id": 2, "method": "tools/list", "params": {}},
            separators=(",", ":"),
        )

    def other_body():
        return json.dumps(
            {"jsonrpc": "2.0", "id": 3, "method": "server/discover", "params": {}},
            separators=(",", ":"),
        )

    uniform = {
        "jsonrpc": "2.0",
        "id": 1,
        "result": {"content": [{"type": "text", "text": UNIFORM_TEXT}], "isError": True},
    }
    coded = {
        "jsonrpc": "2.0",
        "id": 1,
        "result": {
            "content": [{"type": "text", "text": CODED_TEXT}],
            "isError": True,
            "resultType": "complete",
            "_meta": SERVER_META,
        },
    }
    coded_foreign = json.loads(json.dumps(coded))
    coded_foreign["result"]["_meta"]["io.modelcontextprotocol/serverInfo"]["name"] = "Other server"
    list_result = {"jsonrpc": "2.0", "id": 2, "result": {"tools": []}}
    mismatch = {
        "jsonrpc": "2.0",
        "id": 1,
        "result": {"content": [{"type": "text", "text": "The tool is unavailable"}], "isError": True},
    }
    error_data = {"jsonrpc": "2.0", "id": 1, "error": {"code": -32001, "message": "Authentication required."}}

    def dispatch(
        client,
        phase_token,
        body,
        data,
        *,
        status=200,
        human_user=None,
        site_blog=None,
        current_user=0,
        revoked=False,
    ):
        return {
            "client": client,
            "phase": phase_token,
            "body": body,
            "data": data,
            "status": status,
            "human_user": human_user,
            "site_blog": site_blog,
            "current_user": current_user,
            "revoked": revoked,
        }

    tok_overwrite = token(0x10)
    tok_user = token(0x11)
    tok_site = token(0x12)
    tok_dup = token(0x13)
    tok_mismatch = token(0x14)
    tok_error = token(0x15)
    tok_phase_overflow = token(0x16)
    tok_other = token(0x17)
    tok_limit_records = token(0x18)
    tok_tool_filter = token(0x19)
    tok_wrong_tool_site_revoke = token(0x1A)
    tok_mixed_conflict = token(0x1B)
    tok_unlisted_inspector = token(0x1C)
    tok_unlisted_fastmcp = token(0x1D)
    tok_unlisted_call = token(0x1E)
    tok_unlisted_envelope = token(0x1F)
    tok_human_probe = fresh_phase_token("inspector_denied_xnetvn-delete-user", control)
    tok_human_revoke = fresh_phase_token("inspector_revoked", control)
    tok_site_revoke = fresh_phase_token("fastmcp_site_revoked", control)
    tok_listed_denied = fresh_phase_token("inspector_listed_denied", control)
    tok_human_handshake_inspector = token(0x20)
    tok_human_handshake_fastmcp = token(0x21)
    tok_site_handshake_inspector = token(0x22)
    tok_site_handshake_fastmcp = token(0x23)
    groups = [
        {
            "name": "no_server_record",
            "dispatches": [],
        },
        {
            "name": "phase_overwrite",
            "dispatches": [
                dispatch(
                    "inspector",
                    tok_overwrite,
                    call_body("xnetvn-delete-user"),
                    uniform,
                    human_user=7,
                    current_user=7,
                ),
                dispatch(
                    "inspector",
                    tok_overwrite,
                    list_body(),
                    list_result,
                    human_user=7,
                    current_user=7,
                ),
            ],
        },
        {
            "name": "positive_user",
            "dispatches": [
                dispatch(
                    "inspector",
                    tok_user,
                    call_body("agent_xnetvn-delete-user"),
                    uniform,
                    human_user=7,
                    current_user=7,
                )
            ],
        },
        {
            "name": "positive_site",
            "dispatches": [
                dispatch(
                    "fastmcp",
                    tok_site,
                    call_body("agent_xnetvn-get-site-info"),
                    uniform,
                    site_blog=13,
                    current_user=0,
                )
            ],
        },
        {
            "name": "listed_denied",
            "dispatches": [
                dispatch(
                    "inspector",
                    tok_listed_denied,
                    call_body(LISTED_DENIED_PROBE),
                    coded,
                    human_user=7,
                    current_user=7,
                )
            ],
        },
        {
            "name": "listed_foreign",
            "dispatches": [
                dispatch(
                    "inspector",
                    tok_listed_denied,
                    call_body(LISTED_DENIED_PROBE),
                    coded_foreign,
                    human_user=7,
                    current_user=7,
                )
            ],
        },
        {
            "name": "listed_uniform",
            "dispatches": [
                dispatch(
                    "inspector",
                    tok_listed_denied,
                    call_body(LISTED_DENIED_PROBE),
                    uniform,
                    human_user=7,
                    current_user=7,
                )
            ],
        },
        {
            "name": "listed_allowed",
            "dispatches": [
                dispatch(
                    "inspector",
                    tok_listed_denied,
                    call_body(LISTED_DENIED_PROBE),
                    list_result,
                    human_user=7,
                    current_user=7,
                )
            ],
        },
        {
            "name": "duplicate_records",
            "dispatches": [
                dispatch(
                    "inspector",
                    tok_dup,
                    call_body("xnetvn-delete-user"),
                    uniform,
                    human_user=7,
                    current_user=7,
                ),
                dispatch(
                    "inspector",
                    tok_dup,
                    call_body("xnetvn-delete-user"),
                    uniform,
                    human_user=7,
                    current_user=7,
                ),
            ],
        },
        {
            "name": "mixed_conflict_records",
            "dispatches": [
                dispatch(
                    "inspector",
                    tok_mixed_conflict,
                    call_body("xnetvn-delete-user"),
                    uniform,
                    human_user=7,
                    current_user=7,
                ),
                dispatch(
                    "inspector",
                    tok_mixed_conflict,
                    call_body("xnetvn-delete-user"),
                    mismatch,
                    human_user=7,
                    current_user=7,
                ),
            ],
        },
        {
            "name": "server_unavailable_mismatch",
            "dispatches": [
                dispatch(
                    "inspector",
                    tok_mismatch,
                    call_body("xnetvn-delete-user"),
                    mismatch,
                    human_user=7,
                    current_user=7,
                )
            ],
        },
        {
            "name": "generic_jsonrpc_error",
            "dispatches": [
                dispatch(
                    "inspector",
                    tok_error,
                    call_body("xnetvn-delete-user"),
                    error_data,
                    human_user=7,
                    current_user=7,
                )
            ],
        },
        {
            "name": "human_revocation",
            "dispatches": [
                dispatch(
                    "inspector",
                    tok_human_probe,
                    call_body("xnetvn-delete-user"),
                    uniform,
                    human_user=7,
                    current_user=7,
                ),
                dispatch(
                    "inspector",
                    tok_human_revoke,
                    list_body(),
                    error_data,
                    status=401,
                    human_user=None,
                    site_blog=None,
                    current_user=0,
                    revoked=True,
                ),
            ],
        },
        {
            "name": "site_revocation",
            "dispatches": [
                dispatch(
                    "fastmcp",
                    tok_site_revoke,
                    call_body("agent_xnetvn-get-site-info"),
                    error_data,
                    status=401,
                    human_user=None,
                    site_blog=None,
                    current_user=0,
                    revoked=False,
                )
            ],
        },
        {
            "name": "human_handshake_inspector_revocation",
            "dispatches": [
                dispatch(
                    "inspector",
                    tok_human_handshake_inspector,
                    other_body(),
                    error_data,
                    status=401,
                    human_user=None,
                    site_blog=None,
                    current_user=0,
                    revoked=True,
                )
            ],
        },
        {
            "name": "human_handshake_fastmcp_revocation",
            "dispatches": [
                dispatch(
                    "fastmcp",
                    tok_human_handshake_fastmcp,
                    other_body(),
                    error_data,
                    status=401,
                    human_user=None,
                    site_blog=None,
                    current_user=0,
                    revoked=True,
                )
            ]
            * HUMAN_REVOCATION_REQUESTS["fastmcp"],
        },
        {
            "name": "site_handshake_inspector_revocation",
            "dispatches": [
                dispatch(
                    "inspector",
                    tok_site_handshake_inspector,
                    other_body(),
                    error_data,
                    status=401,
                    human_user=None,
                    site_blog=None,
                    current_user=0,
                    revoked=False,
                )
            ],
        },
        {
            "name": "site_handshake_fastmcp_revocation",
            "dispatches": [
                dispatch(
                    "fastmcp",
                    tok_site_handshake_fastmcp,
                    other_body(),
                    error_data,
                    status=401,
                    human_user=None,
                    site_blog=None,
                    current_user=0,
                    revoked=False,
                )
            ],
        },
        {
            "name": "wrong_tool_site_revocation",
            "dispatches": [
                dispatch(
                    "fastmcp",
                    tok_wrong_tool_site_revoke,
                    call_body("agent_xnetvn-get-site-info"),
                    error_data,
                    status=401,
                    human_user=None,
                    site_blog=None,
                    current_user=0,
                    revoked=False,
                )
            ],
        },
        {
            "name": "unlisted_inspector_bucket",
            "dispatches": [
                dispatch(
                    "inspector",
                    tok_unlisted_inspector,
                    list_body(),
                    list_result,
                    human_user=7,
                    current_user=7,
                ),
                dispatch(
                    "inspector",
                    tok_unlisted_inspector,
                    other_body(),
                    list_result,
                    human_user=7,
                    current_user=7,
                ),
            ],
        },
        {
            "name": "unlisted_fastmcp_bucket",
            "dispatches": [
                dispatch(
                    "fastmcp",
                    tok_unlisted_fastmcp,
                    other_body(),
                    list_result,
                    site_blog=13,
                    current_user=0,
                ),
                dispatch(
                    "fastmcp",
                    tok_unlisted_fastmcp,
                    list_body(),
                    list_result,
                    site_blog=13,
                    current_user=0,
                ),
            ],
        },
        {
            "name": "unlisted_tools_call",
            "dispatches": [
                dispatch(
                    "inspector",
                    tok_unlisted_call,
                    call_body("xnetvn-delete-user"),
                    uniform,
                    human_user=7,
                    current_user=7,
                )
            ],
        },
        {
            "name": "unlisted_envelope_without_call",
            "dispatches": [
                dispatch(
                    "inspector",
                    tok_unlisted_envelope,
                    list_body(),
                    uniform,
                    human_user=7,
                    current_user=7,
                )
            ],
        },
        {
            "name": "invalid_phase",
            "dispatches": [
                dispatch("inspector", None, call_body("xnetvn-delete-user"), uniform, human_user=7, current_user=7),
                dispatch("inspector", "", call_body("xnetvn-delete-user"), uniform, human_user=7, current_user=7),
                dispatch("inspector", "A" * 32, call_body("xnetvn-delete-user"), uniform, human_user=7, current_user=7),
                dispatch("inspector", "a" * 31, call_body("xnetvn-delete-user"), uniform, human_user=7, current_user=7),
                dispatch("inspector", "g" * 32, call_body("xnetvn-delete-user"), uniform, human_user=7, current_user=7),
            ],
        },
        {
            "name": "limit_records",
            "dispatches": [
                dispatch(
                    "inspector",
                    tok_limit_records,
                    call_body("xnetvn-delete-user"),
                    uniform,
                    human_user=7,
                    current_user=7,
                )
                for _ in range(8)
            ],
        },
        {
            "name": "limit_phases",
            "dispatches": [
                dispatch(
                    "inspector",
                    token(index),
                    list_body(),
                    list_result,
                    human_user=7,
                    current_user=7,
                )
                for index in range(64)
            ],
        },
        {
            "name": "tool_filter",
            "dispatches": [
                dispatch(
                    "inspector",
                    tok_tool_filter,
                    call_body("xnetvn-unlisted-tool"),
                    uniform,
                    human_user=7,
                    current_user=7,
                )
            ],
        },
        {
            "name": "overflow_phase",
            "dispatches": [
                dispatch(
                    "inspector",
                    tok_phase_overflow,
                    call_body("xnetvn-delete-user"),
                    uniform,
                    human_user=7,
                    current_user=7,
                )
                for _ in range(9)
            ],
        },
        {
            "name": "overflow_client",
            "dispatches": [
                dispatch(
                    "inspector",
                    token(index),
                    list_body(),
                    list_result,
                    human_user=7,
                    current_user=7,
                )
                for index in range(65)
            ],
        },
        {
            "name": "other_classification",
            "dispatches": [
                dispatch(
                    "inspector",
                    tok_other,
                    "{not-json",
                    [],
                    human_user=7,
                    current_user=7,
                )
            ],
        },
    ]
    payload = {
        "plugin": str(plugin),
        "root": str(root),
        "version": PLUGIN_VERSION,
        "control": control,
        "groups": groups,
    }
    tokens = {
        "overwrite": tok_overwrite,
        "user": tok_user,
        "site": tok_site,
        "dup": tok_dup,
        "mismatch": tok_mismatch,
        "error": tok_error,
        "phase_overflow": tok_phase_overflow,
        "other": tok_other,
        "limit_records": tok_limit_records,
        "tool_filter": tok_tool_filter,
        "human_probe": tok_human_probe,
        "listed_denied": tok_listed_denied,
        "human_revoke": tok_human_revoke,
        "site_revoke": tok_site_revoke,
        "human_handshake_inspector": tok_human_handshake_inspector,
        "human_handshake_fastmcp": tok_human_handshake_fastmcp,
        "site_handshake_inspector": tok_site_handshake_inspector,
        "site_handshake_fastmcp": tok_site_handshake_fastmcp,
        "wrong_tool_site_revoke": tok_wrong_tool_site_revoke,
        "mixed_conflict": tok_mixed_conflict,
        "unlisted_inspector": tok_unlisted_inspector,
        "unlisted_fastmcp": tok_unlisted_fastmcp,
        "unlisted_call": tok_unlisted_call,
        "unlisted_envelope": tok_unlisted_envelope,
    }
    return payload, tokens


def self_test():
    root = Path(__file__).resolve().parents[2]
    plugin = Path(__file__).resolve().parent / "http-mu-plugin.php"
    control = "FAKE-SELF-TEST-CONTROL"
    payload, tokens = _selftest_groups(plugin, root, control)
    encoded = base64.b64encode(json.dumps(payload, separators=(",", ":")).encode("utf-8")).decode("ascii")
    script = SELF_TEST_PHP.replace("__SELF_TEST_PAYLOAD__", encoded)
    try:
        result = subprocess.run(
            ["php", "-d", "display_errors=0", "-d", "log_errors=0"],
            input=script,
            env={"PATH": os.environ.get("PATH", "/usr/bin:/bin"), "LC_ALL": "C"},
            capture_output=True,
            text=True,
            timeout=20,
        )
    except (OSError, subprocess.TimeoutExpired):
        return _self_test_failed("harness_error")
    if result.returncode != 0 or len(result.stdout) > 1048576 or len(result.stderr) > 1024:
        return _self_test_failed("harness_error")
    try:
        groups = json.loads(result.stdout)
    except (TypeError, ValueError):
        return _self_test_failed("harness_error")
    if not isinstance(groups, dict):
        return _self_test_failed("harness_error")

    # The first check must distinguish the old last-write-wins recorder.
    phase_overwrite_ok = False
    try:
        parsed = parse_option(groups.get("phase_overwrite"))
        bucket = parsed["inspector"]["phases"][tokens["overwrite"]]
        records = bucket["records"]
        if (
            len(records) == 2
            and records[0]["method"] == "tools/call"
            and records[0]["tool"] == "xnetvn-delete-user"
            and records[0]["response"] == "uniform_unavailable"
            and records[1]["method"] == "tools/list"
            and records[1]["response"] == "result"
        ):
            selected = select_higher_tier(
                groups.get("phase_overwrite"),
                "inspector",
                tokens["overwrite"],
                "xnetvn-delete-user",
                expected_user=7,
            )
            phase_overwrite_ok = type(selected) is dict and selected == records[0]
    except Exception:
        phase_overwrite_ok = False
    if not phase_overwrite_ok:
        return _self_test_failed("phase_overwrite")

    inspector_notice = (
        "[mcp-inspector] Secret store uses memory mode only.\n"
        "[mcp-inspector] Secrets are not written to disk.\n"
    )
    inspector_error = (
        '{"error":{"code":"tool_is_error","message":"Tool returned isError:true."}}\n'
    )
    inspector_positive = ClientRun(
        "inspector",
        5,
        json.dumps(INSPECTOR_EXPECTED, separators=(",", ":")) + "\n",
        inspector_notice + inspector_error,
    )
    fastmcp_positive = ClientRun(
        "fastmcp",
        1,
        json.dumps(FASTMCP_EXPECTED, indent=2) + "\n",
        "",
    )

    # Positive listed contracts, with both principals and corrected identity flags.
    try:
        inspector_class, inspector_flags, inspector_exit = classify_client_refusal("inspector", inspector_positive)
        if (
            inspector_class is not None
            or inspector_flags["client_exact_refusal"] is not True
            or inspector_exit != "inspector_pinned_5"
        ):
            return _self_test_failed("positive_inspector_refusal")
        user_record = verify_listed_probe(
            groups.get("positive_user"),
            "inspector",
            tokens["user"],
            "agent_xnetvn-delete-user",
            inspector_positive,
            expected_user=7,
        )
        if (
            type(user_record) is not dict
            or user_record["human_user"] != 7
            or user_record["anonymous"] is not False
            or user_record["site_unbound"] is not False
        ):
            return _self_test_failed("positive_user_selection")
        fastmcp_class, fastmcp_flags, fastmcp_exit = classify_client_refusal("fastmcp", fastmcp_positive)
        if (
            fastmcp_class is not None
            or fastmcp_flags["client_exact_refusal"] is not True
            or fastmcp_exit != "fastmcp_pinned_1"
        ):
            return _self_test_failed("positive_fastmcp_refusal")
        site_record = verify_listed_probe(
            groups.get("positive_site"),
            "fastmcp",
            tokens["site"],
            "agent_xnetvn-get-site-info",
            fastmcp_positive,
            expected_site_blog=13,
        )
        if (
            type(site_record) is not dict
            or site_record["human_user"] != 0
            or site_record["site_blog"] != 13
            or site_record["anonymous"] is not False
            or site_record["site_unbound"] is not False
        ):
            return _self_test_failed("positive_site_selection")
    except Exception:
        return _self_test_failed("positive_listed")

    # Exact bounds before overflow and request tool allowlist.
    try:
        limit_records = parse_option(groups.get("limit_records"))
        limit_bucket = limit_records["inspector"]["phases"][tokens["limit_records"]]
        if limit_bucket["overflow"] is not False or len(limit_bucket["records"]) != MAX_RECORDS:
            return _self_test_failed("limit_records")
    except Exception:
        return _self_test_failed("limit_records")
    try:
        limit_phases = parse_option(groups.get("limit_phases"))
        limit_client = limit_phases["inspector"]
        if limit_client["overflow"] is not False or len(limit_client["phases"]) != MAX_PHASES:
            return _self_test_failed("limit_phases")
    except Exception:
        return _self_test_failed("limit_phases")
    try:
        tool_filter = parse_option(groups.get("tool_filter"))
        filtered = tool_filter["inspector"]["phases"][tokens["tool_filter"]]["records"]
        if (
            len(filtered) != 1
            or filtered[0]["method"] != "tools/call"
            or filtered[0]["tool"] != ""
            or filtered[0]["response"] != "uniform_unavailable"
        ):
            return _self_test_failed("tool_filter")
    except Exception:
        return _self_test_failed("tool_filter")

    # Invalid/missing phase requests must not create any option bucket.
    try:
        if parse_option(groups.get("invalid_phase")) != {}:
            return _self_test_failed("invalid_phase")
    except Exception:
        return _self_test_failed("invalid_phase")
    try:
        other_parsed = parse_option(groups.get("other_classification"))
        other_bucket = other_parsed["inspector"]["phases"][tokens["other"]]
        if (
            len(other_bucket["records"]) != 1
            or other_bucket["records"][0]["method"] != "other"
            or other_bucket["records"][0]["tool"] != ""
            or other_bucket["records"][0]["response"] != "other"
        ):
            return _self_test_failed("other_classification")
    except Exception:
        return _self_test_failed("other_classification")

    # Revocation freshness, exact selection, dict handoff, and stale bucket rejection.
    try:
        if tokens["human_probe"] == tokens["human_revoke"]:
            return _self_test_failed("revocation_fresh_phase")
        stale_config = {
            "mcpServers": {
                "agent": {
                    "headers": {"X-Xnetvn-Test-Phase": tokens["human_probe"]}
                }
            }
        }
        merge_headers(
            stale_config,
            evidence_headers("inspector", control, tokens["human_revoke"]),
        )
        if (
            stale_config["mcpServers"]["agent"]["headers"]["X-Xnetvn-Test-Phase"]
            != tokens["human_revoke"]
        ):
            return _self_test_failed("revocation_fresh_phase")
        human_record = select_revocation(
            groups.get("human_revocation"),
            "inspector",
            tokens["human_revoke"],
            site=False,
        )
        if type(human_record) is not dict or not revocation_confirmed(1, human_record):
            return _self_test_failed("human_revocation")
        try:
            select_revocation(
                groups.get("human_revocation"),
                "inspector",
                tokens["human_probe"],
                site=False,
            )
            return _self_test_failed("human_revocation")
        except EvidenceError:
            pass
        site_revocation_record = select_revocation(
            groups.get("site_revocation"),
            "fastmcp",
            tokens["site_revoke"],
            site=True,
            expected_tool="agent_xnetvn-get-site-info",
        )
        if (
            type(site_revocation_record) is not dict
            or site_revocation_record["status"] != 401
            or site_revocation_record["site_unbound"] is not True
            or site_revocation_record["anonymous"] is not True
        ):
            return _self_test_failed("site_revocation")
    except Exception:
        return _self_test_failed("revocation")

    def expect_parser_client(client, expected, run, *, protocol=False, transport=False):
        classification, flags, _exit_class = classify_client_refusal(client, run)
        if (
            classification != expected
            or flags["client_exact_refusal"] is not False
            or flags["client_protocol_error"] is not protocol
            or flags["client_transport_failure"] is not transport
        ):
            raise AssertionError(expected)
        return classification

    def expect_server_error(action, classifications):
        try:
            action()
        except EvidenceError as error:
            if error.classification not in classifications:
                raise AssertionError(error.classification)
            return error
        raise AssertionError("accepted")

    raw_positive_user = groups.get("positive_user")
    raw_positive_site = groups.get("positive_site")
    raw_duplicate = groups.get("duplicate_records")
    raw_mismatch = groups.get("server_unavailable_mismatch")
    raw_error = groups.get("generic_jsonrpc_error")
    raw_phase_overflow = groups.get("overflow_phase")
    raw_client_overflow = groups.get("overflow_client")

    def case_generic_jsonrpc_error():
        server_error_parsed = parse_option(raw_error)
        server_records = server_error_parsed["inspector"]["phases"][tokens["error"]]["records"]
        if len(server_records) != 1 or server_records[0]["response"] != "jsonrpc_error":
            raise AssertionError("jsonrpc_error classification")
        expect_parser_client(
            "inspector",
            "generic_jsonrpc_error",
            ClientRun(
                "inspector",
                5,
                '{"error":{"code":-32603,"message":"Internal error"}}\n',
                inspector_notice + inspector_error,
            ),
            protocol=True,
        )
        expect_server_error(
            lambda: select_higher_tier(
                raw_error,
                "inspector",
                tokens["error"],
                "xnetvn-delete-user",
                expected_user=7,
            ),
            {"generic_jsonrpc_error"},
        )
        return "generic_jsonrpc_error"

    def case_generic_is_error():
        body = {
            "result": {
                "content": [{"type": "text", "text": "Generic failure"}],
                "isError": True,
            }
        }
        expect_parser_client(
            "inspector",
            "generic_is_error",
            ClientRun(
                "inspector",
                5,
                json.dumps(body, separators=(",", ":")) + "\n",
                inspector_notice + inspector_error,
            ),
            protocol=True,
        )
        expect_server_error(
            lambda: select_higher_tier(
                raw_mismatch,
                "inspector",
                tokens["mismatch"],
                "xnetvn-delete-user",
                expected_user=7,
            ),
            {"server_unavailable_mismatch"},
        )
        return "generic_is_error"

    def case_wrong_json_path():
        expect_parser_client(
            "fastmcp",
            "wrong_json_path",
            ClientRun(
                "fastmcp",
                1,
                json.dumps(
                    {
                        "result": {
                            "content": [{"type": "text", "text": UNIFORM_TEXT}],
                            "isError": True,
                        }
                    },
                    separators=(",", ":"),
                )
                + "\n",
                "",
            ),
            protocol=True,
        )
        return "wrong_json_path"

    def case_wrong_tool():
        expect_server_error(
            lambda: select_higher_tier(
                raw_positive_user,
                "inspector",
                tokens["user"],
                "agent_xnetvn-create-user",
                expected_user=7,
            ),
            {"wrong_tool"},
        )
        wrong_site = parse_option(groups.get("wrong_tool_site_revocation"))
        wrong_site_records = wrong_site["fastmcp"]["phases"][tokens["wrong_tool_site_revoke"]]["records"]
        if (
            len(wrong_site_records) != 1
            or wrong_site_records[0]["method"] != "tools/call"
            or wrong_site_records[0]["tool"] != "agent_xnetvn-get-site-info"
            or wrong_site_records[0]["status"] != 401
            or wrong_site_records[0]["site_unbound"] is not True
            or wrong_site_records[0]["anonymous"] is not True
        ):
            raise AssertionError("wrong tool site revocation fixture")
        expect_server_error(
            lambda: select_revocation(
                groups.get("wrong_tool_site_revocation"),
                "fastmcp",
                tokens["wrong_tool_site_revoke"],
                site=True,
                expected_tool="agent_xnetvn-delete-user",
            ),
            {"revocation_unconfirmed"},
        )
        return "wrong_tool"

    def case_wrong_phase():
        expect_server_error(
            lambda: select_higher_tier(
                raw_positive_user,
                "inspector",
                f"{0x99:032x}",
                "agent_xnetvn-delete-user",
                expected_user=7,
            ),
            {"wrong_phase"},
        )
        return "wrong_phase"

    def case_wrong_client():
        expect_server_error(
            lambda: select_higher_tier(
                raw_positive_user,
                "fastmcp",
                tokens["user"],
                "agent_xnetvn-delete-user",
                expected_user=7,
            ),
            {"wrong_client"},
        )
        return "wrong_client"

    def case_duplicate_records():
        expect_server_error(
            lambda: select_higher_tier(
                raw_duplicate,
                "inspector",
                tokens["dup"],
                "xnetvn-delete-user",
                expected_user=7,
            ),
            {"duplicate_records", "server_evidence_ambiguous"},
        )
        mixed_raw = groups.get("mixed_conflict_records")
        mixed_parsed = parse_option(mixed_raw)
        mixed_records = mixed_parsed["inspector"]["phases"][tokens["mixed_conflict"]]["records"]
        if (
            len(mixed_records) != 2
            or [record["method"] for record in mixed_records] != ["tools/call", "tools/call"]
            or [record["tool"] for record in mixed_records] != ["xnetvn-delete-user", "xnetvn-delete-user"]
            or [record["response"] for record in mixed_records] != ["uniform_unavailable", "result"]
        ):
            raise AssertionError("mixed conflict fixture")
        expect_server_error(
            lambda: select_higher_tier(
                mixed_raw,
                "inspector",
                tokens["mixed_conflict"],
                "xnetvn-delete-user",
                expected_user=7,
            ),
            {"duplicate_records", "server_evidence_ambiguous"},
        )
        return "duplicate_records"

    def case_local_usage_exit():
        expect_parser_client(
            "inspector",
            "local_usage_exit",
            ClientRun("inspector", 2, "Usage: mcp-inspector [options]\n", ""),
        )
        return "local_usage_exit"

    def case_nonzero_no_body():
        expect_parser_client(
            "fastmcp",
            "nonzero_no_body",
            ClientRun("fastmcp", 1, "", ""),
        )
        return "nonzero_no_body"

    def case_transport_no_json():
        expect_parser_client(
            "fastmcp",
            "transport_no_json",
            ClientRun("fastmcp", 1, "Error: fetch failed\n", ""),
            transport=True,
        )
        return "transport_no_json"

    def case_overflow():
        phase_overflow_parsed = parse_option(raw_phase_overflow)
        phase_bucket = phase_overflow_parsed["inspector"]["phases"][tokens["phase_overflow"]]
        if (
            phase_bucket["overflow"] is not True
            or len(phase_bucket["records"]) != MAX_RECORDS
        ):
            raise AssertionError("phase overflow bounds")
        error = expect_server_error(
            lambda: select_higher_tier(
                raw_phase_overflow,
                "inspector",
                tokens["phase_overflow"],
                "xnetvn-delete-user",
                expected_user=7,
            ),
            {"server_evidence_overflow", "overflow"},
        )
        if error.flags["server_overflow"] is not True:
            raise AssertionError("phase overflow flag")
        client_overflow_parsed = parse_option(raw_client_overflow)
        client_bucket = client_overflow_parsed["inspector"]
        if (
            client_bucket["overflow"] is not True
            or len(client_bucket["phases"]) != MAX_PHASES
            or f"{64:032x}" in client_bucket["phases"]
            or f"{65:032x}" in client_bucket["phases"]
        ):
            raise AssertionError("client overflow bounds")
        error = expect_server_error(
            lambda: select_higher_tier(
                raw_client_overflow,
                "inspector",
                f"{0:032x}",
                "xnetvn-delete-user",
                expected_user=7,
            ),
            {"server_evidence_overflow", "overflow"},
        )
        if error.flags["server_overflow"] is not True:
            raise AssertionError("client overflow flag")
        return "overflow"

    def case_server_unavailable_mismatch():
        parsed = parse_option(raw_mismatch)
        records = parsed["inspector"]["phases"][tokens["mismatch"]]["records"]
        if len(records) != 1 or records[0]["response"] != "result":
            raise AssertionError("uniform classification")
        error = expect_server_error(
            lambda: select_higher_tier(
                raw_mismatch,
                "inspector",
                tokens["mismatch"],
                "xnetvn-delete-user",
                expected_user=7,
            ),
            {"server_unavailable_mismatch"},
        )
        if error.flags["server_unavailable_envelope"] is not False:
            raise AssertionError("uniform envelope flag")
        return "server_unavailable_mismatch"

    unlisted_inspector = ClientRun(
        "inspector",
        5,
        "",
        inspector_notice
        + '{"error":{"code":"tool_not_found","message":"Tool not found on server."}}\n',
    )
    unlisted_fastmcp = ClientRun(
        "fastmcp",
        1,
        "Error: Tool fixture_unlisted_tool not found. Did you mean: fixture_denied_tool?\n",
        "",
    )

    def case_inspector_unlisted_local_refusal():
        expect_parser_client(
            "inspector",
            "client_local_unlisted_refusal",
            unlisted_inspector,
        )
        if parse_option(groups.get("no_server_record")) != {}:
            raise AssertionError("no server record")
        try:
            verify_listed_probe(
                groups.get("no_server_record"),
                "inspector",
                tokens["user"],
                "xnetvn-delete-user",
                unlisted_inspector,
                expected_user=7,
            )
            raise AssertionError("accepted")
        except EvidenceError as error:
            if error.classification != "client_local_unlisted_refusal":
                raise AssertionError("unlisted classification")
        return "inspector_unlisted_local_refusal"

    def case_fastmcp_unlisted_local_refusal():
        expect_parser_client(
            "fastmcp",
            "client_local_unlisted_refusal",
            unlisted_fastmcp,
        )
        if parse_option(groups.get("no_server_record")) != {}:
            raise AssertionError("no server record")
        try:
            verify_listed_probe(
                groups.get("no_server_record"),
                "fastmcp",
                tokens["site"],
                "xnetvn-get-site-info",
                unlisted_fastmcp,
                expected_site_blog=13,
            )
            raise AssertionError("accepted")
        except EvidenceError as error:
            if error.classification != "client_local_unlisted_refusal":
                raise AssertionError("unlisted classification")
        return "fastmcp_unlisted_local_refusal"

    cases = {
        "generic_jsonrpc_error": case_generic_jsonrpc_error,
        "generic_is_error": case_generic_is_error,
        "wrong_json_path": case_wrong_json_path,
        "wrong_tool": case_wrong_tool,
        "wrong_phase": case_wrong_phase,
        "wrong_client": case_wrong_client,
        "duplicate_records": case_duplicate_records,
        "local_usage_exit": case_local_usage_exit,
        "nonzero_no_body": case_nonzero_no_body,
        "transport_no_json": case_transport_no_json,
        "overflow": case_overflow,
        "server_unavailable_mismatch": case_server_unavailable_mismatch,
        "inspector_unlisted_local_refusal": case_inspector_unlisted_local_refusal,
        "fastmcp_unlisted_local_refusal": case_fastmcp_unlisted_local_refusal,
    }
    if tuple(cases.keys()) != NEGATIVE_CASES:
        return _self_test_failed("negative_case_registry")
    checked = []
    for name in NEGATIVE_CASES:
        try:
            result_name = cases[name]()
        except Exception:
            return _self_test_failed(name)
        if result_name != name:
            return _self_test_failed(name)
        checked.append(name)
    if len(checked) != 14:
        return _self_test_failed("negative_case_count")
    # New listed-positive, unlisted and method-bucket assertions stay outside
    # the 14-entry NEGATIVE_CASES registry.
    try:
        if listed_probe_required_absent(LISTED_POSITIVE_PROBES, LISTED_REQUIRED_ABSENT_PROBES):
            return _self_test_failed("listed_probe_required_absent")
        if not listed_probe_required_absent(
            list(LISTED_POSITIVE_PROBES) + ["xnetvn-delete-user"],
            LISTED_REQUIRED_ABSENT_PROBES,
        ):
            return _self_test_failed("listed_probe_invariant")
        if listed_probe_required_absent(UNLISTED_PROBES, LISTED_POSITIVE_PROBES):
            return _self_test_failed("listed_probe_invariant")
        valid_tools = list(LISTED_POSITIVE_PROBES) + ["xnetvn-get-post"]
        if select_listed_positive_probes(valid_tools) != list(LISTED_POSITIVE_PROBES):
            return _self_test_failed("listed_probe_selection")
        if select_listed_positive_probes(["xnetvn-get-site-info"]) != ["xnetvn-get-site-info"]:
            return _self_test_failed("listed_probe_selection")
        if listed_probe_plan_issues(valid_tools) != ([], []):
            return _self_test_failed("listed_probe_selection")
        missing, exposed = listed_probe_plan_issues(
            ["xnetvn-get-site-info", "xnetvn-get-session-info"]
        )
        if missing != ["xnetvn-list-posts"] or exposed != []:
            return _self_test_failed("listed_probe_selection")
        missing, exposed = listed_probe_plan_issues(valid_tools + ["xnetvn-delete-user"])
        if missing != [] or exposed != ["xnetvn-delete-user"]:
            return _self_test_failed("listed_probe_selection")
        # A real write tool in the list of a read key is a tier leak.
        if listed_probe_plan_issues(valid_tools + ["xnetvn-create-post"]) != ([], ["xnetvn-create-post"]):
            return _self_test_failed("listed_probe_selection")
    except Exception:
        return _self_test_failed("listed_probe_selection")
    try:
        if (
            verify_listed_positive_output(
                "xnetvn-get-site-info",
                {"name": "FAKE Site", "wp_version": "6.9", "url": "https://example.test"},
                "user",
                7,
                None,
            )
            is not True
            or verify_listed_positive_output(
                "xnetvn-list-posts",
                {"items": [], "total": 0, "total_pages": 0, "page": 1},
                "user",
                7,
                None,
            )
            is not True
            or verify_listed_positive_output(
                "xnetvn-get-session-info",
                {
                    "user": {"id": 7},
                    "principal": {"type": "user", "user_id": 7},
                    "key": {"tier_max": "read"},
                },
                "user",
                7,
                None,
            )
            is not True
            or verify_listed_positive_output(
                "xnetvn-get-session-info",
                {"user": None, "principal": {"type": "site", "blog_id": 13}},
                "site",
                None,
                13,
            )
            is not True
        ):
            return _self_test_failed("listed_positive_validation")
        invalid_positive = (
            (
                "xnetvn-get-site-info",
                {"name": "", "wp_version": "6.9", "url": "https://example.test"},
                "user",
                7,
                None,
            ),
            (
                "xnetvn-get-site-info",
                {"name": "Site", "wp_version": "6.9", "url": "ftp://example.test"},
                "user",
                7,
                None,
            ),
            (
                "xnetvn-list-posts",
                {"items": {}, "total": 0, "total_pages": 0, "page": 1},
                "user",
                7,
                None,
            ),
            (
                "xnetvn-list-posts",
                {"items": [], "total": True, "total_pages": 0, "page": 1},
                "user",
                7,
                None,
            ),
            (
                "xnetvn-list-posts",
                {"items": [], "total": 0, "total_pages": -1, "page": 1},
                "user",
                7,
                None,
            ),
            (
                "xnetvn-list-posts",
                {"items": [], "total": 0, "total_pages": 0, "page": 0},
                "user",
                7,
                None,
            ),
            (
                "xnetvn-get-session-info",
                {
                    "user": {"id": 8},
                    "principal": {"type": "user", "user_id": 7},
                    "key": {"tier_max": "read"},
                },
                "user",
                7,
                None,
            ),
            (
                "xnetvn-get-session-info",
                {
                    "user": {"id": 7},
                    "principal": {"type": "user", "user_id": 7},
                    "key": {"tier_max": "write"},
                },
                "user",
                7,
                None,
            ),
            (
                "xnetvn-get-session-info",
                {
                    "user": {"id": 7},
                    "principal": {"type": "user", "user_id": 7},
                    "key": {"tier_max": "read"},
                },
                "user",
                0,
                None,
            ),
            (
                "xnetvn-get-session-info",
                {"user": None, "principal": {"type": "site", "blog_id": 12}},
                "site",
                None,
                13,
            ),
            (
                "xnetvn-get-session-info",
                {"user": {"id": 7}, "principal": {"type": "site", "blog_id": 13}},
                "site",
                None,
                13,
            ),
            (
                "xnetvn-get-session-info",
                {"user": None, "principal": {"type": "site", "blog_id": 13}},
                "site",
                None,
                0,
            ),
        )
        for positive_args in invalid_positive:
            if verify_listed_positive_output(*positive_args) is not False:
                return _self_test_failed("listed_positive_validation")
    except Exception:
        return _self_test_failed("listed_positive_validation")
    # The listed denied probe accepts only the exact coded denial, from the server and in the client.
    try:
        inspector_coded = ClientRun(
            "inspector",
            5,
            json.dumps(inspector_refusal(CODED_TEXT), separators=(",", ":")) + "\n",
            inspector_notice + inspector_error,
        )
        fastmcp_coded = ClientRun("fastmcp", 1, json.dumps(fastmcp_refusal(CODED_TEXT), indent=2) + "\n", "")

        def verify_denied(group, run, refusal="coded_unavailable"):
            return verify_listed_probe(
                groups.get(group),
                "inspector",
                tokens["listed_denied"],
                LISTED_DENIED_PROBE,
                run,
                expected_user=7,
                refusal=refusal,
            )

        listed_record = verify_denied("listed_denied", inspector_coded)
        if type(listed_record) is not dict or listed_record["tool"] != LISTED_DENIED_PROBE:
            return _self_test_failed("listed_denied_selection")
        for group, run, refusal, expected in (
            ("listed_allowed", inspector_coded, "coded_unavailable", "server_unavailable_mismatch"),
            ("listed_uniform", inspector_coded, "coded_unavailable", "server_unavailable_mismatch"),
            ("listed_foreign", inspector_coded, "coded_unavailable", "server_unavailable_mismatch"),
            ("listed_denied", inspector_positive, "uniform_unavailable", "server_unavailable_mismatch"),
            ("listed_denied", inspector_positive, "coded_unavailable", "generic_is_error"),
        ):
            expect_server_error(lambda: verify_denied(group, run, refusal), {expected})
        if (
            classify_client_refusal("fastmcp", fastmcp_coded, "coded_unavailable")[0] is not None
            or classify_client_refusal("fastmcp", fastmcp_coded)[0] is None
            or classify_client_refusal("fastmcp", fastmcp_positive, "coded_unavailable")[0] is None
        ):
            return _self_test_failed("listed_denied_selection")
        if LISTED_DENIED_PROBE in LISTED_REQUIRED_ABSENT_PROBES or LISTED_DENIED_PROBE in LISTED_POSITIVE_PROBES:
            return _self_test_failed("listed_denied_selection")
    except Exception:
        return _self_test_failed("listed_denied_selection")
    try:
        for client, run, group_name, token_name, expected_exit in (
            (
                "inspector",
                unlisted_inspector,
                "unlisted_inspector_bucket",
                "unlisted_inspector",
                "inspector_pinned_5",
            ),
            (
                "fastmcp",
                unlisted_fastmcp,
                "unlisted_fastmcp_bucket",
                "unlisted_fastmcp",
                "fastmcp_pinned_1",
            ),
        ):
            for probe in UNLISTED_PROBES:
                classification, flags, exit_class = verify_unlisted_probe(
                    groups.get(group_name),
                    client,
                    tokens[token_name],
                    probe,
                    run,
                )
                if (
                    classification != "client_local_unlisted_refusal"
                    or exit_class != expected_exit
                    or flags["server_phase_match"] is not True
                    or flags["server_client_match"] is not True
                    or flags["server_tool_match"] is not False
                    or flags["server_unavailable_envelope"] is not False
                    or flags["server_overflow"] is not False
                    or flags["client_json_parsed"] is not False
                    or flags["client_exact_refusal"] is not False
                    or flags["client_protocol_error"] is not False
                    or flags["client_transport_failure"] is not False
                ):
                    return _self_test_failed("unlisted_local_bucket")
    except Exception:
        return _self_test_failed("unlisted_local_bucket")
    try:
        error = expect_server_error(
            lambda: verify_unlisted_probe(
                groups.get("unlisted_tools_call"),
                "inspector",
                tokens["unlisted_call"],
                "xnetvn-delete-user",
                unlisted_inspector,
            ),
            {"unexpected_server_call"},
        )
        if (
            error.flags["server_tool_match"] is not True
            or error.flags["server_unavailable_envelope"] is not True
        ):
            return _self_test_failed("unlisted_method_bucket")
        error = expect_server_error(
            lambda: verify_unlisted_probe(
                groups.get("unlisted_envelope_without_call"),
                "inspector",
                tokens["unlisted_envelope"],
                "xnetvn-create-user",
                unlisted_inspector,
            ),
            {"unexpected_server_denial"},
        )
        if error.flags["server_unavailable_envelope"] is not True:
            return _self_test_failed("unlisted_method_bucket")
        empty_raw = {
            "inspector": {
                "phases": {
                    tokens["unlisted_inspector"]: {"records": [], "overflow": False}
                },
                "overflow": False,
            }
        }
        expect_server_error(
            lambda: verify_unlisted_probe(
                empty_raw,
                "inspector",
                tokens["unlisted_inspector"],
                "xnetvn-delete-user",
                unlisted_inspector,
            ),
            {"unlisted_phase_mismatch"},
        )
        expect_server_error(
            lambda: verify_unlisted_probe(
                groups.get("human_revocation"),
                "inspector",
                tokens["unlisted_inspector"],
                "xnetvn-delete-user",
                unlisted_inspector,
            ),
            {"wrong_phase"},
        )
        expect_server_error(
            lambda: verify_unlisted_probe(
                groups.get("unlisted_inspector_bucket"),
                "fastmcp",
                tokens["unlisted_inspector"],
                "xnetvn-delete-user",
                unlisted_fastmcp,
            ),
            {"wrong_client"},
        )
        malformed_raw = {
            "inspector": {
                "phases": {
                    tokens["unlisted_inspector"]: {
                        "records": [{"method": "tools/list"}],
                        "overflow": False,
                    }
                },
                "overflow": False,
            }
        }
        expect_server_error(
            lambda: verify_unlisted_probe(
                malformed_raw,
                "inspector",
                tokens["unlisted_inspector"],
                "xnetvn-delete-user",
                unlisted_inspector,
            ),
            {"server_evidence_malformed"},
        )
        expect_server_error(
            lambda: verify_unlisted_probe(
                groups.get("overflow_phase"),
                "inspector",
                tokens["phase_overflow"],
                "xnetvn-delete-user",
                unlisted_inspector,
            ),
            {"server_evidence_overflow"},
        )
        wrong_runs = (
            (ClientRun("inspector", 0, "", ""), "exit_class_mismatch"),
            (inspector_positive, "unexpected_listed_refusal"),
            (
                ClientRun(
                    "inspector",
                    5,
                    "",
                    inspector_notice
                    + '{"error":{"code":"tool_is_error","message":"Tool returned isError:true."}}\n',
                ),
                "nonzero_no_body",
            ),
            (
                ClientRun(
                    "inspector",
                    5,
                    "not-empty\n",
                    inspector_notice
                    + '{"error":{"code":"tool_not_found","message":"Tool not found on server."}}\n',
                ),
                "transport_no_json",
            ),
            (ClientRun("fastmcp", 0, "", ""), "exit_class_mismatch"),
            (fastmcp_positive, "unexpected_listed_refusal"),
            (
                ClientRun("fastmcp", 1, "Error: Tool x not found\n", "warning\n"),
                "transport_no_json",
            ),
        )
        for wrong_run, expected in wrong_runs:
            client = wrong_run.client
            raw = groups.get(
                "unlisted_inspector_bucket"
                if client == "inspector"
                else "unlisted_fastmcp_bucket"
            )
            token = tokens[
                "unlisted_inspector" if client == "inspector" else "unlisted_fastmcp"
            ]
            expect_server_error(
                lambda raw=raw, client=client, token=token, wrong_run=wrong_run: verify_unlisted_probe(
                    raw,
                    client,
                    token,
                    "xnetvn-delete-user",
                    wrong_run,
                ),
                {expected},
            )
    except Exception:
        return _self_test_failed("unlisted_method_bucket")
    try:
        human_selected = select_revocation(
            groups.get("human_revocation"),
            "inspector",
            tokens["human_revoke"],
            site=False,
        )
        if not revocation_confirmed(1, human_selected) or revocation_confirmed(
            0, human_selected
        ):
            return _self_test_failed("human_revocation_selected_dict")
        for bad in (
            {**human_selected, "status": 200},
            {**human_selected, "revoked": False},
            {**human_selected, "anonymous": False},
        ):
            if revocation_confirmed(1, bad):
                return _self_test_failed("human_revocation_selected_dict")
        site_selected = select_revocation(
            groups.get("site_revocation"),
            "fastmcp",
            tokens["site_revoke"],
            site=True,
            expected_tool="agent_xnetvn-get-site-info",
        )
        if type(site_selected) is not dict or site_selected["revoked"] is not False:
            return _self_test_failed("site_revocation_selected_dict")
        if (
            not site_revocation_confirmed(1, site_selected)
            or revocation_confirmed(1, site_selected)
            or site_revocation_confirmed(0, site_selected)
            or site_revocation_confirmed(1, {**site_selected, "status": 200})
            or site_revocation_confirmed(1, {**site_selected, "site_unbound": False})
            or site_revocation_confirmed(1, {**site_selected, "anonymous": False})
            or site_revocation_confirmed(1, None)
        ):
            return _self_test_failed("site_revocation_selected_dict")
        duplicate_site_raw = json.loads(json.dumps(groups.get("site_revocation")))
        duplicate_site_records = duplicate_site_raw["fastmcp"]["phases"][
            tokens["site_revoke"]
        ]["records"]
        duplicate_site_records.append(dict(duplicate_site_records[0]))
        expect_server_error(
            lambda: select_revocation(
                duplicate_site_raw,
                "fastmcp",
                tokens["site_revoke"],
                site=True,
                expected_tool="agent_xnetvn-get-site-info",
            ),
            {"duplicate_records", "server_evidence_ambiguous"},
        )
        expect_server_error(
            lambda: select_revocation(
                groups.get("site_revocation"),
                "fastmcp",
                tokens["human_probe"],
                site=True,
                expected_tool="agent_xnetvn-get-site-info",
            ),
            {"wrong_phase"},
        )
        expect_server_error(
            lambda: select_revocation(
                groups.get("overflow_phase"),
                "inspector",
                tokens["phase_overflow"],
                site=True,
                expected_tool="xnetvn-get-site-info",
            ),
            {"server_evidence_overflow"},
        )
        expect_server_error(
            lambda: select_revocation(
                groups.get("wrong_tool_site_revocation"),
                "fastmcp",
                tokens["wrong_tool_site_revoke"],
                site=True,
                expected_tool="xnetvn-delete-user",
            ),
            {"revocation_unconfirmed"},
        )
    except Exception:
        return _self_test_failed("revocation_selected_dict")
    # First-handshake 401 auth-denial transcripts stay outside the 14-entry NEGATIVE_CASES registry.
    try:
        handshake_positive = (
            (
                "human_handshake_inspector_revocation",
                "inspector",
                "human_handshake_inspector",
                False,
                True,
            ),
            (
                "human_handshake_fastmcp_revocation",
                "fastmcp",
                "human_handshake_fastmcp",
                False,
                True,
            ),
            (
                "site_handshake_inspector_revocation",
                "inspector",
                "site_handshake_inspector",
                True,
                False,
            ),
            (
                "site_handshake_fastmcp_revocation",
                "fastmcp",
                "site_handshake_fastmcp",
                True,
                False,
            ),
        )
        for group_name, client, token_name, site, revoked in handshake_positive:
            parsed = parse_option(groups.get(group_name))
            records = parsed[client]["phases"][tokens[token_name]]["records"]
            if (
                len(records) != (1 if site else HUMAN_REVOCATION_REQUESTS[client])
                or any(record != records[0] for record in records)
                or records[0]["method"] != "other"
                or records[0]["tool"] != ""
                or records[0]["status"] != 401
                or records[0]["anonymous"] is not True
                or records[0]["revoked"] is not revoked
            ):
                return _self_test_failed(group_name)
            if site:
                selected = select_revocation(
                    groups.get(group_name),
                    client,
                    tokens[token_name],
                    site=True,
                    expected_tool="agent_xnetvn-get-site-info",
                )
                if (
                    type(selected) is not dict
                    or selected["site_unbound"] is not True
                    or not site_revocation_confirmed(1, selected)
                    or site_revocation_confirmed(0, selected)
                    or revocation_confirmed(1, selected)
                ):
                    return _self_test_failed(group_name)
            else:
                selected = select_revocation(
                    groups.get(group_name),
                    client,
                    tokens[token_name],
                    site=False,
                )
                if (
                    type(selected) is not dict
                    or not revocation_confirmed(1, selected)
                    or revocation_confirmed(0, selected)
                ):
                    return _self_test_failed(group_name)

        def mutated_handshake(group_name, client_name, token_name, **changes):
            raw = json.loads(json.dumps(groups.get(group_name)))
            record = raw[client_name]["phases"][tokens[token_name]]["records"][0]
            record.update(changes)
            return raw

        for group_name, client_name, token_name in (
            (
                "human_handshake_inspector_revocation",
                "inspector",
                "human_handshake_inspector",
            ),
            (
                "human_handshake_fastmcp_revocation",
                "fastmcp",
                "human_handshake_fastmcp",
            ),
        ):
            for changes in (
                {"status": 200},
                {"anonymous": False},
                {"revoked": False},
                {"method": "tools/call", "tool": "xnetvn-delete-user"},
                {"method": "other", "tool": "xnetvn-delete-user"},
            ):
                raw = mutated_handshake(group_name, client_name, token_name, **changes)
                expect_server_error(
                    lambda raw=raw, client_name=client_name, token_name=token_name: select_revocation(
                        raw,
                        client_name,
                        tokens[token_name],
                        site=False,
                    ),
                    {"revocation_unconfirmed"},
                )
            duplicate_raw = json.loads(json.dumps(groups.get(group_name)))
            duplicate_records = duplicate_raw[client_name]["phases"][tokens[token_name]][
                "records"
            ]
            duplicate_records.append(dict(duplicate_records[0]))
            expect_server_error(
                lambda duplicate_raw=duplicate_raw, client_name=client_name, token_name=token_name: select_revocation(
                    duplicate_raw,
                    client_name,
                    tokens[token_name],
                    site=False,
                ),
                {"duplicate_records"},
            )
            # One request that still succeeds after the refused ones must fail the phase.
            accepted_raw = json.loads(json.dumps(groups.get(group_name)))
            accepted_records = accepted_raw[client_name]["phases"][tokens[token_name]]["records"]
            accepted_records.append(dict(accepted_records[0], status=200, revoked=False, anonymous=False))
            expect_server_error(
                lambda accepted_raw=accepted_raw, client_name=client_name, token_name=token_name: select_revocation(
                    accepted_raw,
                    client_name,
                    tokens[token_name],
                    site=False,
                ),
                {"revocation_unconfirmed"},
            )
        for group_name, client_name, token_name in (
            (
                "site_handshake_inspector_revocation",
                "inspector",
                "site_handshake_inspector",
            ),
            (
                "site_handshake_fastmcp_revocation",
                "fastmcp",
                "site_handshake_fastmcp",
            ),
        ):
            for changes in (
                {"status": 200},
                {"anonymous": False},
                {"site_unbound": False},
                {"method": "other", "tool": "agent_xnetvn-get-site-info"},
                {"method": "tools/call", "tool": "xnetvn-delete-user"},
            ):
                raw = mutated_handshake(group_name, client_name, token_name, **changes)
                expect_server_error(
                    lambda raw=raw, client_name=client_name, token_name=token_name: select_revocation(
                        raw,
                        client_name,
                        tokens[token_name],
                        site=True,
                        expected_tool="agent_xnetvn-get-site-info",
                    ),
                    {"revocation_unconfirmed"},
                )
            duplicate_raw = json.loads(json.dumps(groups.get(group_name)))
            duplicate_records = duplicate_raw[client_name]["phases"][tokens[token_name]][
                "records"
            ]
            duplicate_records.append(dict(duplicate_records[0]))
            expect_server_error(
                lambda duplicate_raw=duplicate_raw, client_name=client_name, token_name=token_name: select_revocation(
                    duplicate_raw,
                    client_name,
                    tokens[token_name],
                    site=True,
                    expected_tool="agent_xnetvn-get-site-info",
                ),
                {"duplicate_records"},
            )
        expect_server_error(
            lambda: select_revocation(
                groups.get("human_handshake_inspector_revocation"),
                "fastmcp",
                tokens["human_handshake_inspector"],
                site=False,
            ),
            {"wrong_client"},
        )
        expect_server_error(
            lambda: select_revocation(
                groups.get("site_handshake_fastmcp_revocation"),
                "fastmcp",
                tokens["human_handshake_fastmcp"],
                site=True,
                expected_tool="agent_xnetvn-get-site-info",
            ),
            {"wrong_phase"},
        )
        expect_server_error(
            lambda: select_revocation(
                {
                    "inspector": {
                        "phases": {
                            tokens["human_handshake_inspector"]: {
                                "records": [{"method": "other"}],
                                "overflow": False,
                            }
                        },
                        "overflow": False,
                    }
                },
                "inspector",
                tokens["human_handshake_inspector"],
                site=False,
            ),
            {"server_evidence_malformed"},
        )
        overflow_raw = json.loads(
            json.dumps(groups.get("human_handshake_inspector_revocation"))
        )
        overflow_raw["inspector"]["phases"][tokens["human_handshake_inspector"]][
            "overflow"
        ] = True
        expect_server_error(
            lambda: select_revocation(
                overflow_raw,
                "inspector",
                tokens["human_handshake_inspector"],
                site=False,
            ),
            {"server_evidence_overflow"},
        )
    except Exception:
        return _self_test_failed("revocation_handshake")
    if listed_probe_required_absent(LISTED_POSITIVE_PROBES, LISTED_REQUIRED_ABSENT_PROBES):
        return _self_test_failed("listed_probe_required_absent")
    diagnostic = failure_diagnostic(
        "inspector_denied_xnetvn-delete-user",
        EvidenceError(
            "client_local_unlisted_refusal",
            flags={"client_transport_failure": True},
            exit_class="inspector_pinned_5",
        ),
    )
    expected_keys = {
        "failed_phase",
        "failure_classification",
        "exit_class",
        *BOOL_KEYS,
    }
    if set(diagnostic.keys()) != expected_keys or len(diagnostic) != 12:
        return _self_test_failed("diagnostic_schema")
    if any(type(diagnostic[key]) is not bool for key in BOOL_KEYS):
        return _self_test_failed("diagnostic_schema")
    return {
        "self_test": "ok",
        "recorder": "append_only",
        "strict_refusal": True,
        "negative_cases": len(checked),
        "probe_split": True,
        "listed_probe_invariant": True,
    }


def _run_runtime():
    try:
        main()
        return 0
    except EvidenceError as error:
        sys.stdout.write(
            json.dumps(failure_diagnostic(phase, error), separators=(",", ":")) + "\n"
        )
        return 1
    except Exception:
        sys.stdout.write(
            json.dumps(failure_diagnostic(phase, EvidenceError("harness_error")), separators=(",", ":"))
            + "\n"
        )
        return 1


if __name__ == "__main__":
    if sys.argv[1:] == ["--self-test"]:
        result = self_test()
        sys.stdout.write(json.dumps(result, separators=(",", ":")) + "\n")
        raise SystemExit(0 if result.get("self_test") == "ok" else 1)
    if sys.argv[1:]:
        raise SystemExit(2)
    if os.environ.get("XNETVN_RTL") != "1":
        raise SystemExit(2)
    raise SystemExit(_run_runtime())
