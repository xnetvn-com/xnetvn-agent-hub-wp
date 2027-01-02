# System Operation Guide

> **A handbook for administrators and operations engineers (SRE / DevOps) monitoring and managing xNetVN Agent Hub WP.**

---

## 1. Periodic Administrator Tasks

### 1.1 API Key Management and Monitoring
- Every week, visit **Agent Hub → Keys**:
  - Review the list of API keys that are currently `active`.
  - Revoke unused keys or keys belonging to personnel who have changed assignments.
  - Check the **Last Used** column to identify unusual keys.
  - Remind users to Rotate keys that are approaching expiry (the system automatically sends an email notification 7 days in advance).

### 1.2 Audit Trail Monitoring
- Visit **Agent Hub → Activity**:
  - Filter by the `auth_failed` outcome to find wrong, expired or revoked tokens, and by `denied` to find tools that a key may not use.
  - Check the request frequency per user and ability. The screen does not show IP addresses; they are stored in the audit table.
  - Ensure that the log cleanup process (`Retention`) runs regularly so that table size stays within the permitted threshold.

---

## 2. WP-CLI Administration Commands

The system supports quick administration tasks through WP-CLI on the server:

```bash
# Check plugin status
wp plugin status xnetvn-agent-hub-wp

# List API keys for a specific user
wp eval 'var_dump( (new \XNetVN\AgentHubWP\Persistence\WpdbKeyRepository($GLOBALS["wpdb"], new \XNetVN\AgentHubWP\Support\SystemClock()))->list_for_user(1) );'

# Manually run the audit cleanup process
wp cron event run xnetvn_agent_hub_wp_purge_audit

# Clear the WordPress object cache after configuration changes
wp cache flush
```

---

## 3. Replacing the Pepper After a Leak

If a database leak is detected and all API keys in the ecosystem need to be invalidated urgently:
1. Access the server or the MySQL database.
2. Delete or overwrite the Pepper option:
   ```bash
   wp option delete xnetvn_agent_hub_wp_pepper
   ```
3. On the next MCP credential request, the plugin creates a completely new random 32-byte Pepper because the option is missing. A page load or plugin restart alone does not create it.
4. **Result:** All existing API keys immediately become invalid (HMAC comparisons no longer match), protecting the website immediately.
5. Notify users to create new API keys to continue using the service.
