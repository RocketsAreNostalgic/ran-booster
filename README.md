<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/cover-dark.svg">
  <img src="docs/images/cover.svg" alt="">
</picture>

# RAN Booster

Booster by Rockets Are Nostalgic (RAN) deploys your WordPress plugins and themes from Git. It uses WordPress's own updater, with no outside service between your site and your Git provider. Your credentials, and every decision about what gets deployed, stay under your control.

GitHub support is built in. Other Git hosts work through a growing list of integration plugins, such as [Bitbucket Cloud](https://github.com/RocketsAreNostalgic/ran-booster-bitbucket), which is in beta. Support for GitLab and others is planned. With public APIs and an SDK, you can also build your own Git providers, migrators, and other extensions.

Booster is in Beta. Try it on a staging site first.

## How it works

Add a repository in Booster once, then ship each change in one of two ways:

```sh
# Follow a branch. With Push-to-Deploy set up, a push updates your site.
git push origin main

# Follow releases. WordPress offers the new version on its update screens.
gh release create v1.4.0 my-plugin.zip
```

| | Branch | Releases |
| --- | --- | --- |
| **Installs** | The files committed to the branch | The ZIP attached to a published release |
| **Updates arrive** | When you click **Reinstall**, or push with Push-to-Deploy on | On WordPress's own update screens |
| **Good for** | Staging, and quick changes | Production, and code that needs a build |

For each plugin or theme, you choose whether updates wait for you, install automatically, or are turned off.

## Install

You need:

- WordPress 7.0 or newer. Multisite is not supported at this time, though we are actively building toward it.
- PHP 8.3 or newer, with the Sodium and Zip extensions.
- MySQL 8.0 or newer, or MariaDB 10.11 or newer, with InnoDB.

1. Download `ran-booster-<version>.zip` and its `.sha256` file from [Releases](https://github.com/RocketsAreNostalgic/ran-booster/releases). Don't use GitHub's **Source code** files, because they don't include everything Booster needs to run.
2. Check that the ZIP arrived intact. On macOS or Linux, run `shasum -a 256 -c ran-booster-*.zip.sha256` in the folder with both files. It should say `OK`.
3. In WordPress, open **Plugins → Add Plugin → Upload Plugin**, upload the ZIP, and activate it.

## Install your first plugin

Start with a public GitHub repository, so you don't need a token.

1. On a staging or production site, open **Booster → Settings** and turn on **Allow branch sources**. It's off there so that code from a branch can't reach a live site until you decide it should.
2. Open **Booster → Install Plugin**, enter your repository as `owner/name`, and click **Look up**.
3. Keep **Update source** on **Branch** and **Updates** on **Manual**, then click **Install plugin**.
4. Activate it under **Plugins**. New installs arrive inactive.

The **Documentation** tab in Booster covers the next steps, including private repositories, Push-to-Deploy, and releases.

## Before you rely on it

- **Anyone who can publish to a connected repository can run code on your site.** Limit who can push and publish releases.
- **Connecting a plugin or theme that's already installed replaces its files.** Changes made only on the site are lost, unless its folder has its own `.git`.
- **Booster can't undo a database change.** Back up before you update anything that matters.
- **Booster doesn't run npm or Composer.** If you follow a branch, commit your built files.

[Credential storage](docs/settings.md#credential-storage-security-model-and-lifecycle) explains what happens to a saved token when you replace, delete, or revoke it.

## Where next

| If you want to | Start here |
| --- | --- |
| Copy your setup to another site | [Transporter](docs/operator-journeys.md) |
| Move from WP Pusher | [Migration steps](docs/operator-journeys.md#migrate-retained-wp-pusher-packages) |
| Change limits, emails, or other settings | [Settings](docs/settings.md) |
| Fix a problem | **Booster → Troubleshooting** in WordPress |
| Build a Git provider | [Custom Git providers](docs/custom-git-vendors.md) |
| Stop using Booster | [Before you delete it](docs/operator-journeys.md#before-deleting-booster-on-the-source) |
| Report a security problem in private | [Security policy](SECURITY.md) |
| Find anything else | [Documentation index](docs/README.md) |

For questions and bugs, see [Support](SUPPORT.md). To suggest a feature, see [Contributing](CONTRIBUTING.md).

## History and license

Booster began as a fork of WP Pusher 3.0.13, created by the legendary [Peter Suhm](https://petersuhm.com/). We've since replaced all of its code, and Booster isn't affiliated with or endorsed by Peter Suhm, WP Pusher, or its current owners. It's licensed under [GPL-2.0-or-later](license.txt). See [NOTICE.md](NOTICE.md) for trademark details and credits.
