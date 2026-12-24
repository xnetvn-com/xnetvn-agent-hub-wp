# Data Retention & Disposal Policy (Data Retention Policy)

> **Rules for retention periods, automated cleanup cycles and safe disposal of audit data and API keys in xNetVN Agent Hub WP.**

---

## 1. Purpose & Principles

- Ensure the system maintains sufficient audit evidence for information security investigations and compliance monitoring.
- Also comply with the principle of limiting personal data retention under the General Data Protection Regulation (GDPR Article 5.1(e)).
- Prevent database growth from degrading website performance over time.

---

## 2. Retention Schedule

| Data Type | Storage Location | Default Retention Period | Disposal Mechanism |
|---|---|---|---|
| **Active API Keys** | `*_xnetvn_agent_hub_wp_keys` | Up to 365 days (or the user-defined `expires_at` date) | Automatically become invalid on that date; revoked immediately upon user request |
| **Revoked / Expired API Keys** | `*_xnetvn_agent_hub_wp_keys` | Kept after revocation/expiry | No automatic key-table purge is implemented; rows remain until privacy erasure or uninstall |
| **Site machine keys** | `*_xnetvn_agent_hub_wp_site_keys` | Kept after expiry; revoked immediately on request | Invalid after expiry; revocation is recorded in `revoked_at`; no automatic key-table purge is implemented |
| **Audit Logs** | `*_xnetvn_agent_hub_wp_audit` | **90 days** by default (the validator accepts 1 to 4,194,304 days in Settings) | Automatically deleted in small batches by daily Cron |
| **Rate Limit Counters** | `wp_options` / Redis Cache | 60 seconds (sliding window) | Expire by TTL, and are purged by the daily audit cron once older than 3 minutes |
| **Personal Data of Deleted Users** | `*_xnetvn_agent_hub_wp_keys`, `*_xnetvn_agent_hub_wp_site_keys` & `*_xnetvn_agent_hub_wp_audit` | Immediately upon an erasure request | Personal keys are deleted; audit rows and site-key `created_by`/`revoked_by` references are anonymized through the WordPress Erase Personal Data workflow |

---

## 3. Automated Purge Workflow

1. **Schedule a Cron Job:**  
   The system registers the daily cron event `xnetvn_agent_hub_wp_purge_audit`.
2. **Delete in Bounded Batches:**  
   - The process deletes at most **1,000 records** in one `DELETE ... WHERE occurred_at < ... LIMIT 1000` statement.
   - If more than 1,000 records require deletion, the system automatically schedules a follow-up run to process the backlog without locking database tables for extended periods or slowing website users' queries.
3. **Failure Signal:**
   A failed purge fires the `xnetvn_agent_hub_wp_audit_unavailable` action. No success count is written to a log.

---

## 4. Handling Complete Plugin Removal (Uninstallation)

- When the plugin is removed through the Plugins administration menu or the `wp plugin delete` command:
  - **Default:** The `uninstall.php` process completely deletes all database tables (`wp_xnetvn_agent_hub_wp_keys`, `wp_xnetvn_agent_hub_wp_site_keys`, `wp_xnetvn_agent_hub_wp_audit`), the Pepper key and all related options.
  - **Data Preservation:** If the Administrator disabled `delete_data_on_uninstall` (enabled by default) on the Settings page, all table data remains intact for subsequent reactivation.
  - **Unreadable Choice:** If the stored `delete_data_on_uninstall` choice cannot be read, the data is kept as well. A choice that can be read is followed even when another stored setting is invalid. On a network, one site that keeps its data also keeps the notification preferences of all users.
