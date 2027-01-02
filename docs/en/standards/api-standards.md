# API Design Standards (API Standards)

> **Design standards for the MCP (Model Context Protocol) protocol and the management REST API in xNetVN Agent Hub WP.**

---

## 1. Boundaries Between Two Independent Interfaces

The system provides two completely independent API surfaces with different purposes and protection mechanisms:

```
                                  API SYSTEM
                                       │
            ┌──────────────────────────┴──────────────────────────┐
            ▼                                                     ▼
    [1. MCP Protocol Route]                            [2. Management REST Route]
- Route: /wp-json/xnetvn-agent-hub-wp/mcp          - Route: /wp-json/xnetvn-agent-hub-wp/v1/*
- For: AI Agents                                  - For: Administrators in the WP Dashboard
- Authentication: Bearer Token only              - Authentication: WP Cookie + wp_rest Nonce
- Ignore Cookie & Nonce (lower CSRF risk)         - Reject Bearer Token
```

---

## 2. MCP Protocol Standards (MCP Specification)

### 2.1 Tool Identification & Naming (Tool Naming)
- **Identifier syntax:** `xnetvn/<verb>-<noun>` (all lowercase, separated by hyphens).
- **Standard examples:**
  - `xnetvn/get-session-info`
  - `xnetvn/get-site-info`
  - `xnetvn/discover-abilities`
  - `xnetvn/get-ability-info`
  - `xnetvn/execute-ability`
  - `xnetvn/list-posts`
  - `xnetvn/create-post`

### 2.2 Strict JSON Schema Constraints
- Every Ability must fully declare an **Input Schema** and **Output Schema** as root objects.
- **Input Schema:**
  - `type: "object"`
  - `additionalProperties: false` (prevent injection of unexpected extra arguments).
  - Explicitly declare data types, maximum length (`maxLength`), regex string patterns (`pattern`) and default values (`default`).
- **Output Schema:**
  - Response structure must be clear, with explicit data types.
  - Collections must be wrapped in a paginated object: `{ items: [...], total: int, page: int, total_pages: int }`.
  - A value declared as `object` is returned as a JSON object even when it is empty (`{}`). `OutputPipeline` ensures this for every pack, so a projection needs no cast.

### 2.3 Risk Tier Management (Risk Tiers)
Every tool must belong to exactly 1 of 3 tiers:
- `read`: Read only non-sensitive data (idempotent, safe).
- `write`: Create or update content, or move it to the trash (side effects, but recoverable).
- `destructive`: Permanently delete data (irreversible).

---

## 3. Management REST API Standards (`/v1/*`)

### 3.1 Endpoint Standards
- **HTTP Methods:**
  - `GET`: Query data (no side effects).
  - `POST`: Create a resource (e.g. create an API key).
  - `PATCH`: Update a resource in place; API key scope edits can only narrow permissions.
  - `PUT`: Apply one or more site settings fields; omitted fields keep their current values. It is not a narrow-only operation.
  - `DELETE`: Delete or revoke a resource (e.g. revoke an API key).
- **Main endpoints:**
  - `GET /wp-json/xnetvn-agent-hub-wp/v1/keys`: List the user's or site-wide API keys.
  - `POST /wp-json/xnetvn-agent-hub-wp/v1/keys`: Create an API key.
  - `POST /wp-json/xnetvn-agent-hub-wp/v1/keys/{id}/rotate`: Atomically rotate an API key.
  - `DELETE /wp-json/xnetvn-agent-hub-wp/v1/keys/{id}`: Revoke an API key.
  - `PATCH /wp-json/xnetvn-agent-hub-wp/v1/keys/{id}`: Rename a key or narrow its scope.
  - `GET /wp-json/xnetvn-agent-hub-wp/v1/tools`: List the tool catalog for the Tools screen.
  - `GET /wp-json/xnetvn-agent-hub-wp/v1/diagnostics/auth-header`: Report whether the Authorization header reaches PHP.
  - `GET /wp-json/xnetvn-agent-hub-wp/v1/audit`: Query paginated audit logs.
  - `GET /wp-json/xnetvn-agent-hub-wp/v1/settings`: Get site-wide configuration.
  - `PUT /wp-json/xnetvn-agent-hub-wp/v1/settings`: Update site configuration fields; the request is merged with the current settings. Invalid values answer `400 Bad Request` with a `WP_Error` whose `data.params` maps each invalid setting name to a fixed English message and never contains the submitted value; nothing is stored. The six list settings (`allowed_roles_override`, `allowed_origins`, `site_ip_allowlist`, `trusted_proxy_headers`, `trusted_proxy_cidrs`, `media_mime_denylist`) are covered at both the schema and service layers. The Settings screen reads and saves through this route with the cookie nonce and never uses `options.php`.
  - `GET /wp-json/xnetvn-agent-hub-wp/v1/status`: Read status facts for the Overview screen, including `enabled`, `has_eligible_account`, `active_key_count` and `has_used_key` as booleans and counts only. `has_eligible_account` is site-level: it is true when at least one bounded candidate account passes the protected-account delegation check, not the eligibility of the current caller. The bounded window is the first 100 candidate account IDs in ascending order (up to 100 per role for an override list), so an eligible account beyond 100 candidates can leave the field false; treat it as a status hint, not an exhaustive audit.

### 3.2 HTTP Response Status Code Standards (Status Codes)
- `200 OK`: Successful request with returned data.
- `201 Created`: Resource created successfully (with the new resource data).
- `400 Bad Request`: Input has invalid syntax or violates the schema; `PUT /settings` carries fixed field-keyed messages in `data.params` and never echoes submitted values.
- `401 Unauthorized`: Missing or invalid credentials.
- `403 Forbidden`: The user lacks permission for the action.
- `404 Not Found`: The corresponding resource was not found.
- `429 Too Many Requests`: Request rate limit exceeded.
- `500 Internal Server Error`: Unexpected server error (sensitive error details hidden).
- `503 Service Unavailable`: Service temporarily unavailable (e.g. stored settings or the key storage cannot be read).

## MCP tool execution errors

Tools use isError=true with fixed English reason/message text. Reviewed reasons: invalid_params, forbidden, not_found, post_type_unavailable, taxonomy_unavailable, duplicate_term, invalid_state, unsupported_operation, conflict, partial_failure, restore_failed, payload_too_large, file_type_not_allowed, image_too_large, quota_exceeded, rate_limited, duplicate_comment, comments_closed, tool_unavailable, internal_error. Provider messages/data never pass through. Hidden tools retain the uniform tool_unavailable response. The reason word is bare (for example `tool_unavailable`), while the `WP_Error` code keeps the `xnetvn_agent_hub_wp_` prefix. Unknown mutation outcomes require reconciliation before retrying. See ADR-0015, ADR-0017 and ADR-0018.
