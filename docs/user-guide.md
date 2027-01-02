# xNetVN Agent Hub WP user guide

Version 1.0.0 · last checked against the code on 2026-12-26

xNetVN Agent Hub WP adds a private Model Context Protocol (MCP) server to WordPress. An AI agent connects with a key that belongs to a WordPress user; every request is checked against that user's current permissions and the key's own scope, and each call can be recorded in the activity log. The plugin also gives administrators and key owners the screens needed to create, scope, review and revoke that access.

## Requirements

- WordPress 6.9 or later, PHP 8.2 or later.
- The official MCP Adapter 0.7.x (0.7.0 or later, below 0.8.0), installed and active to use MCP. The plugin itself can be activated without it.
- HTTPS on the site that serves the MCP endpoint. The plugin refuses an insecure transport.
- An MCP client that can send a bearer token in the `Authorization` header. OAuth is not supported.

## Install

1. In your dashboard, go to Plugins > Add Plugin, search for "MCP Adapter", install and activate it.
2. Search for "xNetVN Agent Hub WP", select Install Now, then Activate.
3. For a source checkout, run `composer install` inside the plugin directory before activation.

If the MCP Adapter is missing or outside 0.7.x, the plugin still activates, shows an admin notice, and does not start the MCP server.

## First setup

A new installation ships with the MCP server disabled and a `write` site ceiling, so it answers no MCP call until an administrator enables it.

1. Go to **Agent Hub > Settings > Access**, turn on **Enable the MCP server**, choose the site ceiling, and save. Keep the shipped `write` ceiling unless a reviewed workflow needs permanent deletion.
2. Go to **Agent Hub > Overview**. Follow the five-item Getting started checklist (MCP Adapter, server switch, Editor account, key, application); each item shows Open or Done from the real site state. Copy the MCP endpoint shown there.
3. Sign in with an account that is not an administrator, for example an Editor: administrators and accounts with equivalent privileges cannot hold a key. Open its **Profile** page and create a key with the lowest tier and toolsets the client needs.
4. Copy the key once into the client's secret store. It cannot be recovered later.
5. Configure the client with the endpoint and the key as a bearer token.
6. Return to **Agent Hub > Overview** and use **Check Authorization header** to confirm the web server passes the header to PHP.
7. Ask the client to call the tool `xnetvn-get-session-info` to see the identity, scope and remaining budget it actually has.

The Agent Hub screens share one horizontal section navigation bar: Overview, Keys, Activity, Tools, Settings and Help. Overview also shows the connection and site status facts, each missing value marked Unavailable.

![Overview screen with the five-item getting started checklist, section navigation bar and MCP endpoint](../.wordpress-org/screenshot-1.png)

## Settings reference

All settings live on **Agent Hub > Settings** and are stored per site. Only users with `manage_xnetvn_agent_hub_wp` (by default, administrators) can change them.

Settings are grouped into cards with help text and numeric bounds. **Save settings** sends the changes through the plugin REST route, never through the old WordPress Settings form. When a value is rejected, the message appears beside that field, the typed value stays in the field, and nothing is saved; the message never repeats the submitted value. Leaving the page with unsaved changes warns you first. The site risk ceiling of `write` includes moving posts to the trash; choose `destructive` only for permanent deletion.

### Access

| Setting | What it does | When to change it | Default |
|---|---|---|---|
| Enable the MCP server | Turns the whole endpoint off without deleting keys or settings | First setup, maintenance, incident response, or when MCP is not in use | Off |
| Custom allowed roles | One role per line; used only when the custom role list control is switched on | When key use must be limited to specific roles instead of everyone who can edit posts | Off (no role list) |
| Maximum risk tier for this site | The highest tier any key on the site may request; higher-tier keys stop working | To cap the site at read or write work, or to raise it for permanent deletion | Write |
| Disable the adapter default server | Stops the MCP Adapter from registering its own default server; this plugin's endpoint keeps working | When the adapter's default server would expose a second surface | Off |

### Network

| Setting | What it does | When to change it | Default |
|---|---|---|---|
| Additional allowed browser origins | One origin per line, for example `https://app.example.com`; empty allows only this site | When a browser-based client on another origin must connect | Empty |
| Allowed IP networks for this site | One CIDR range per line, for example `203.0.113.0/24`; empty allows every address | To restrict the endpoint to known networks | Empty |
| Trusted TLS proxy header names | Only `X-Forwarded-Proto` is accepted, and only from a trusted proxy network | When a load balancer terminates TLS in front of WordPress | Empty |
| Trusted proxy IP networks | One CIDR range per line; proxy headers are read only for these networks | Together with the previous setting | Empty |
| Accept the fallback API key header | Accepts `X-XNETVN-API-KEY: Bearer <key>` when the `Authorization` header is missing | Only for a host or client that cannot send `Authorization` | On |

### Limits

| Setting | What it does | When to change it | Default |
|---|---|---|---|
| Maximum active keys per user | Refuses one more active key beyond this number | To tighten or relax per-user key counts | 10 |
| Maximum key lifetime in days | The longest expiry a key can request | To force shorter credential lifetimes | 365 |
| Requests per key per minute | Requests one key may send per minute | To fit the site's capacity or a client's retry policy | 120 |
| Failed authentication attempts per IP per minute | Failed attempts one address may make before it is throttled | To harden or relax brute-force protection | 10 |
| Maximum tool output in bytes | The largest tool response returned before it is truncated | When large exports are needed, or responses are too heavy | 262144 (256 KB) |

### Audit and data

| Setting | What it does | When to change it | Default |
|---|---|---|---|
| Audit retention in days | Days activity rows are kept before the daily cleanup removes them | To match your retention policy | 90 |
| Mask IP addresses in audit and key metadata | Stores only the IPv4 /24 or IPv6 /48 network | When IP addresses are personal data you must not keep in full | Off |
| Delete plugin data when uninstalled | Removes keys, activity rows and settings when the plugin is deleted | Turn it off before deleting the plugin if you want to keep the data | On |

### Notifications

| Setting | What it does | When to change it | Default |
|---|---|---|---|
| Notify owners when keys are created | Emails the owner through WordPress mail | To reduce mail volume | On |
| Notify owners when an administrator revokes a key | Emails the key owner | To keep owners informed of admin actions | On |
| Notify owners before keys expire | Daily check for keys close to expiry | When expiry mail is noise | On |
| Notify owners about unusual IP use | Emails the owner when a key is used from a changed network | On shared or mobile networks | On |

Each owner can also switch all key emails off on their own Profile page. That preference applies to the owner across the site.

### Media

| Setting | What it does | When to change it | Default |
|---|---|---|---|
| Data upload maximum bytes | The largest inline upload accepted | To cap request size | 1048576 (1 MB) |
| Maximum image pixels | The largest image accepted, in pixels | To reject decompression bombs or huge images | 40000000 (40 MP) |
| Additional denied media MIME types | One MIME type per line, for example `image/svg+xml`; refused in addition to the built-in list | When your site must refuse a type WordPress would accept | Empty |

![Settings screen with grouped fields and help text](../.wordpress-org/screenshot-8.png)

## How to

### Create a key

1. Sign in as the account that will own the key and open its **Profile** page. Nobody can create a key for another account.
2. Enter a name, an expiry in days, and the lowest risk tier the client needs. The form shows the default expiry `min(90, max_key_lifetime_days)` and keeps it as the starting value.
3. Select the toolsets the client needs. System is always enabled; the others are opt-in.
4. Optionally open **Advanced settings** to add allowed IP networks and blocked abilities.
5. Select **Create key**. The key appears once in a dialog that closes only with **I have saved the key**; Escape and clicking outside do not close it. Copy the value into the client's secret store before closing, because the key is never shown again after the dialog closes. Closing the dialog, leaving the page or a failed request clears the key and any password.

Destructive keys require your current password at creation; the field appears only for that tier. If a create or rotate answer is lost, the screen sends no second request and shows: "The result is uncertain: the request may have completed. Reload the list, and if the new key appears, revoke it. Do not create a replacement before checking."

Administrators cannot hold a personal key. The profile explains why and, when you can create users, links to create a new account.

![Profile page with the create-key form and toolset choices](../.wordpress-org/screenshot-2.png)

### Give the key to a client

1. Open **Agent Hub > Help** and copy the MCP endpoint. Help lists four guided steps, a read-only configuration sample that names `MCP_API_KEY` and `REDACTED`, troubleshooting for `401`, `403`, `429` and `503` failures, and the emergency revocation link.
2. Put the key in the client's secret store or an environment variable such as `MCP_API_KEY`.
3. Send the key in the request header as "Authorization: Bearer your_api_key".
4. Never paste a key into the Help page, a log, a screenshot or a support report.

![Help screen with the endpoint, a configuration sample and troubleshooting](../.wordpress-org/screenshot-10.png)

### Browse the tool catalog

1. Open **Agent Hub > Tools**.
2. Search by tool name, label or description, or narrow the list with **Toolset** and **Risk level**.
3. Read the live count, which is announced when the filters change, and open **Technical details** for the stable tool name and required capability.

Tools only lists the catalog: nothing runs and no MCP request is sent from that screen. If no entry matches, select **Clear filters** to see the full list.

### Review activity

1. Open **Agent Hub > Activity**.
2. Filter by owner, key, ability, outcome or date range with the compact filter row, then choose **Apply filters** or **Clear filters**. The screen states the timezone; typed local range values are converted to UTC before the request.
3. Read the outcome column: `success`, `denied`, `error`, `invalid_input`, `rate_limited` or `auth_failed`, and page through the table.
4. Use the result to decide whether a key needs a narrower scope or revocation.

Activity rows never contain argument values, bearer tokens, passwords, hashes or cookies. They do contain the names of top-level arguments, so you can see which fields a request used without seeing their content.

![Activity table with filters](../.wordpress-org/screenshot-6.png)

### Rotate or revoke a key

1. As the owner, find the key on your **Profile** page. As a manager, open **Agent Hub > Keys** and filter by owner or state.
2. On your own key, select **Rotate key** to issue a replacement with the same scope. Only the owner can rotate a key; a manager can only revoke it. The old key expires within 24 hours.
3. Select **Revoke key** to stop future requests with that key immediately.

Rotate a key when you want to replace it on a planned schedule: the old key keeps working for up to 24 hours so the client can switch. For a leaked or compromised key, select **Revoke** instead, because rotation leaves the old credential valid during that window. Revoking is the fastest way to stop an unknown key during an incident.

### Limit who may use keys

1. Open **Agent Hub > Settings > Access**.
2. Switch on **Use this custom role list** and list the roles that may use keys, one per line.
3. Save. An empty list denies every role.

The site administrator role still holds `manage_xnetvn_agent_hub_wp`; this setting controls delegated key use (`use_xnetvn_agent_hub_wp`).

### Prepare media upload limits

1. Open **Agent Hub > Settings > Media**.
2. Set the data upload byte limit and the pixel limit for your site.
3. Optionally add MIME types to the denylist.
4. Ask the client to call `get-media-upload-limits` before uploading, so it can respect the current limits.

The plugin makes no outbound HTTP request. Media upload accepts bounded base64 data only; there is no URL download tool.

![Media settings with upload size and MIME limits](../.wordpress-org/screenshot-9.png)

## AI agent skill pack

If you let an AI agent work through the MCP server, the public [AI agent skill pack](en/guides/agent-skill-pack.md) explains what the pack contains, how to load it, the safety rules and its limits. The pack is documentation only: it grants no permission, cannot manage a key and is not shipped in the WordPress release ZIP.

## Troubleshooting

| You see | Why | What to do |
|---|---|---|
| Requirement not met. Agent Hub MCP is disabled. The official MCP Adapter 0.7.x is required | The adapter is missing or outside 0.7.x | Install and activate the official MCP Adapter 0.7.x |
| Requirement not met. xNetVN Agent Hub requires PHP 8.2 or higher | The server runs an older PHP | Ask your host to upgrade PHP |
| 401 Authentication required | The key is missing, expired, revoked, or the server strips `Authorization` | Send "Authorization: Bearer your_api_key", check the key on Keys, and use Check Authorization header on Overview |
| 403 Origin is not allowed | A browser client sends an Origin outside the allowlist | Add the origin under Settings > Network, or connect without a browser origin |
| 403 A secure transport is required | The request reached the endpoint over HTTP | Move the site and client to HTTPS |
| HTTP 200 with the tool error "The tool is unavailable." | The key owner lacks the WordPress capability, or the tool is outside the tier or toolsets of the key, above the site ceiling or denied | Lower the request scope or grant the capability the owner actually needs |
| 429 Too many requests | The key or the IP address exceeded a per-minute limit | Wait for `Retry-After`, then retry reads only |
| 503 Server configuration is unavailable | Stored settings are invalid or unreadable | The Settings screen is read-only in this state: replace the invalid fields through the management API (`PUT /wp-json/xnetvn-agent-hub-wp/v1/settings`); check the database if it repeats |
| Nothing was saved. Correct the marked fields and save again | A field failed server-side validation | Fix the field that shows the error and save again; your other changes stay on the page and the message never repeats your value |
| 403 or 503 Access is unavailable | 403: the MCP server is off, the IP address is not allowed, or the owner may not use a key (for example an administrator). 503: stored settings or the key storage cannot be read | 403: check Settings and the role of the key owner. 503: repair the stored settings through the management API and check the database |

## Uninstall and your data

With **Delete plugin data when uninstalled** on (the default), deleting the plugin:

- drops the keys and activity tables,
- deletes the plugin's options, including the stored pepper,
- removes the plugin's scheduled events,
- removes per-user notification preferences.

With the setting off, that site's data is kept, but the plugin's scheduled events are still removed. On Multisite each site's setting is checked separately, and the shared per-user notification preferences are kept while any site keeps its data.

Content, media, comments and terms that agents created are ordinary WordPress data and are never deleted by uninstall.

The plugin no longer creates a plugin role or writes a ban snapshot or a password-reset timestamp, so uninstall leaves no plugin role or account metadata behind.

## Privacy

The plugin stores its data in your own WordPress database and sends no telemetry to the plugin author or any third party.

- Each request can write one activity row: timestamp, request ID, transport, outcome, key ID, actor user ID, ability name, error code, duration, MCP method, IP address, a truncated user agent, and the names of top-level arguments.
- Argument values, bearer tokens, passwords, hashes and cookies are never stored.
- IP addresses are stored as received by default. Turn on **Mask IP addresses in audit and key metadata** to keep only the IPv4 /24 or IPv6 /48 network.
- The privacy exporter returns the requesting user's keys, activity rows and notification preferences; the eraser deletes that user's keys and preferences and anonymizes the remaining activity rows.

The plugin makes no outbound HTTP request. Notification e-mail to key owners is sent with the WordPress mail function (`wp_mail`).

## Get help

- Support forum: https://wordpress.org/support/plugin/xnetvn-agent-hub-wp/
- Issues: https://github.com/xnetvn-com/xnetvn-agent-hub-wp/issues
- Security reports: security@xnetvn.net (never include keys or other secrets)
