# ADR-0022: No outbound HTTP requests and safe defaults for new installs

- Status: Accepted (2026-12-26). The project owner decided on 2026-12-24 to
  drop `upload-media-from-url` from 1.0 and to ship the server switched off with
  a `write` ceiling.
- Supersedes: the remote fetching, remote download settings and
  `upload-media-from-url` parts of [ADR-0014](0014-media-policy.md). The rest
  of ADR-0014, including bounded raw-body upload and the kept media tools,
  stays in force.

## Context

The plugin opened an outbound connection only through `upload-media-from-url`,
which downloaded a public HTTPS file before persisting it through the media
upload path. ADR-0014 accepted that tool with a request-private transport,
four `media_remote_*` settings and a deny-only URL hook. WordPress.org requires
the plugin to work without contacting an outside service, and the owner wants
the plugin itself to open no network connection at all.

The same review found that a fresh installation started with `enabled` true and
`tier_ceiling` set to `destructive`, so an administrator who had not configured
the site still allowed every reviewed tool, including permanent deletion.

## Decision

1. Remove `upload-media-from-url` and its thirteen supporting classes:
   `SiteHttpPolicy`, `DownloadBudget`, `FetchedFile`, `NativeDnsResolver`,
   `PublicAddressGuard`, `RemoteRequestState`, `RemoteUrlPolicy`,
   `RequestsDownloadTransport`, `SafeRemoteFetcher`, `DnsResolver`,
   `DownloadTransport`, `RemoteFetcher` and `DownloadReply`. No source under
   `src/`, `assets/` or `uninstall.php` calls cURL, `wp_remote_*`,
   `wp_safe_remote_*`, Requests, sockets or DNS helpers. Repository invariant
   `INV-010` rejects each family.
2. Remove the four `media_remote_*` settings (`media_remote_fetch_enabled`,
   `media_remote_max_bytes`, `media_remote_timeout_seconds`,
   `media_remote_max_redirects`) and the hook
   `xnetvn_agent_hub_wp_remote_url_allowed`. Remove the three
   `remote_fetch_disabled`, `remote_fetch_refused` and `remote_fetch_failed`
   reason codes.
3. `get-media-upload-limits` no longer returns `remote_fetch_enabled` or
   `remote_fetch_max_bytes`. It reports `max_upload_bytes`,
   `data_upload_max_bytes`, `pixels_max` and `allowed_mime_types`.
4. The server is closed by default: `WpSiteSettings::DEFAULTS` sets `enabled`
   to `false` and `tier_ceiling` to `write`. A fresh installation stores no
   settings option and refuses every MCP call with a valid key until an
   administrator enables the server. Raising the ceiling to `destructive`
   remains an explicit administrator choice. A key whose tier exceeds the
   stored ceiling is refused.
5. No migration code is added for stored settings that still carry the
   removed keys. A stored key outside the reviewed defaults makes every
   settings read fail closed with `StorageException`; no real site has used
   the plugin, and the lab sites delete the four keys before updating the
   code. A development site must remove those keys by hand.
6. The plugin itself initiates no outbound HTTP request. The integration test
   runs all 50 tools, the admin pages and the cron hooks, and counts every HTTP
   call whose stack contains plugin production code. `plugin_origin` counts
   calls initiated by plugin code and must be 0. `plugin_any` keeps the
   whole-stack count; the only allowed such call is the WordPress core oEmbed
   request reached through core REST rendering inside `rest_do_request`, which
   the plugin does not initiate. A temporary direct `wp_remote_get` call in a
   plugin source file must fail with `plugin_origin=1`.
7. Remove the separate network test suite (its `test:network` composer script,
   its pinned-transport and remote-fetch cases, its network runner, its fetch
   fixture and its dedicated PHPUnit configuration) and its image fixture. The
   HTTP matrix, the Multisite integration suite and the role/SEO network lab
   matrices remain.

## Contract and data changes

- Abilities: 51 to 50. The media pack has six tools instead of seven. The
  static MCP envelope admits 49 reviewed editorial and system abilities plus
  `xnetvn/get-my-profile`, 50 in total.
- Settings: four keys removed. Shipped defaults change from `enabled=true` and
  `tier_ceiling=destructive` to `enabled=false` and `tier_ceiling=write`.
  Existing stored settings keep their values and still work.
- `get-media-upload-limits`: two fields removed.
- Reasons: three `remote_fetch_*` codes removed.
- Hook: `xnetvn_agent_hub_wp_remote_url_allowed` removed.
- Data: no schema change and no migration.

## Consequences

- The plugin has no remote-fetch code path and cannot download a remote file for
  an MCP client. Media upload remains available from bounded canonical base64
  data through the core attachment REST API.
- A new installation answers no MCP call, including reads, until an
  administrator turns the server on and chooses the site ceiling.
- A development or lab site that stored the removed keys fails closed until
  those keys are deleted; this is intentional, and no automatic rewrite hides
  the stale policy.
- The invariant and counting test prevent a silent return of outbound network
  code. The coverage gate expected skip counts are unchanged.
