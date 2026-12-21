# RAN Booster

Deploy WordPress plugins and themes directly from Git repositories you control.

GitHub works out of the box, with support for public and private repositories. A beta Bitbucket Cloud extension is also available.

RAN Booster does not require a RAN-operated licensing service, OAuth relay, or
deployment proxy: your WordPress site connects directly to the Git provider
you configure.[^direct-connection]

## From repository to WordPress

1. **Choose a repository.** Start with a public GitHub repository without
   adding a credential, or add a site-controlled token for a private one.
2. **Choose how to follow it.** A managed package can track a branch or its
   published releases.
3. **Choose when Booster may act.** Every package is explicitly Disabled,
   Manual, or Automatic. Installing a package never silently opts it into
   unattended deployment.
4. **Let WordPress do the replacement.** Booster checks the repository and
   downloaded package before handing the change to WordPress. Branch
   deployments are then checked and recorded in Booster Activity;
   published-release operations use WordPress's native or a synchronous result
   path.

### Branches, webhooks, and Push-to-Deploy

For branch deployments, an administrator can replace the installed package
manually or enable **Push-to-Deploy**. When Push-to-Deploy is enabled, a push to
the selected branch can queue the matching package for deployment. Booster
accepts the webhook only when it carries a valid signature for the secret
configured on the site. An exact replay with the same provider delivery ID and
body digest reuses the existing admission instead of deploying the same push
twice; a provider retry with a new delivery ID is a new delivery.

The Git provider must reach the site's webhook URL over public HTTPS on port 443.
Booster reads `localhost`, private addresses and `.local`, `.localhost` or `.test`
hosts as unreachable, whatever the environment type. A URL that passes can still
be blocked, so a verified delivery is the proof. Using a tunnel? Set the site's
address to the tunnel's HTTPS address and Booster's webhook buttons work.
Otherwise create the webhook by hand under Manual setup, with the tunnel's
address in place of the site's in the payload URL.

#### Guided GitHub webhook setup

Setting up webhooks can be a bit daunting, so Booster brings the callback
details, secret, repository context, and setup checks together. Where the
credential permits it, Booster can also set up, validate, repair, and remove
the GitHub webhook. Booster finds the webhook by this site's exact callback URL,
so it can also manage one you created by hand with that URL. Running **Set up**
again repairs a webhook whose settings no longer match. If more than one webhook
uses the URL, remove the duplicates at GitHub first.

You still choose whether the package becomes Automatic; creating a webhook does
not make that decision for you.

### Published release tracking

Booster can track published releases and surface eligible updates through
WordPress's native update flow. Manual does not ask WordPress to install
releases automatically; Automatic permits WordPress's updater to install an
eligible release.

If a GitHub repository is not yet set up to publish releases, the package's
**Release setup guide** provides a GitHub Actions workflow to copy into
`.github/workflows/release.yml`. You review and commit it yourself; Booster does
not commit it for you. The guide is available when the plugin or theme is at the
repository root. The
[package update guide](docs/package-update-orchestration.md) explains how branch
and release deployments differ.

### Develop on a branch and test the published release

1. **Develop locally.** Use hot reload for front-end changes if your project
   supports it. Before pushing to a branch that Booster installs directly, run
   your project's production build, if it has one. Commit the source and the
   files WordPress needs to run it together. Include generated CSS and
   JavaScript, asset manifests, and production dependencies the package loads.
   A PHP-only package with no build step can ship its source files as-is.
2. **Check the committed build in CI.** Rebuild from a clean checkout using the
   project's lockfiles and compare the output with the committed runtime files.
   If they differ, fail the check and fix the commit. An uncommitted rebuild in
   CI would still leave Booster installing the stale files from the branch.
3. **Validate both installs on staging.** Deploy the checked branch commit and
   test the change on staging. Then explicitly install the published beta ZIP
   on staging and test the package again. This catches packaging problems such
   as missing assets or dependencies. Allow Branch and Preview sources on staging
   as needed. See [Branch and pre-release sources](#branch-and-pre-release-sources).
4. **Follow Stable on production.** Publish the stable release and verify its
   ZIP before rolling it out to production.

If your source branch is built only in CI, publish the built ZIP as a prerelease
and install that ZIP on staging. If you want direct branch deployment as well,
let CI alone maintain a deploy branch. Have it commit the complete runnable
package and record the source commit for each build. Point Booster at that
deploy branch. Run builds locally or in CI so WordPress receives a runnable
package.

## Requirements and support

- WordPress 7.0 or newer
- PHP 8.3 or newer with the Sodium and Zip extensions
- MySQL 8.0 or newer, or MariaDB 10.11 or newer, with InnoDB available
- Single-site WordPress; multisite is not supported in this Beta

Fresh activation explicitly checks Sodium and rejects multisite before Booster
writes its own state. WordPress and PHP compatibility are also declared in the
plugin metadata, while Zip is required for archive workflows. If an active site
later falls outside an operational requirement, the site stays bootable but
Booster pauses affected management and deployment operations until the
requirement is restored.

Follow [SUPPORT.md](SUPPORT.md) for ordinary support, non-sensitive defects,
and feature requests. Follow
[SECURITY.md](SECURITY.md) for confidential vulnerability reporting and
[CONTRIBUTING.md](CONTRIBUTING.md) before proposing a change.

## Installation

RAN Booster is in Beta. Download `ran-booster-<version>.zip` and its `.sha256`
from [GitHub Releases](https://github.com/RocketsAreNostalgic/ran-booster/releases),
verify the checksum, and install the ZIP through WordPress. GitHub's generated
**Source code** archives are not installable plugin packages.

## Deactivating and deleting Booster

Deactivation, updates, and reinstalling Booster preserve its managed packages,
deployment history, and encrypted credentials. Deleting Booster through
WordPress permanently removes the local data it can verify belongs to Booster.
Export a Blueprint, remove remote webhooks, and revoke Git provider credentials
before uninstalling.

## Operating and extending Booster

### Move sites with Transporter

Transporter creates a Blueprint ZIP for selected managed package configuration.
Explicitly selecting eligible saved credentials adds a password-protected
briefcase; package-only exports are unencrypted. It gives
you a reconstruction path for a site move without requiring a development
checkout. Blueprints do not include webhook secrets, hooks registered with the
Git provider, deployment history, or WordPress content, and every restored package begins
with deployment **Disabled**. Start with the
[dashboard walkthrough](docs/operator-journeys.md), then use the detailed
[Transporter Blueprint reference](docs/portability-briefcase.md).

Credential transfer is a copy operation. It does not move the source site's
encryption key, revoke or rotate the source credential, or recreate
access and webhooks on the Git provider.

### Choose GitHub support or migrate from WP Pusher

GitHub support is built in. A compatible plugin can provide it instead:
activating that plugin replaces the bundled provider, and deactivating it
restores the bundled one. There is no separate approval step, and the active
plugin can use the GitHub credentials and webhook secrets saved on the site, so
install only one you trust. See
[Choose GitHub support](docs/github-provider-replacement.md) before switching.

For retained WP Pusher packages, start with the
[connected migration journey](docs/operator-journeys.md#migrate-retained-wp-pusher-packages)
and the maintained [Migrator instructions](https://github.com/RocketsAreNostalgic/ran-booster-wp-pusher-migrator/blob/main/README.md).
Booster's **Extensions** page lists the Migrator release selected for your version
of Booster and shows whether the two are compatible.

### Credentials and deployment evidence

Saved Git provider credentials, such as personal access tokens, are encrypted in a
private file outside WordPress and its plugin directories. The encryption key
is held separately in the WordPress database, so a copy of either one alone
cannot reveal the saved tokens.

Booster keeps recent Deployment activity on the site. It reports whether work
succeeded, failed, or needs attention; an uncertain result is not presented as
success. Troubleshooting adds on-demand checks and a temporary log with
sensitive values removed, without turning Booster into a remote monitoring
service.

The [deployment execution guide](docs/deployment-execution.md) covers webhook
verification, deployment recovery, history retention, and repository archive
limits. The [Core self-update guide](docs/core-self-updates.md) covers updates
to Booster itself, which are separate from the plugins and themes it manages.

### Durability & recovery

Deployment truthfulness is a design priority. Every branch-source deployment
records one durable attempt row with an explicit state
(`queued` → `running` → `succeeded` / `failed` / `needs_attention`), bound to a
repository identity issued by the Git provider and an immutable commit. Booster
validates the archive's exact bytes, identity, and paths before WordPress touches the
filesystem, verifies the result afterward, and rejects stale events before
they can roll back newer code; an exact replay creates no additional attempt.

What administrators should watch for:

- An ambiguous outcome is flagged `needs_attention`, never reported as
  success. Review those rows in Deployment activity; every attempt carries a
  stable support reference.
- An interrupted deployment is never silently taken over. A qualified operator
  resolves it through a single protected reconciliation action after
  confirming the process has stopped.
- Troubleshooting provides bounded, on-demand diagnostics; nothing persists
  raw webhook bodies, headers, or credentials.
- If damaged management settings prevent a package’s settings from opening,
  the package screen offers **Stop managing** when Booster can verify the record.
  It keeps installed files and package data; it does not repair them. Eligible
  management records can be removed only after exact-target confirmation.
  Re-adoption creates a new lifetime; stale forms and work cannot act on it.
  Damaged identity, ambiguous targets and unresolved operations are refused.
  See the [management-removal support steps](docs/package-update-orchestration.md#package-management-failure-and-safe-removal).

The [package update orchestration guide](docs/package-update-orchestration.md)
maps every trigger and handoff, and the
[deployment execution guide](docs/deployment-execution.md) covers the runtime
model and day-to-day webhook operations.

### Deployment history retention

Booster uses the same ordinary-history policy for Activity reports and the
operational deployment journal: 30 days and 2,000 rows by default. Sites may set
bounded preferences in **Booster → Settings**. Defined constants override and lock the corresponding preference:

```php
define( 'RAN_BOOSTER_HISTORY_ROWS', 5000 ); // 200 through 100000.
define( 'RAN_BOOSTER_HISTORY_DAYS', 60 );   // 1 through 365.
```

Invalid settings use their defaults and appear in Troubleshooting. Queued,
running, and unresolved needs-attention records are protected. The journal can
refuse new work when protected records exhaust capacity; resolving attention
never invents a successful deployment. Activity pages render at most 25 rows.
The old `RAN_BOOSTER_MAX_ATTEMPT_ROWS` setting is retired for clean-start rollout.

### Branch sources on production

Outside a development site, Booster pauses packages that follow a branch until
the site allows them. When `WP_ENVIRONMENT_TYPE` is set, as a constant or an
environment variable, only `local` or `development` makes a development site;
`production` or `staging` overrides the home address. When it is not set, a
loopback, `.localhost`, `.test` or `.local` home host makes a development site.
To allow branch sources on any other site, turn on **Allow branch sources** in
**Settings → General preferences**, or set its constant:

```php
define( 'RAN_BOOSTER_ALLOW_BRANCH_SOURCES', true );
```

Installing an older release from a package's release list requires **Updates**
set to **Manual** (switching from Branch to an older release needs only its
confirmation). Published releases (both Stable and Preview tracks) and
Booster's own updates are never paused. See [Settings](docs/settings.md) for
the saved setting and its address binding.

### Deployment failure email notifications

Unattended webhook and cron bulk update failures email the site administrator by
default while keeping admin notices active. Sites can toggle this preference under
**Booster → Settings → Notifications**, or lock it in `wp-config.php`:

```php
define( 'RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS', false ); // true or false.
```

A defined boolean overrides and locks the saved setting; any non-boolean value locks
the setting as invalid and falls back to enabled (`true`). Settings and the support
report show the active value and source, and **Troubleshooting → Installation**
reports the constant state.

### Repository download limits

Git provider deployments download a ZIP of the whole repository; selecting a
package subdirectory does not reduce that download. The target site defaults to
50 MiB compressed and 200 MiB expanded. A legitimate larger repository can use
the exact-byte preference under **Booster → Settings → Download limits**. A defined constant overrides and locks that preference:

```php
define( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES', 150 * 1024 * 1024 );
```

The compressed value must be an integer from 1 MiB through 536,870,911 bytes (just under 512 MiB), a ceiling that is portable across supported 32- and 64-bit PHP builds. Booster
derives the expanded limit at four times that value and retains its other ZIP,
identity, path and free-space checks. The same policy covers every registered
Git provider's branch-source manual installs and updates, webhook updates, and
Transporter Blueprint installs. GitHub release inspection, installation and managed updates also receive the
compressed limit; the release updater has independent expanded-archive safeguards.
Installing a release creates no deployment attempt. Booster downloads and verifies
the release ZIP when you install it and does not reuse one from an earlier
inspection. Keep committed development-only files out of the deployed
ref rather than treating a higher limit as a substitute for repository hygiene.

This beta rename does not migrate the old `max_archive_bytes` preference or recognize
`RAN_BOOSTER_MAX_ARCHIVE_BYTES`. Record custom values before upgrading, then
replace the constant or re-enter the value in Settings. Existing queued operations
retain their admitted limits; newly admitted work uses the new setting or default.
The compressed download and derived expanded limit do not set installed size or
History retention. Extension downloads and Blueprint file imports have independent bounds.

### Git provider add-ons

Compatible Git provider add-ons can support additional Git services without
modifying Booster Core. The beta Bitbucket Cloud add-on currently uses manual
webhook setup rather than Core's guided GitHub webhook management. Third-party
provider add-ons may have their own service dependencies and policies.

Git provider authors should start with the
[custom Git provider guide](docs/custom-git-vendors.md) and the
[provider extension contract](docs/provider-extension-contract.md). Name
third-party extensions after your own brand (for example, `"<Your Name> ... for
RAN Booster"`), reserving `RAN` and `Rockets Are Nostalgic` prefixes for
first-party packages.

## Development

For Core development, use PHP 8.3, Composer 2, WP-CLI 2.12.0, Node.js 24.21.0,
and pnpm 11.7.0. Install WP-CLI 2.12.0 as `wp` on your `PATH` using the
[official installation instructions](https://wp-cli.org/#installing), then verify
`wp --version` reports exactly `WP-CLI 2.12.0`:

```sh
wp --version
composer validate --strict --no-check-publish
composer install --no-interaction --prefer-dist --no-progress
pnpm install --frozen-lockfile
composer check
pnpm check
```

The PHP aggregate uses the canonical focused commands `composer lint:syntax`,
`composer standards`, `composer analyze`, and `composer test` while retaining
the existing localisation/generated-state and Admin Shell checks. Use
`composer standards:fix` only when intentionally applying PHPCBF fixes.

Build and verify the runtime-only deployment archive from the exact committed
tree. The build generates the translation template, so it needs WP-CLI 2.12.0:

```sh
version="$(sed -nE 's/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*([^[:space:]]+).*/\1/p' ran-booster.php)"
bash scripts/build-release.sh HEAD "$version"
bash scripts/verify-release.sh "build/ran-booster-${version}.zip" "$version" HEAD
```

The authoritative build and release process is in [RELEASE.md](RELEASE.md).

Modified redistributions of RAN Booster must rename the plugin, remove RAN logos
and brand names, and change the `Update URI` header plus the self-update
repository name and ID in `ran-booster.php`; keep `RAN\` and `ran_booster` in
code intact because add-ons and saved data rely on them.

## Project history and license

RAN Booster began as a GPL fork of WP Pusher 3.0.13, created by the legendary
[Peter Suhm](https://petersuhm.com/). All inherited WP Pusher source code has
since been replaced while honoring the original idea of using WordPress's
updater to deploy plugins and themes from version-controlled repositories—with
site-controlled connections in place of vendor-hosted licensing, OAuth, and
repository-picker services. RAN Booster is independent and is not affiliated
with or endorsed by Peter Suhm, WP Pusher, or its current owners.

The project is distributed under [GPL-2.0-or-later](license.txt) (either
version 2 of the GNU General Public License, or at your option any later
version). That license does not cover the Rockets Are Nostalgic™ and
RAN Booster™ names and logos, which are trademarks of Rockets Are Nostalgic.
Trademark notices, third-party icon and runtime attributions, and historical
provenance are recorded in [NOTICE.md](NOTICE.md) and [license.txt](license.txt);
released changes are in [CHANGELOG.md](CHANGELOG.md).

[^direct-connection]: This direct-connection claim covers Booster Core and RAN-maintained provider integrations. Your or your provider's hosting, proxy, CDN, and network services may still be in the path. Third-party extensions may have their own dependencies and policies.
