# Booster Settings

Open **Booster → Settings** after Extensions. It remains available with skipped
onboarding or unavailable credential storage. It is not a horizontal shell tab.

Settings groups Appearance, Booster core updates, Security advisories, Branch sources and Notifications under General
preferences, and keeps History and Download limits together. With JavaScript,
each switch saves only its own preference automatically. History and Download
limits retain explicit **Save changes**. One bottom action area keeps a
persistent pending indicator beside Save; toggle confirmations do not clear it.
The indicator clears after confirmed numeric persistence or reversion to the
confirmed baseline. It does not time out or dismiss edits.

The General switches use native checkbox controls, with a clickable label
above each switch and an adjacent badge showing the confirmed preference.
Pending changes do not change that badge. The shared adapter uses `UIRoot` and
`Badge` from `@wordpress/ui` for these badges, and `Notice` for Settings errors;
the native fallback remains available if the adapter cannot mount. The two
Settings groups use the shared card surface.
Confirmed saves use the viewport
Snackbar; failed or unconfirmed saves retain an accessible inline error. Help and
validation messages remain below the control. Adoption of WordPress
`ToggleControl` is deferred pending an owner decision on its appearance.

Without JavaScript or HTMX, use **Save setting** beside each switch and **Save
changes** for numeric settings. Check for updates and storage actions remain
separate forms. Code-locked controls retain their configuration explanation;
Save is unavailable when its entire group is locked.

General requests run one at a time in the current document. Rapid switch changes
retain the latest intended value, while an explicit numeric save waits with its
submitted fields held. An unsuccessful or unconfirmed operation stops queued
operations, restores editable numeric controls and requires an explicit retry.
A lost response never proves rollback. Its retry retains the original fence;
a stale result shows current saved values and needs deliberate review before a
new attempt. A post-commit concurrent change likewise requires review rather
than automatically overwriting that administrator's value. Confirmed current
state does not identify which uncertain request committed.

The existing nonautoloaded General option contains one revision per fixed scope
(four today). Every accepted save advances the affected revision, including an
unchanged request, and creates the option on a site that has never saved. This is
a deliberate simplicity trade-off, not an ABA defence: a no-op write cannot
overwrite another change, and its fence is advanced only so that every committed
request is observable as one revision step and a retry of a committed request is
always reported stale rather than guessed to be equivalent. The costs are
accepted. A no-op save in one tab makes another tab's token for the same scope
stale, so that tab shows one "review current values" message even though the
saved values are identical. A first save of defaults on a fresh site writes the
option and its revisions. A legacy autoloaded option is rewritten nonautoloaded by
the first save. Settings never saves on load, blur or a timer, so these costs
occur only when someone presses Save or flips a switch. Skipping no-op writes was
considered and left out because it changes the "one accepted save, one revision
step" contract without a user-visible gain.
Legacy full-form submissions advance every known scope except the Branch sources
override, which is saved only on its own. Confirmed management
clearing writes and advances only when a saved GitHub-hide request exists, and
then advances that scope. Scope tokens preserve
raw value presence/type. The existing management and option locks, strict input
validation, full-document SQL compare-and-set and unrelated option keys remain.
Reads do not initialize revisions. A missing or non-integer counter for a
current scope, a negative counter, a non-string scope key, or an exhausted
current scope fails closed. A counter for a scope this version does not know,
written by a newer Booster, is validated the same way, is never advanced or
removed, and is written back unchanged by every save, so a rollback can still
save the scopes it knows without discarding the newer version's fences. A release
that adds a scope must treat that scope's missing counter as 0, or every existing
site would fail closed on upgrade. A release that removes or renames a scope must
keep writing the old counter, or a rollback to this version would fail closed.
Older running Booster code preserves unknown metadata but cannot advance these
fences. Mixed-version concurrent writes, including old-runtime ABA, are not
qualified; deploy after old requests have drained and retain rollback material.
No deployment lock or automatic migration is introduced here.

A failed submission keeps safe editable attempted values and current saved
values beside its error. A committed preference with failed update-offer cache
cleanup retains that durable warning; it is not described as rolled back.
Confirmed saves use the public WordPress Snackbar near the bottom of the current
viewport without moving the form. It follows WordPress's reduced-motion setting.
Pending
numeric edits and durable errors have separate presentation. Native leave
protection and enhanced navigation confirmation protect unfinished or uncertain
changes. Restored history is marked unconfirmed and requires review/retry with
the retained fence; cached markup is not persistence evidence. Saving does not
prune history, validate credentials or install.

A defined code constant overrides the saved preference and locks its field,
even when false or invalid. Removing the constant restores the dormant saved
value/default. Settings names the constant without assuming its source file.
Invalid history code retains per-field defaults; an invalid download constant refuses
repository archive admission. Existing queued operations keep their admitted archive limit.
The compressed repository ZIP control does not govern installed size or History retention.
It accepts MiB and rounds a decimal value to bytes. Existing
exact byte limits round trip unchanged. Four times that limit is the derived
branch ceiling, while hosting, ZIP safety and the release updater's independent
expansion limit may be stricter. GitHub release inspection, installation and
managed updates also receive the compressed limit. Extension and Blueprint archive limits remain
independent.

One source override governs **Branch sources** in its own scope. On a site that
is not a development site, branch sources are paused until this override is on:
manual and automatic updates, reinstalls, branch installs and switches into
Branch, including Blueprint imports and Portability adoptions, are refused, and
a push is accepted and recorded as paused. Check now still works. Published
releases (both Stable and Preview tracks) and Booster's own updates are never
paused by this setting. Nothing is paused on a development site. When
`WP_ENVIRONMENT_TYPE` is set, as a constant or an environment variable (the two
sources `wp_get_environment_type()` reads), it decides alone: `local` or
`development` is a development site, and `production`, `staging` or any other
value is not, whatever the home address. When it is not set, a home host that is
loopback, `localhost`, or ends in `.localhost`, `.test` or `.local` is a
development site. This decides only the pause; whether a Git provider can reach
the site is decided by its webhook URL alone.
`RAN_BOOSTER_ALLOW_BRANCH_SOURCES` in `wp-config.php`, set to `true` (to keep
an environment on) or `false` (to lock production off regardless of database
copies), wins over the saved value and locks that setting; any other value
counts as off. A saved "on" is bound to the site's address, ignoring the
`http`/`https` scheme, a leading `www.` on a multi-label host (for example
`www.example.com` and `example.com`, but not `www.com`) and a trailing slash.
A database copied from staging to live therefore arrives with Branch sources
off. Overview shows a Needs attention entry while Branch packages are paused,
until you turn the setting on again for the live address. It has its own
revision counter; a document
saved before it existed reads that counter as 0. Turning it off clears cached
plugin and theme update offers. General preferences shows it as Allow branch
sources (Branch sources), saved on its own, and each save writes one log line
with its outcome. Changing Allow branch sources requires `manage_options`,
`update_plugins` and `update_themes`, and is blocked when `DISALLOW_FILE_MODS`
is active; other non-mutation General preferences remain available to
`manage_options` users. An "on" switch names the address it is bound to, a lapsed one
reads "Turned off: the site address changed.", one set by its constant is locked
and reads "Set in configuration." On a development site it is shown on and
locked, ahead of any constant, and a save cannot change it; the saved value is
kept and applies again if the site stops being a development site.

Published releases (both Stable and Preview tracks) are never paused by a site
setting, and Preview releases work on every site via **Include preview
releases** on the package. Installing an older release from a package's release
list requires **Updates** set to `Manual` plus confirming the `"I understand the
database won't be rolled back."` checkbox at the moment of choice, because replacing code cannot roll back
database schema or option changes (switching from Branch to an older release
needs only its confirmation).

Hide GitHub UI requires another locally admitted provider, no managed GitHub
packages (including Disabled/release/branch records), no active custom replacement
and no recovery/unknown condition. It removes the GitHub tab from navigation and
omits GitHub from setup suggestions. Direct links and notices still reach the
GitHub provider page, where saved credential profiles can be managed. GitHub
stays available as a package source, and provider behaviour is unchanged.
Confirmed management clears an existing saved hide request, even under a code
override; it never creates a preference for a constant-only installation.
Removing the last package restores eligibility, not a prior saved hide request.
A code true request may take effect again when eligibility returns.

Notifications governs **Deployment failure email notifications** in its own scope,
without site-address binding. It is on by default so unattended webhook and cron bulk
update failures email the site administrator; turning it off suppresses those emails
while leaving admin notices active. `RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS` in
`wp-config.php`, set to `true` or `false`, overrides the saved value and locks the
setting; any non-boolean value locks the setting with an invalid-configuration error
and falls back to the on (`true`) default. Troubleshooting → Installation reports the
constant state (`Not set`, active code override, or invalid), and the support report
includes the effective preference state and source.

Security advisories governs **Check for RAN Booster security advisories** in its own
scope, without site-address binding. It is on by default when Core update checks are
admitted, fetching the static Ed25519-signed `advisories.json` release asset from
`RocketsAreNostalgic/ran-booster-advisories` every 12–24 hours without credentials, cookies,
referer, or site URLs, and filtering targets locally in PHP. `RAN_BOOSTER_ADVISORIES`
in `wp-config.php`, set to `true` or `false`, overrides the saved value and locks the
setting (`true` forces checks on even when Core self-update discovery is not admitted;
`false` or any non-boolean value fails closed to off). Booster sends no usage
statistics today. If optional usage statistics are offered in a future release, they
will always be off by default and require explicit opt-in.

Secure credential storage is the sole setup/adoption/reset/manual-instruction
home. Operations keep their existing stronger capabilities, purpose nonces,
fresh backend rechecks, matching file/key custody and typed reset safeguards.
General Save cannot operate on storage. Failures stay in the protected Settings
response; fresh verification redirects return to the same section. Old Overview
GET anchors hand off safely; stale operation forms must be resubmitted from
Settings. A Blueprint is not a complete storage backup.

Storage status may authenticate encrypted material under its lock, once per
request; bounded recovery inspection is only for authorized Settings operations.
Overview gets bounded facts with a link. Installation gets configured facts or
an explicit not-checked state without starting authentication/recovery. Opening
Settings defers schema upgrades and sidecar hardening. Existing security expiry
and expired-capture housekeeping still apply; this is not filesystem immutability.

General/check options are nonsecret, nonautoloaded and removed by verified
uninstall, retained on deactivation, and excluded from Blueprint/Briefcase export.
Multisite support and provider/add-on Settings tabs remain outside this feature.

This beta rename does not migrate the old `max_archive_bytes` saved preference or
recognize `RAN_BOOSTER_MAX_ARCHIVE_BYTES`. Before updating, record any custom
value, replace the constant with `RAN_BOOSTER_MAX_DOWNLOAD_BYTES` or re-enter
the value in Settings. The old saved key remains inert; existing queued branch
operations retain their admitted byte snapshots. Newly admitted work uses the
new constant, saved value, or 50 MiB default, in that order.

## Credential storage security model and lifecycle

### Local deletion, replacement, and provider revocation

Deleting or replacing a credential removes the previous value from Booster's
live encrypted store on this site only. **Revoking the token at the Git provider
is the actual revocation control.** Copies retained in filesystem or database
backups, Transporter Blueprints, or external password managers are not
invalidated locally, and full-site backups restore the database and files
together.

Replacing a provider token is distinct from rotating the local store's
encryption key. Replacing a token updates the credential record in place,
preserves the profile ID and package associations, and issues a new material
tag. A retired or past-self-destruct credential value can never silently become
active again: reads withhold expired records, and saving without a fresh
replacement secret refuses to retain secret material from a record past its
self-destruct date. Booster does not rotate the database-held site encryption
key on credential deletion or maintain an envelope rollback counter.

Booster writes the encrypted store via exclusive POSIX locking, atomic
same-directory replacement, and post-write read-back authentication. If a
retirement or replacement write is interrupted before replacement completes, the
live file remains unchanged; if verification fails after replacement, Booster
attempts to restore the prior authenticated ciphertext and otherwise fails
closed as unavailable. If a restore reintroduces an unmatching file or database
key, authenticated decryption fails closed; if a full backup restores an earlier
matching file-and-key pair, Booster cannot detect that rollback locally, which
is why revoking retired tokens at the Git provider remains mandatory.

### Warning when another site address uses the storage

Authenticated credential, webhook, and Blueprint writes record the site's
normalized address (`GeneralPreferenceStore::site_address()`, ignoring `http` vs
`https`, a leading `www.`, and a trailing slash) as an optional `site_origin`
field inside the encrypted schema-v2 payload without changing the outer AEAD
envelope. Legacy files without `site_origin` open quietly as unrecorded, and
read-only checks (Overview, Settings, Site Health, and credential reads) never
modify the file. Ordinary credential writes never overwrite an existing
mismatched `site_origin`.

When a different site address opens healthy storage with a recorded
`site_origin`, one shared read-only check surfaces a warning in Overview,
Settings → Secure credential storage (auto-opening the card, linking to Manual
storage override guidance, and replacing the generic pre-deletion reminder), and
a single direct WordPress Site Health recommendation (registered for admin,
AJAX, WP-CLI, REST, and scheduled WP-Cron Site Health checks), without blocking
operations or exposing the other site's address in UI text, logs, or
`SupportReport`. Resolve the warning in one of two ways:

- If another site shares the same storage folder, give this site its own storage
  folder before changing credentials or deleting Booster. If you copy the
  encrypted file into that new folder, the recorded address comes along with it;
  once this site is using its own folder, select **This storage belongs to this
  site** in Settings → Secure credential storage to clear the warning.
- If this site already has its own storage folder, or its address changed,
  select **This storage belongs to this site** in Settings → Secure credential
  storage to record the current address and clear the warning.

What the check does not catch:

- The first site to save a credential after updating is the one recorded; if
  that site is a copy, the original site shows the warning and the copy does
  not.
- A copy that keeps the same site address is not detected.
- If two sites still share one file, confirming on one clears the warning there
  and causes the other site to show the warning.

Older Booster version compatibility: once `site_origin` is written into a
`schema_version: 2` secrets file, older Booster versions reject the file as
containing unsupported fields (`The Booster secrets file contains unsupported
fields.`). If staging and live share one folder and staging upgrades and saves
first, live cannot read the shared credentials until live is also upgraded (no
data is lost).

### Crash temporary files and automatic storage directories

Stale `.ran-booster-<24-hex>` temporary files left behind by crashed writes are
swept automatically under the exclusive POSIX lock during store write and
maintenance operations. Sweeping only removes regular, single-link, PHP-owned
files matching the exact 24-hex temporary name and safe non-executable,
non-group/world-writable modes (`0600`, or pre-`chmod` crash modes under
standard umasks); fresh files, symlinks, hard links, unexpected modes, and
unrelated files are never touched. Verified `.ran-booster-<24-hex>` temporary
files of any age are also swept under the active leaf's exclusive POSIX lock on
uninstall.

After automatic recovery retargets `wp-config.php` (while the next request
still verifies the adopted configuration), Booster acquires the vacated
automatic leaf's own exclusive POSIX lock, re-confirms its directory identity
and that no ciphertext is present, sweeps its verified crash temporary files,
removes its lock, and removes the vacated leaf directory when empty (preserving
any unrelated files).

On uninstall of a site using Booster-created automatic `.ran-booster/` storage,
Booster acquires the active leaf's exclusive POSIX lock, removes only this
site's active storage set (ciphertext, database key, verified crash temporary
files, and lock), removes the empty active leaf directory, and — when no other
sibling directories or custom files remain — removes Booster's unmodified deny
stubs (`.htaccess`, `index.php`) and the empty `.ran-booster` directory.
Sibling directories under `.ran-booster/` (including stores from other sites or
staging clones that may share a database key) are never scanned or deleted on
uninstall and remain intact alongside the `.ran-booster` root and its deny
stubs. If ciphertext removal fails during uninstall, Booster stops immediately
and preserves the lock file, database encryption key, and `wp-config.php`
storage configuration so the operator can resolve the filesystem error and
retry uninstall cleanly. Operator-configured custom directories
(`RAN_BOOSTER_ENCRYPTED_SECRETS_DIR`) and non-Booster parent directories are
never removed or modified beyond Booster's own managed files.

### Automatic sidecar placement boundaries

Automatic placement checks ancestor directories above the site root for
symlinks, world-writable (`0002`) permissions, and PHP-accessible
group-writable (`0020`) permissions. Booster assumes parent directories above
the site root are host-controlled rather than owned by untrusted local tenants.

Automatic placement supports standard hosting layouts where `DOCUMENT_ROOT` and
`ABSPATH` identify the served root, and refuses placement inside ancestors
matching the seven standard public webroot basenames (`public_html`, `htdocs`,
`www`, `httpdocs`, `public`, `web`, `html`), version-control working copies, or
operating-system temporary directories. Operators hosting WordPress inside a
subdirectory of a custom-named nested virtual host must configure
`RAN_BOOSTER_ENCRYPTED_SECRETS_DIR` explicitly to a verified private directory
outside every served web root.

## Signing-secret limit

Each Git provider stores at most 16 signing secrets by default. Webhook
deliveries reach an unauthenticated endpoint, and Booster checks the signature
against every saved secret for that Git provider before it parses the payload.
The limit bounds that HMAC work per request. One shared owner secret covers
every repository under that owner, so prefer it to per-repository secrets
before raising the limit.

The limit is code-only; it has no Settings control. A site that needs more may
set an integer from 16 through 64 in `wp-config.php`:

```php
define( 'RAN_BOOSTER_MAX_WEBHOOK_SECRETS', 32 );
```

A read-only deployment-constant secret, where a Git provider declares one, does
not count toward the limit but is still checked. Each delivery therefore costs
at most the limit plus one HMAC-SHA256 pass over the 512 KiB body limit: 17 at
the default and 65 at the ceiling of 64. Any other value, including a
non-integer or an out-of-range integer, fails closed to 16, because a lower
limit can only reduce verification work. Troubleshooting → Installation reports
the active value and an invalid constant.

When the limit falls below the number of secrets already saved (for example
after the constant is removed), nothing is deleted and the sidecar stays
readable. Saved secrets stay editable and removable and a new secret is refused.
Webhook verification for that Git provider fails closed with
`profiles_over_limit` until the count is within the limit, and the Provider
overview and every Signing secrets row report those refused deliveries as needing
attention instead of `Ready locally`. Delivery intake
checks the count before any provider policy normalizes stored secrets, so an
over-limit set causes zero material normalizations and zero HMAC checks.
Management actions, such as repairing an existing webhook, still read saved
secrets above the limit.

The Signing secrets table shows `N of LIMIT secrets` in its footer. The `Rows`
page-size control appears only when the limit is above one 20-row page. At the
limit, **Add webhook secret** is disabled with a note pointing to shared owner
secrets, or only to removing a secret when the Git provider offers no owner
scope. A saved secret whose scope the Git provider no longer offers stays in the
table and counts toward the limit; it can be deleted but not edited. If the Git
provider offers no scopes at all, Signing secrets stays available for deletion
only while saved secrets remain.
