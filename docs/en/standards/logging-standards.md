# Logging & Auditing Standards (Logging Standards)

> **Standards for audit logging, sensitive information management and data privacy protection in xNetVN Agent Hub WP.**

---

## 1. Log Data Safety Principles (Zero-Leakage Policy)

- **Strictly Prohibit Logging Secrets:**
  - Never record raw secret token strings (`xnv_..._secret` or `xns_..._secret`), HMAC hashes, Pepper keys, user passwords or application passwords in logs or audit tables.
- **No Request Argument Values (No Argument Values):**
  - Audit logs record only **Top-level argument names** in `arg_keys` (e.g. `["post_id", "status"]`).
  - Never record argument values (e.g. post content, emails, post titles) to prevent personal data (PII) or sensitive customer data leakage.
- **IP Masking:**
  - To comply with GDPR, the system supports user IP address masking:
    - IPv4: Clear the last byte (e.g. `192.168.1.123` -> `192.168.1.0`).
    - IPv6: Clear the final 80 bits (e.g. `2001:db8:abcd:0012::1` -> `2001:db8:abcd::`).

---

## 2. Audit Record Structure (`wp_xnetvn_agent_hub_wp_audit`)

Every audit record created must include all of the following standard structured fields:

| Field Name | Data Type | Meaning |
|---|---|---|
| `id` | `BIGINT UNSIGNED` | Auto-incrementing record primary key. |
| `occurred_at` | `DATETIME` | UTC event time; indexed for retention and queries. |
| `request_id` | `CHAR(16)` | Bounded per-request identifier for correlation. |
| `key_id` | `CHAR(12)` | Public key identifier, or `null` when authentication fails before parsing. |
| `user_id` | `BIGINT UNSIGNED` | WordPress user ID, or `null` for an accountless site principal. |
| `transport` | `VARCHAR(8)` | Transport label recorded for the request. |
| `protocol_version` | `VARCHAR(16)` | MCP protocol version when supplied. |
| `mcp_method` | `VARCHAR(40)` | MCP method such as `tools/call`. |
| `ability` | `VARCHAR(191)` | Canonical ability name for a tool call. |
| `outcome` | `VARCHAR(16)` | `success`, `error`, `denied`, `invalid_input`, `auth_failed` or `rate_limited`. |
| `error_code` | `VARCHAR(64)` | Safe error code, never a raw exception. |
| `duration_ms` | `INT UNSIGNED` | Execution time in milliseconds when measured. |
| `ip` | `VARCHAR(45)` | Peer IP address, masked when the privacy setting is enabled. |
| `ua_short` | `VARCHAR(120)` | Truncated User-Agent string. |
| `arg_keys` | `TEXT` | JSON list of supplied top-level argument names only. |
| `principal_type` | `VARCHAR(16)` | `user` or `site`. |
| `credential_ref` | `VARCHAR(16)` | Bounded reference such as `xnv:<key_id>` for a user key or `xns:<key_id>` for a site key. |
| `blog_id` | `BIGINT UNSIGNED` | Blog ID in a multisite network. |

---

## 3. Buffered Asynchronous Writes

- To avoid degrading AI Agent response latency, audit events are temporarily held in the PHP process's internal buffer (`RequestScope`).
- A bulk database table write (`INSERT`) is executed only once at the end of the WordPress lifecycle (`shutdown` hook).
- If the write fails, the plugin fires the `xnetvn_agent_hub_wp_audit_unavailable` action and omits the record. It does not write a PHP `error_log` entry and does not fail the client response.

---

## 4. Retention & Disposal Policy (Retention Policy)

- By default, audit logs are retained for **90 days**.
- A daily cron job (`xnetvn_agent_hub_wp_purge_audit`) deletes records older than the configured number of days in bounded batches, at most 1,000 records per batch, to avoid extended database table locks.
