=== RAN Booster ===
Tags: git, deploy, deployment, github
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 8.3
<!-- x-release-please-start-version -->
Stable tag: 1.0.0-beta.58
<!-- x-release-please-end -->
License: GPL-2.0-only
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Deploy WordPress themes and plugins directly from supported Git providers.

== Description ==

RAN Booster by Rockets Are Nostalgic is a self-hosted repository deployment
plugin for WordPress. GitHub is the bundled provider for repository discovery,
immutable installs and updates, and signed Push-to-Deploy. Compatible Git
provider add-ons use the same public provider contract and retain their own
credential and webhook guidance. It does not use a licence service, vendor
updater, cloud OAuth flow, or external repository picker service.

The Core-owned Extensions page lists RAN-maintained beta extensions using only
local WordPress plugin state and release-bundled artwork. Free extensions are
distributed through their own public repositories and releases. Core stores no
sponsor or entitlement state.

Install the plugin ZIP attached to the intended immutable Beta release in the
canonical GitHub repository. GitHub's generated source archives are not
installable plugin packages. After installation, Booster's bundled updater owns
its WordPress-native update offers; no vendor licence or package service is
required. Use the repository's
[support policy](https://github.com/RocketsAreNostalgic/ran-booster/blob/main/SUPPORT.md)
for ordinary support and its
[security policy](https://github.com/RocketsAreNostalgic/ran-booster/blob/main/SECURITY.md)
for confidential vulnerability reports.

The plugin and theme installation screens include a native repository picker.
For operational providers, it can search public repositories without a token or
list repositories accessible to a saved credential profile. Manual repository
account/name entry remains available and is verified through the provider API.

When the selected Git provider implements the complete release capability set, a
not-yet-installed plugin or theme can be inspected through Core's bundled
release controls. Install downloads and verifies the release itself, then
delegates mutation to WordPress Core; the target must be absent and inactive, remain inactive after install, pass identity checks and then be
adopted by Booster. Partial installed-but-unmanaged, uncertain-state and cleanup
outcomes require inspection before linking or retrying.

Managed package settings use one Updates control for Branch and Published
releases: Disabled blocks Booster-managed replacement, Manual requires an
explicit action, and Automatic permits that source's normal automatic path.
Branch Reinstall deliberately replaces the saved branch copy, including local
changes, after confirmation; it does not look for a newer release. Published
releases use WordPress's native Update action.

Each managed package settings page has a separate Danger zone. **Stop managing**
stops Booster management while leaving files and WordPress activation unchanged.
**Stop managing and delete** is a distinct, server-confirmed action: it is
source-revision fenced and lock-protected; plugins are deactivated and use
WordPress's uninstall/delete path, while active themes, parent themes,
dependencies, unsafe paths and in-flight package work are refused.

Private repositories use named credential profiles scoped to the Git provider,
saved to a site-owned secrets file outside this plugin. Tokens are never stored in the
WordPress database. Deployment-provided constants take precedence when present.
Push-to-Deploy uses manually configured, signed Git provider webhooks. Secrets can
follow provider policy. GitHub supports one secret shared by repositories under
a canonical organization or user, or an exact secret bound to one stable
repository ID; the exact repository secret takes precedence.
Each Git provider tab shows the callback URL, required event, repository context,
and manual setup links beside the saved local secrets. Every repository still
needs its own remote webhook; a saved local secret alone is not a ready hook.
Bundled GitHub webhook management can set up, validate, repair and remove
GitHub repository webhooks using an applicable saved Core credential. Setup can
reuse an applicable saved signing secret or create one only for the repository.
Booster finds the webhook by this site's exact callback URL, so a webhook created
by hand with that URL can also be managed. Running Set up again repairs a
matching webhook by sending it the selected signing secret and Booster's
settings. Booster refuses to act when more than one webhook matches.
Validate checks the settings, then requests a ping; an accepted ping request is
not proof of signed delivery.
Webhook management never enables Automatic deployment; deployment policy
remains a separate administrator decision.

Webhook signatures authorize deployment after WordPress accepts a request;
they do not protect the host, PHP workers, or WordPress bootstrap from traffic.
Use public HTTPS with certificate verification, the provider's JSON delivery
option, an appropriately scoped generated secret under the owner-or-repository
policy above, and only the required push event. Do not cache, challenge,
redirect, or transform either the `/wp-json/`
callback or its `?rest_route=` form. Provider delivery history is authoritative
for timeouts and response status. GitHub does not automatically redeliver failed
deliveries. Enable Bitbucket Request History in advance and use its request UUID
only as a cross-reference; do not assume it is stable across automatic attempts.
Compare the provider identifier with the Git provider request ID shown for webhook
attempts in Booster Activity; absence from Activity is inconclusive for probes
and ignored events. A push that matches no managed package is listed once per
repository, reason and hour.

Switching a package from Branch to Published releases does not remove an
existing repository webhook or local signing-secret setup. The release-managed
package ignores pushes, but another branch-managed package using the same
repository may still need that hook. Keep the setup for a temporary source switch. For long-term
release management, site or repository retirement, or callback or credential
changes, first confirm that no branch package still needs it. Remove the remote
provider webhook before removing an unused local secret, and preserve shared
owner secrets that still serve other packages. For GitHub, use Remove on the
repository's Push-to-Deploy card. For other providers, remove the hook in the provider
UI and then use Manage webhook secrets for unused local material.

Credential profiles accept an optional expiry date. Successful GitHub
validation records GitHub's reported token expiry when present; providers
without equivalent metadata use the manual date. Administrators see
dismissible notices across WordPress admin from 30 days before expiry, with
urgent styling from seven days and after expiry. Missing metadata remains
unknown. Booster performs no background polling, email, token generation, or
automatic rotation.

Booster does not maintain a durable operational log. Deployment activity keeps
bounded, display-safe deployment outcomes, while Troubleshooting runs explicit
diagnostics. Its optional Logging capture records only sanitized Booster events
for 60 minutes, keeps no more than 400 entries, and is removed after a 24-hour
retention window. It neither enables nor replaces WP_DEBUG_LOG and omits PHP,
WordPress, theme, and other-plugin messages.

== Installation ==

1. Install the plugin in the normal WordPress way.
2. Use Install a plugin or Install a theme, then pick a public repository or
   enter `owner/repository` manually. Public repositories need no credential.
3. Only for a private repository, add the required access profile from the
   selected provider tab. The provider-specific guidance links to current
   permissions.
4. For Push-to-Deploy, use the selected provider tab to save and copy an
   appropriately scoped webhook secret. Add the displayed Payload URL, event,
   JSON content type, and same secret to the repository, test delivery, and only
   then deliberately set the package to Automatic.

== Supported beta operations ==

WordPress 7.0 is the declared beta minimum; CI exercises that exact floor and
WordPress 7.2 on PHP 8.3, plus WordPress 7.2 on PHP 8.5. The supported envelope is a
single-site installation using MySQL 8.0 or newer or MariaDB 10.11 or newer,
where Booster's
managed-package and deployment-attempt tables use InnoDB,
WordPress's direct filesystem method is available and WP-Cron works. Booster
does not restrict the WordPress options-table engine. File modifications,
outbound Git provider HTTPS requests and secure writes to WordPress temporary,
content, plugin and theme directories must be available. Multisite and network
activation are not supported for package deployment.

MySQL 8.0 is the tested compatibility floor and MySQL 8.4 LTS is recommended
for production. With a db.php drop-in, Booster requires a WordPress wpdb
instance. A wpdb subclass must inherit every non-private wpdb method except
the constructor, even when db.php is absent. The reviewed Query Monitor 4.1.0
QM_DB class is the exception for query(). Drop-ins and wpdb subclasses must
pass a same-session mysqli probe and the server and InnoDB checks.
SQLite, PostgreSQL and query-routing drop-ins are unsupported. Unsupported
fresh activation stops before schema changes. If an active site's database
becomes unsupported, Booster leaves stored data unchanged, pauses package
storage, Transporter and all deployment paths, and keeps read-only
compatibility Troubleshooting available. Restore a supported database to
resume. Raw moves within the supported MySQL/MariaDB envelope are best effort.
Before a move, export every managed package in a current
Blueprint, explicitly select any eligible file-stored credentials the target
needs, preview the password-protected ZIP, retain it off-site, and keep the
normal database and filesystem backup. The target must still satisfy Booster's
database requirements. Blueprints omit deployment-attempt and delivery-replay
history, webhook secrets and provider-side hooks, constants, locks and worker
state, and source deployment policy. Installed and adopted packages start
Disabled. Every carried credential requires an explicit import, saved-target
or leave choice on a target with the matching provider active. Transfer copies
the credential; it does not remove, revoke or rotate the source. Blueprint V1
cannot reconstruct a source-local automatic-removal date from legacy archives.
Booster does not perform cross-engine table migration.

Booster runs one sequential package mutation at a time and records one of five
states: queued, running, succeeded, failed or needs attention. It uses
WordPress core's updater and temporary-backup behavior, but does not provide a
custom rollback, automatic retry, recovery graph or recurring worker schedule.
Activity reports and the deployment journal share an ordinary-history policy
of 30 days and 2,000 rows by default. In `wp-config.php`, sites may set
`RAN_BOOSTER_HISTORY_ROWS` to an integer from 200 through 100000 and
`RAN_BOOSTER_HISTORY_DAYS` to an integer from 1 through 365. Invalid values use
their respective defaults and appear in Troubleshooting. The former
`RAN_BOOSTER_MAX_ATTEMPT_ROWS` setting is retired and has no effect.
Bounded pruning protects queued, running and unresolved needs-attention work,
and current Activity observations. Retention targets can therefore be exceeded;
the journal refuses new work when safe capacity is unavailable. Activity pages
display at most 25 records, with Load older activity pagination.

Outside a development site, packages that follow a branch are paused until
`RAN_BOOSTER_ALLOW_BRANCH_SOURCES` is set to `true` in `wp-config.php` or the
site's saved branch setting allows them. Installing an older release from a
package's release list requires Updates set to Manual. When
`WP_ENVIRONMENT_TYPE` is set, only `local` or `development` makes a development
site; otherwise a loopback, `.localhost`, `.test` or `.local` home host does.
Published releases (Stable and Preview tracks) and Booster's own updates are
never paused.

Git provider deployments download the whole repository ZIP, even when a package
subdirectory is selected. The target-site default is 50 MiB compressed and
200 MiB expanded. Operators can set a site-wide compressed limit from 1 MiB
through 536,870,911 bytes (just under 512 MiB) with
`RAN_BOOSTER_MAX_DOWNLOAD_BYTES` in `wp-config.php`; Booster derives the expanded
limit at four times that value. This policy covers manual and webhook deployments
and Transporter Blueprint installs without weakening the other archive safety
checks.

The [package update orchestration guide](https://github.com/RocketsAreNostalgic/ran-booster/blob/main/docs/package-update-orchestration.md)
maps release and branch triggers plus every Booster-to-WordPress handoff. The
[deployment execution guide](https://github.com/RocketsAreNostalgic/ran-booster/blob/main/docs/deployment-execution.md)
covers the core-first mutation boundary, provider authentication, immutable
identity, durable attempts, locks, webhook admission and safe outcomes. The
[Core self-update guide](https://github.com/RocketsAreNostalgic/ran-booster/blob/main/docs/core-self-updates.md)
documents source-checkout protection, the official release marker, the
site-level override and the manual-only update boundary.

Browser checks and the disposable WordPress CI proofs are integration evidence
for these controls. They validate the installed WordPress path and do not
represent missing Core runtime code.

Credentials and webhook secrets are authenticated ciphertext in an owner-only
private JSON file outside the WordPress and plugin directories. Conventional
single-site POSIX installations can use the protected Settings storage section's
automatic location. Containers and uncommon layouts can define
`RAN_BOOSTER_ENCRYPTED_SECRETS_DIR` as an absolute private directory outside
the public web root on durable local storage. The directory must be owned by
PHP, readable and writable by PHP, and mode 0700; Booster manages
`ran-booster-store.json` inside it. If an earlier prerelease configuration still defines
`RAN_BOOSTER_ENCRYPTED_SECRETS_FILE`, remove that definition and configure
`RAN_BOOSTER_ENCRYPTED_SECRETS_DIR` instead; Booster ignores the retired
exact-file constant. Its independent key is stored in the non-autoloaded
`ran_booster_secrets_key_v1` WordPress option. Within this filename generation,
deactivation, updates and reinstalling over Booster preserve the encrypted file,
lock and key. Restore the matching encrypted file and database key from the same backup; neither half
is useful alone. Protect, retain and dispose of whole-site backups as secret
material.

This is a clean prerelease filename break. Installations using `secrets.json`
require an owner-performed clean restart before installing this version: export
selected configuration and eligible credentials if wanted, remove the old Booster
stack, and verify its owned state has been cleared. Reinstall, provision fresh
storage, and review a Transporter import or re-adopt the existing packages. No
legacy filename discovery, automatic rename, fallback or old-file deletion is
provided. Transporter omits webhook secrets, remote hooks and deployment history;
retain a separate matching database and filesystem backup before removal.

The PHP Sodium extension and single-site WordPress are required for a fresh
activation.

If an already-active site is updated without Sodium or on multisite, Booster
remains bootable and shows a persistent warning on Booster and Plugins screens.
Managed credential and webhook operations pause; anonymous public-repository
access and package-only Transporter Blueprints remain available.

Deleting Booster through WordPress is permanent local cleanup; deactivation is
not. With Booster active, choose **Export settings before deleting** on its
Plugins row to open the Transporter export section. If it is inactive, activate
it first, then export before returning to Plugins to deactivate and choose
**Delete**. Deactivation itself preserves Booster data.

After its safety checks pass, Delete removes verified Booster-owned credentials
and webhook secrets, their key, managed-package records, deployment journal and
Activity data, owned options and schedules, temporary debug capture, and only
the exact managed `wp-config.php` definition, lock and empty automatic storage
directories. It retains managed plugin/theme files. Provider tokens or PATs and
remote hooks need separate cleanup; independently owned extension data and
manually written configuration are outside this promise.

Before deleting, explicitly select eligible file-backed credentials and the
packages needed on the target; credential-bearing Blueprints are
password-protected, so retain the ZIP and its password securely. Transporter
omits webhook secrets and history, constants and the original storage key;
imported or adopted packages remain deployment
**Disabled**. It is selective reconstruction, not a full backup. Keep matching
database, package-file and private-storage backups; if Transporter is unavailable
or export fails, no successful backup has been made and deletion should wait.

RAN Booster has no WordPress.org release, central authentication service or
unattended self-update. Source checkouts and unverified directories keep the
bundled updater in runtime-only mode: they do not consume Core's release feed or
create a native Core update offer. A verified release ZIP carries a
build-generated provenance marker and may advertise only a newer eligible
public GitHub Release. Repository, tag, commit, exact asset, size and SHA-256
bindings constrain the downloaded package. Unavailable releases, rate limits
and invalid assets fail closed as no update. Prerelease installations may
follow prereleases; stable installations remain on the stable channel.
Automatic updates remain disabled, and WordPress Core performs the
operator-triggered update. Booster remains excluded from its generic repository
deployment machinery. This updates Booster itself and is separate from release
updates for managed packages.

== Development status ==

RAN Booster is in Beta. It began as a GPL fork of WP Pusher. Its PHP namespace is
`RAN`, so its runtime classes are isolated from the upstream plugin. Source
attribution and licensing are recorded in `NOTICE.md` and `license.txt`.

== Notices and attributions ==

Rockets Are Nostalgic™ and RAN Booster™ are trademarks of Rockets Are
Nostalgic. The GPL-2.0-only license covers this plugin's code and documentation,
not those names or RAN logos.

WordPress, GitHub, Bitbucket, Atlassian, GitLab, Codeberg, and WP Pusher are
trademarks of their respective owners. Rockets Are Nostalgic is independent and
is not affiliated with or endorsed by any of them. Third-party trademarks and
brand icons remain the property of their respective owners and are excluded from
the GPL license; they are used solely to identify compatible services.

Third-party admin icons in `RAN/Admin/Component/AdminIcon.php`:

* Git Logo (`repo` glyph): Monochrome adaptation of the "Git Logo" by Jason
  Long (`https://git-scm.com/downloads/logos`), licensed under Creative Commons
  Attribution 3.0 Unported (CC BY 3.0)
  (`https://creativecommons.org/licenses/by/3.0/`), via GitLab SVGs
  (`@gitlab/svgs`, MIT License, Copyright (c) 2011-present GitLab Inc.), adapted
  for monochrome UI use.
* GitHub Primer Octicons (`@primer/octicons`): 29 UI and domain glyphs adapted
  and bundled under the MIT License (Copyright (c) 2026 GitHub Inc.). The
  bundled `ran/booster-github-provider` package also includes `@primer/octicons`
  `mark-github` (MIT; the GitHub mark remains a GitHub trademark excluded from
  the GPL license).

Bundled runtime notices: RAN Booster is a GPLv2 derivative of WP Pusher 3.0.13
and ships four bundled RAN libraries plus synced `ran/admin-shell` runtime
files (GPL-2.0-or-later), HTMX 2.0.10 (0BSD), `@wordpress/ui` / Gutenberg
runtime and static CSS (GPL-2.0-or-later), and MIT-licensed UI runtime
dependencies (`@base-ui/*`, `clsx`, `@floating-ui/*`, `colorjs.io`, `memize`,
`tabbable`, and `use-sync-external-store`).

Notices & trademarks: [NOTICE.md](https://github.com/RocketsAreNostalgic/ran-booster/blob/main/NOTICE.md)
(also bundled as `NOTICE.md` alongside `license.txt` in every release archive).
