"""Service-free boundaries shared by the owned real-client harness."""
from pathlib import Path


def require_plain_path(path):
    """Reject symlinks in every existing component before private writes."""
    path = Path(path)
    if not path.is_absolute() or ".." in path.parts:
        raise ValueError("Absolute owned path required")
    for component in [*reversed(path.parents), path]:
        if component.is_symlink():
            raise ValueError("Symlink in owned path")


def client_environment(source):
    """Allow only executable lookup; no inherited proxy, TLS or runtime injection."""
    return {"PATH": source.get("PATH", "/usr/local/bin:/usr/bin:/bin")}


def revocation_confirmed(code, evidence):
    """A CLI failure needs independently recorded server authentication denial."""
    return code != 0 and isinstance(evidence, dict) and type(evidence.get("status")) is int and evidence["status"] == 401 and evidence.get("revoked") is True and evidence.get("anonymous") is True


def revoked_call_refused(code, records):
    """Every request that a revoked key sent must be refused, and at least one must be seen."""
    return bool(records) and all(revocation_confirmed(code, record) for record in records)


def execution_delta(before, after):
    """Return how often each tool started between two fixture snapshots."""
    # PHP encodes an empty array as a list.
    before = before if isinstance(before, dict) else {}
    after = after if isinstance(after, dict) else {}
    return {
        name.rsplit("/", 1)[-1]: count - before.get(name, 0)
        for name, count in after.items()
        if count != before.get(name, 0)
    }


GROUP_READS = ("get-site-info", "list-posts", "list-terms", "list-media", "list-comments", "get-my-profile")
# Each write tool with the requested field that its output must repeat.
GROUP_WRITES = {"create-post": "title", "create-term": "name", "upload-media-from-data": "mime_type", "create-comment": "post"}


def group_output_ok(name, data, arguments, owner):
    """Check one tool output against its own request instead of trusting the exit code."""
    if not isinstance(data, dict):
        return False
    if name == "get-site-info":
        return isinstance(data.get("wp_version"), str) and bool(data["wp_version"])
    if name == "get-my-profile":
        return type(data.get("id")) is int and data["id"] == owner
    if name in GROUP_READS:
        return isinstance(data.get("items"), list)
    if name in GROUP_WRITES:
        field = GROUP_WRITES[name]
        return type(data.get("id")) is int and data["id"] > 0 and data.get(field) == arguments[field]
    return False
