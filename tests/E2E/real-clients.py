"""Run published MCP CLI applications; export only bounded boolean evidence."""
import hashlib
import json
import os
from pathlib import Path
import ssl
import socket
import subprocess
import sys

sys.path.insert(0, str(Path(__file__).parent))
from client_safety import client_environment, require_plain_path, revocation_confirmed

if os.environ.get("XNETVN_RTL") != "1":
    raise SystemExit(2)

RUN = Path("/work/.local/mcp-clients-run")
TOOLS = Path("/work/.local/mcp-clients-tools-v2")
state = json.loads(Path("/work/.local/http-matrix/state.json").read_text())
host = "wp69" if os.environ.get("XNETVN_CLIENT_TLS_FIXTURE") == "1" else os.environ["RTL_ALIAS_WP69"]
env = client_environment(os.environ)
env.update({"MCP_INSPECTOR_SECRET_STORE": "memory", "MCP_STORAGE_DIR": str(RUN / "storage"), "MCP_CLIENT_CONFIG_PATH": str(RUN / "client.json"), "NO_COLOR": "1", "HOME": str(RUN), "XDG_CONFIG_HOME": str(RUN / "config"), "XDG_CACHE_HOME": str(RUN / "cache")})
phase = "certificate"


def invoke(client, method, name=None, config=None):
    """Only fixed application/config arguments; no credential-bearing argv or output."""
    config = RUN / (client + ".json") if config is None else Path(config)
    if client == "inspector":
        argv = [str(TOOLS / "node/node_modules/.bin/mcp-inspector"), "--cli", "--config", str(config), "--server", "agent", "--method", method, "--format", "json", "--stored-auth-only"]
        if name:
            argv += ["--tool-name", name]
    else:
        argv = [str(TOOLS / "python/bin/fastmcp"), "list" if method == "tools/list" else "call", str(config)]
        if name:
            argv += [name]
        argv += ["--json", "--timeout", "15", "--auth", "none"]
    result = subprocess.run(argv, env=env, capture_output=True, text=True, timeout=40)
    if len(result.stdout) > 1048576 or len(result.stderr) > 1048576:
        raise RuntimeError("Unbounded client result")
    body = None
    try:
        body = json.loads(result.stdout)
    except json.JSONDecodeError:
        pass
    return result.returncode, body, result.stderr + (result.stdout if body is None else "")


def logical(client, body):
    """Use each published application's verified JSON shape only."""
    record = body.get("result", {}) if client == "inspector" else body
    return record.get("structuredContent", record.get("structured_content"))


def denied(client, body):
    """A refusal is either a JSON-RPC error or a bound isError result."""
    if not isinstance(body, dict):
        return False
    record = body.get("result", body)
    if not isinstance(record, dict):
        return False
    return record.get("isError") is True or isinstance(body.get("error"), dict)


def fixture(action, *extra):
    """Invoke one fixed owned fixture action, never with a credential argument."""
    argv = ["bash", "/work/infra/remote/run-wp.sh", "wp69", "eval-file", "/work/tests/E2E/http-fixture.php", action]
    argv += [str(item) for item in extra]
    argv += ["--use-include"]
    result = subprocess.run(argv, capture_output=True, text=True, timeout=20)
    if result.returncode != 0:
        raise RuntimeError("Owned fixture action failed")
    return result.stdout

def fixture_json(action, *extra):
    """Parse only the final bounded JSON line of a fixed fixture action."""
    lines = [line for line in fixture(action, *extra).splitlines() if line.strip()]
    if not lines:
        raise RuntimeError("Owned fixture action returned no evidence")
    return json.loads(lines[-1])


def add_headers(config_file, extra):
    """Add only fixed evidence headers to a private 0600 client config."""
    config = json.loads(Path(config_file).read_text())
    config["mcpServers"]["agent"]["headers"].update(extra)
    Path(config_file).write_text(json.dumps(config))


def main():
    global phase
    require_plain_path(RUN)
    require_plain_path(TOOLS)
    if RUN.is_symlink() or not RUN.is_dir() or RUN.stat().st_mode & 0o777 != 0o700:
        raise RuntimeError("Private client directory unavailable")
    for client in ["inspector", "fastmcp"]:
        for suffix in ["", "-site"]:
            config = RUN / (client + suffix + ".json")
            if config.is_symlink() or config.stat().st_mode & 0o777 != 0o600:
                raise RuntimeError("Private client config unavailable")
    # Provision this public certificate via the trusted lab/operator channel, never from the peer.
    certificate = Path("/work/.local/mcp-clients-trust/lab-public-cert.pem")
    require_plain_path(certificate)
    if not certificate.is_file() or certificate.stat().st_mode & 0o777 != 0o600:
        raise RuntimeError("Trusted lab certificate unavailable")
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
    prefixes = {}
    for client in ["inspector", "fastmcp"]:
        for suffix, principal in [("", "user"), ("-site", "site")]:
            config = RUN / (client + suffix + ".json")
            phase = client + suffix + "_list"
            code, body, _ = invoke(client, "tools/list", config=config)
            if code != 0 or not isinstance(body, dict):
                raise RuntimeError("Client listing failed")
            tools = body.get("result", body).get("tools", [])
            names = [item["name"] for item in tools]
            prefix = "agent_" if names and all(name.startswith("agent_") for name in names) else ""
            prefixes[client + suffix] = prefix
            canonical = [name.removeprefix(prefix) for name in names]
            required = ["xnetvn-get-site-info", "xnetvn-list-posts", "xnetvn-get-session-info"]
            forbidden = ["xnetvn-fixture-read", "xnetvn-fixture-write", "xnetvn-fixture-bulk", "xnetvn-delete-user", "xnetvn-create-user"]
            if any(name not in canonical for name in required) or any(name in canonical for name in forbidden):
                raise RuntimeError("Unexpected scoped tool list")
            phase = client + suffix + "_site_info"
            code, body, _ = invoke(client, "tools/call", prefix + "xnetvn-get-site-info", config=config)
            data = logical(client, body) if isinstance(body, dict) else None
            if code != 0 or not isinstance(data, dict) or not isinstance(data.get("name"), str) or not data["name"] or not isinstance(data.get("wp_version"), str) or not data["wp_version"] or not isinstance(data.get("url"), str) or not data["url"].startswith("http"):
                raise RuntimeError("Reviewed site information is unavailable")
            phase = client + suffix + "_session"
            code, body, _ = invoke(client, "tools/call", prefix + "xnetvn-get-session-info", config=config)
            data = logical(client, body) if isinstance(body, dict) else None
            if code != 0 or not isinstance(data, dict):
                raise RuntimeError("Verified client actor is unavailable")
            if principal == "user":
                if data.get("user", {}).get("id") != state["users"]["owner"] or data.get("principal", {}).get("type") != "user" or data.get("key", {}).get("tier_max") != "read":
                    raise RuntimeError("Verified client actor is unavailable")
            elif data.get("user") is not None or data.get("principal", {}).get("type") != "site" or data.get("principal", {}).get("blog_id") != state["site_keys"]["client"]["blog_id"]:
                raise RuntimeError("Verified site principal is unavailable")
            for probe in ["xnetvn-delete-user", "xnetvn-create-user"]:
                phase = client + suffix + "_denied_" + probe
                token = hashlib.sha256((phase + state["control"]).encode("utf-8")).hexdigest()[:32]
                add_headers(config, {"X-Xnetvn-Test-Control": state["control"], "X-Xnetvn-Test-Client": client, "X-Xnetvn-Test-Phase": token})
                code, body, _ = invoke(client, "tools/call", prefix + probe, config=config)
                denial = fixture_json("client-denials")[client]
                if denial.get("phase") != token or denial.get("status") != 200 or denial.get("tool_denied") is not True:
                    raise RuntimeError("Higher-tier client call denial evidence is missing")
                if code == 0 and not denied(client, body):
                    raise RuntimeError("Higher-tier client call was not refused")
            reports[client + suffix] = {"scoped_list": True, "site_info": True, "principal": principal, "higher_tiers_hidden": True}
    phase = "revoke"
    fixture("revoke-read")
    for client in ["inspector", "fastmcp"]:
        phase = client + "_revoked"
        config_file = RUN / (client + ".json")
        add_headers(config_file, {"X-Xnetvn-Test-Control": state["control"], "X-Xnetvn-Test-Client": client})
        code, _, _ = invoke(client, "tools/list", config=config_file)
        evidence = fixture_json("client-denials")[client]
        if not revocation_confirmed(code, evidence):
            raise RuntimeError("Verified client revocation is unconfirmed")
        reports[client]["revoked"] = True
    phase = "revoke_site"
    revoked = fixture_json("revoke-site")
    if revoked.get("id") != state["site_keys"]["client"]["id"]:
        raise RuntimeError("Owned site revocation binding mismatch")
    for client in ["inspector", "fastmcp"]:
        phase = client + "_site_revoked"
        token = hashlib.sha256((phase + state["control"]).encode("utf-8")).hexdigest()[:32]
        config_file = RUN / (client + "-site.json")
        add_headers(config_file, {"X-Xnetvn-Test-Control": state["control"], "X-Xnetvn-Test-Client": client, "X-Xnetvn-Test-Phase": token})
        code, _, _ = invoke(client, "tools/call", prefixes[client + "-site"] + "xnetvn-get-site-info", config=config_file)
        evidence = fixture_json("client-denials")[client]
        if code == 0 or evidence.get("status") != 401 or evidence.get("site_unbound") is not True or evidence.get("anonymous") is not True or evidence.get("phase") != token:
            raise RuntimeError("Verified site revocation is unconfirmed")
        reports[client + "-site"]["revoked"] = True
    sys.stdout.write(json.dumps({"clients": len(reports), "site_principals": True, "site_revocations": True}, sort_keys=True) + "\n")


if __name__ == "__main__":
    try:
        main()
    except Exception as error:
        # Neither traces, credential-bearing config nor raw client output is printed.
        print(json.dumps({"failed_phase": phase, "failure_type": type(error).__name__}))
        raise SystemExit(1)
