# M5 — Users contract

Design authority: D1 through D4 decided 2026-10-09; amended 2026-12-25 under ADR-0021. The user administration tools and the Admin tier were removed because WordPress.org rejected the plugin for letting an outside service administer the site. Only the key owner's own profile read remains; complete runtime acceptance and the independent M5 security gate remain open.

## Private execution boundary

One ability uses toolset `users`: `get-my-profile` at tier `read` with visibility `read`. Visibility never replaces core permissions. HTTP requires the verified key owner's AuthContext; key/site tiers and allow/deny lists still intersect current permissions. Packs never change the actor. The removed administration names are permanently forbidden in `HardDeny` and are never registered; no MCP tool creates, edits, re-roles, bans, resets or ends the session of an account, and no plugin, theme or site setting changes through MCP.

| Ability | Tier | Backing | Additional constraints |
|---|---|---|---|
| get-my-profile | read | REST GET me edit | Owner only, email only when requested |

Each definition has explicit readonly/destructive/idempotent/openWorldHint annotations. All tool descriptions are fixed English and treat profile values as untrusted data.

## Input contracts

Every root input is an object with additionalProperties=false. `get-my-profile` accepts an optional `fields` list from the fifteen allowlisted DTO fields; an unknown field is an `invalid_params` error. No removed administration input exists.

## Output contracts

The default projection returns `id`, `name`, `slug` and `roles`. The optional `fields` list selects from `id`, `name`, `slug`, `link` (string only), `roles`, `registered_date` UTC Z, `description`, `url`, `username`, `email`, `first_name`, `last_name`, `nickname`, `locale` and `meta`; the Group B fields (username, email, first_name, last_name, nickname, locale, meta) require the edit check on the owner. Never status, protected, ban, avatar_urls, capabilities, pass, activation keys, session tokens, embeds or plugin-injected fields. Output passes OutputPipeline redaction and byte bounding.

## Protection and credentials

`DelegationEligibility` refuses every key of an administrator, super administrator or privileged-capability holder at creation, rotation, extension or use; `xnetvn_agent_hub_wp_user_privileged_caps` is an add-only filter. No password is accepted or returned, and no account email is changed. The removed write paths left no cleanup code: an old development site keeps its former role or account metadata until someone repairs it by hand in WordPress.

## Errors and limits

The removed reasons `duplicate_user`, `protected_account`, `role_unavailable` and `cooldown_active` are gone; the profile read uses the shared reasons (`invalid_params`, `forbidden`, `not_found`, `tool_unavailable`, `internal_error`). No user, role, plugin or theme write remains; `INV-009` rejects any new call or route that would add one.

No new site settings: the `users` toolset is automatic from the registry; `WpSiteSettings`, `ENVIRONMENT.md` and admin screens are untouched.
