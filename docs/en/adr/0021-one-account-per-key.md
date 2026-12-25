# ADR-0021: Every key belongs to one account

- Status: Accepted (2026-12-24). The project owner approved the decision and
  the plan that carries it out.
- Supersedes: [ADR-0018](0018-users-policy.md) and
  [ADR-0020](0020-site-machine-principals.md).

## Context

ADR-0020 added website keys (`xns_`) that belong to a site and to no WordPress
account. They needed a second principal type through authentication, policy,
audit and the admin pages, a third table and a separate author input, because
WordPress itself has no user behind such a request.

A site that wants to automate editorial work can create an ordinary account
with the role it needs and give that account a key. WordPress then checks every
action against a real account, and the audit log names it.

## Decision

1. Every MCP key belongs to exactly one WordPress account. `Authenticator`,
   `RequestScope` and the policy know one principal type. The website keys, their
   `/site-keys` routes, their table, their settings page, the
   `list-content-authors` ability, the `author` input of the post and upload
   abilities and the `principal` block of `get-session-info` are removed.
2. An `xns_` token gets the same 401 answer as any malformed token. Log and
   audit masking, and the skill pack check, still recognize it, so a leaked old
   token is not written in clear text.
3. Two decisions of the superseded records stay in force:
   - **Administrators cannot hold a key.** `DelegationEligibility` refuses
     administrators, super administrators and accounts with an equivalent
     privilege when a key is created, rotated, extended or used.
   - **Every write passes the allowlist and the HTML filter.**
     `SafeMcpEnvelope` lists the abilities a key may use, and
     `SafeEditorialHtml` filters what a key writes, even when the account may
     post unfiltered HTML.
4. The user abilities described in ADR-0018 keep the behavior recorded there for
   as long as they ship. Whether they ship is a separate decision.

## Amendment — 2026-12-25: remove user administration tools and the Admin tier

WordPress.org rejected the plugin because an outside service could administer the site. The owner decided on 2026-12-24 to remove the eleven user administration tools (`create-user`, `update-user`, `set-user-role`, `set-user-status`, `send-password-reset`, `terminate-user-sessions`, `update-my-profile`, `list-users`, `get-user`, `list-roles`, `get-user-capabilities`) and the `admin` risk tier. Point 4 of the decision above is superseded: only `get-my-profile` remains in the users pack, and no MCP tool changes an account, a role, a plugin, a theme or a site setting.

`RiskTier::Admin`, `allow_admin_tier`, `exposed_third_party_abilities` and the `third_party` flag are gone, and an invalid tier filter result fails closed to `destructive`. The removed names are permanently forbidden in `HardDeny`, a stored key row whose tier is `admin` authenticates as `unavailable` (HTTP 503) without an authentication context, and `INV-009` rejects any new `src/` call or route that changes a user, a role, a plugin or a theme.

No cleanup code is added for old ban snapshots or the reset timestamp: their only writers are removed, so a new installation never creates them. An older development site keeps them until someone removes them by hand.

## Data

The schema version goes from 3 to 4, because a lower number would make an
existing development database refuse to load. Version 4 has two tables, keys and
audit.

The website keys were never part of a published release, so no public site can
hold them, and the upgrade contains no data migration and no `DROP` statement. A
development site that ran version 3 keeps the following until someone removes it
by hand:

- the unused `{prefix}xnetvn_agent_hub_wp_site_keys` table;
- the audit columns `principal_type`, `credential_ref` and `blog_id`, with their
  index. Rows written by version 3 keep their old values there, and `credential_ref`
  names the key ID. The erasure of personal data clears the user ID of a row, but
  not these old columns;
- ban snapshots saved by a website key. The current code refuses them, so an
  administrator gives the account its role back in WordPress.

Going back to the old code after the upgrade needs three steps together: the old
code, the database backup taken before the upgrade, and an object cache flush.

## Consequences

- There is one identity to review for each request, and the audit log always
  names the owner of a verified key.
- A site needs one account for each automation. That account is visible in the
  user list and can be limited, suspended or deleted like any other.
- A key can never act outside the role of its account, so editorial work for
  another author needs an account that may edit others' posts.
- The protection layers that arrived together with the website keys stay: the
  allowlist, the eligibility check, the HTML filter, the lock release report, the
  migration of new subsites and the fixed audit projection.

## Alternatives considered

- **Keep website keys and hide the page.** Rejected: the second principal type
  would stay in every security check.
- **Turn website keys into keys of a hidden account.** Rejected: the plugin would
  create an account that nobody asked for.
- **Drop the old table and columns during the upgrade.** Rejected: no public site
  has them, and an upgrade that deletes data needs more care than the leftovers
  cause harm.
