=== xNetVN Agent Hub WP ===
Contributors: xnetvn
Tags: mcp, ai, abilities, automation
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html

A private MCP server for AI agents that limits every request to the WordPress permissions of the key owner.

== Description ==

xNetVN Agent Hub WP gives an AI agent a reviewed set of WordPress tools without giving it the site. Each key belongs to a WordPress user, every request is rechecked against that user's current permissions and the key scope, and each call can leave an audit record.

= What you can do =

* **Hand an agent a real, limited identity.** Effective permission is the intersection of the user's capabilities, the key scope, the site ceiling and the selected toolsets. Revoking the key or changing the role applies on the next request. Administrators cannot hold a key.
* **Choose tools one group at a time.** 50 reviewed abilities in six toolsets: content, taxonomy, media, comments, users and system. System is always on; the others are opt-in, and individual abilities can be denied.
* **Keep risky work behind a higher tier.** Abilities are read, write or destructive; write includes moving posts and comments to the trash. A new install ships with the server off and a write ceiling; an administrator enables it, and a destructive key asks for the account password.
* **See and account for what happened.** Activity lists time, user, ability, outcome and transport, with filters for owner, key, ability, outcome and date range; rows are kept 90 days by default. A personal data exporter and eraser cover the owner's keys, activity and preferences.
* **Keep credentials out of reach.** A key is shown once; only an HMAC-SHA256 hash keyed with a separate random per-site pepper is stored. The MCP route takes bearer keys only; management routes take a cookie with a REST nonce.
* **Bound abuse and control media.** Per-key and per-IP limits, a response cap, IP and origin allowlists and a TLS requirement run first. Media upload accepts bounded base64 data with byte, pixel and MIME limits, and the plugin makes no outbound HTTP request.

= Compatibility =

* WordPress 6.9 or later, PHP 8.2 or later.
* Single-site and Multisite suites run on WordPress 6.9 and 7.2.
* English readme; a translation template ships in languages/. No accessibility or performance claim is made.
* The official MCP Adapter 0.7.x (0.7.0 or later, below 0.8.0), active to use MCP. The plugin can be activated without it; MCP stays disabled with an admin notice.
* Clients that send a bearer token; OAuth is not implemented. Client gate covers MCP Inspector 2.9.0 and FastMCP Slim 4.0.11 CLI, not desktop GUIs.

= Privacy, security and your data =

* **Privacy:** Keys, activity, settings and the pepper stay in your database. No telemetry and no vendor service. Key owners get e-mail about their keys through WordPress; the site or the owner can turn it off.
* **Security:** Report vulnerabilities to security@xnetvn.net; never include secrets in a public issue. No bug bounty.
* **Uninstall:** "Delete plugin data when uninstalled" is on by default and removes keys, activity, site options, events and notification preferences. The plugin creates no role. Turn it off first to keep the site data.
* **Source code:** https://github.com/xnetvn-com/xnetvn-agent-hub-wp. The readable JavaScript is in resources/admin/; the built file is in assets/admin/.

= For developers =

* Hooks include xnetvn_agent_hub_wp_loaded, xnetvn_agent_hub_wp_policy_decision, xnetvn_agent_hub_wp_tool_started, xnetvn_agent_hub_wp_tool_finished and xnetvn_agent_hub_wp_lock_release_incomplete (an unacknowledged connection-bound lock release independent of the operation outcome; observational only, receives the owner ID and never changes the result or reacquires the lock).
* Management REST namespace /wp-json/xnetvn-agent-hub-wp/v1/, MCP endpoint /wp-json/xnetvn-agent-hub-wp/mcp, and two capabilities: use_xnetvn_agent_hub_wp and manage_xnetvn_agent_hub_wp, both evaluated dynamically.

= Credits =

* Uses the official MCP Adapter by WordPress.org (GPL-2.0-or-later) and the WordPress Abilities API. The banner and icon of the directory page use no third-party logo.

== External services ==

The plugin has no vendor service and contacts none on its own. It makes no outbound HTTP request; media upload accepts bounded base64 data only. Notification e-mail to key owners is sent with the WordPress mail function (wp_mail). The WordPress core oEmbed request made while core renders post content through REST is a core feature and is not initiated by the plugin.

== Installation ==

= Automatic installation =

1. In your dashboard, go to Plugins > Add Plugin and search for "xNetVN Agent Hub WP".
2. Select Install Now, then Activate.

= Manual installation =

1. Download the plugin zip from WordPress.org.
2. Go to Plugins > Add Plugin > Upload Plugin, choose the zip and select Install Now.
3. Activate the plugin.

= First steps =

1. Install and activate the official MCP Adapter 0.7.x.
2. Under Agent Hub > Settings, turn on "Enable the MCP server" and save.
3. Administrators cannot hold a key. Under Users > Add User, create an account with fewer permissions, for example an Editor, and log in with it.
4. On the Profile page of that account, create a key and copy it. It is shown once.
5. In your client, set the endpoint https://your-site/wp-json/xnetvn-agent-hub-wp/mcp and the header "Authorization: Bearer your_api_key". HTTPS is required.
6. Ask the client to call the tool xnetvn-get-session-info.

== Frequently Asked Questions ==

= Do I need another plugin? =

Yes, to use MCP. Install and activate the official MCP Adapter 0.7.x from https://wordpress.org/plugins/mcp-adapter/. The plugin can be activated without it; it shows an admin notice and keeps the MCP server disabled until the adapter is active. It also checks the adapter version before starting the server.

= Which WordPress and PHP versions do I need? =

WordPress 6.9 or later and PHP 8.2 or later. The test suites run on WordPress 6.9 and 7.2.

= Does this plugin make my site public? =

No. The MCP endpoint is a private route that requires a user-owned bearer key. It registers no public abilities, and a key only narrows what its owner may already do.

= Can agents run arbitrary PHP, SQL or shell commands? =

No. Those capabilities are permanently excluded, and the plugin opens no outbound network connection. The 50 abilities cover content, taxonomy, media, comments, one own-profile read and safe system discovery, each with a fixed description and strict schemas.

= How are API keys stored? =

A key is 60 characters in the form xnv_<key_id>_<secret>. The plaintext value is shown once and never stored. The database keeps an HMAC-SHA256 hash and a key identifier, with a separate random 32-byte pepper in the site's options table.

= What limits can I set? =

Per-key request limits and per-IP failed-authentication limits, maximum key lifetime and count, a response cap, site and key IP allowlists, an origin allowlist, a site risk ceiling, and media byte, pixel and MIME limits.

= Does it work on Multisite? =

Yes. Settings and data are per site. Network-wide deactivation clears scheduled events on every site; uninstall checks each site's setting and keeps shared per-user preferences while any site keeps data.

= What happens to my data when I uninstall? =

Deleting the plugin removes its own data by default: keys and activity tables are dropped, its site options and events are deleted, and notification preferences are removed. Content, media and terms created by agents are not deleted.

= Why do I get a 401 response? =

The key is missing, expired or revoked, or the web server strips the Authorization header. Send "Authorization: Bearer your_api_key", check the key on the Keys page, and ask your host to forward the header. A logged-in session is not a substitute for a key.

= Why do I get a 403 or 429 response? =

A 403 means that the server is off, the request is not HTTPS, the Origin or IP address is not allowed, or the account may not use a key. A missing capability, tier or toolset is not a 403: the tool answers "The tool is unavailable." A 429 means a per-minute limit; wait for Retry-After and retry reads only.

= Where can I get help? =

User guide: https://github.com/xnetvn-com/xnetvn-agent-hub-wp/blob/main/docs/user-guide.md. Support: https://wordpress.org/support/plugin/xnetvn-agent-hub-wp/. Report security issues privately to security@xnetvn.net.

== Screenshots ==

1. Overview - follow the checklist, copy the endpoint, check the connection.
2. Profile of an Editor - create a key with the lowest tier and toolsets the client needs.
3. The new key is shown once - copy it into the client secret store now.
4. Keys - filter by state and owner, then revoke any key; only its owner can rotate it.
5. Tools - see which reviewed abilities a key can reach, with tier and toolset.
6. Activity - tool calls and refused sign-ins with user, ability, outcome and transport.
7. Activity filtered - see which calls were refused and for which ability.
8. Settings: Access - decide who may connect and the highest risk a key can request.
9. Settings: Media - bound data uploads, size and MIME types.
10. Help - connect a client, read the common failures, revoke in an emergency.

== Changelog ==

= 1.0.0 =
* First 1.0 release: 50 private abilities across six toolsets, user-owned keys with per-key scope, audit and privacy tooling, and guarded MCP transport through the official MCP Adapter 0.7.x.
* The plugin can be activated before the MCP Adapter is installed; MCP stays disabled with an admin notice until a supported adapter is active.
* Deactivation clears the plugin's owned scheduled events on the current site, and on every site for network-wide deactivation.
* The plugin makes no outbound HTTP request and ships with the server disabled and a write ceiling.

== Upgrade Notice ==

= 1.0.0 =
First public release. Requires WordPress 6.9, PHP 8.2 and the official MCP Adapter 0.7.x.
