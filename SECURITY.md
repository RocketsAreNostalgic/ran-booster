# Security

Only the latest Beta release receives security fixes.

Report vulnerabilities through GitHub's private vulnerability-reporting form:

https://github.com/RocketsAreNostalgic/ran-booster/security/advisories/new

If that form is unavailable, open the
[GitHub issue chooser](https://github.com/RocketsAreNostalgic/ran-booster/issues/new/choose)
and select the `Security reporting help` template. Do not include vulnerability details, repository
credentials, webhook secrets, WordPress salts, database contents, signed URLs,
release assets, customer data, or production log extracts in a public issue.

Include the RAN Booster, WordPress, PHP, and database versions in the private
report. State which Git provider, such as GitHub or Bitbucket, and package
operation were involved, but redact repository and site identities when they are
not needed to reproduce the problem.

## Security advisories

When Core update checks are active, Booster fetches a static, Ed25519-signed
`advisories.json` file from `RocketsAreNostalgic/ran-booster-advisories` on GitHub every
12–24 hours (sending only `User-Agent: RAN-Booster/<version>`, with no site
URL, installation ID, credentials, or usage statistics; GitHub processes the
HTTPS request under GitHub's privacy policy and provides no IP or access logs
to Rockets Are Nostalgic). Advisory checks carry security and compatibility
notices only, are a best-effort informational convenience provided AS-IS under
GPL-2.0-or-later rather than a real-time monitoring service or SLA, and do not
replace testing updates or subscribing to GitHub Security Advisories. Disable
anytime in Booster → Settings or with `define( 'RAN_BOOSTER_ADVISORIES', false );`
in `wp-config.php`.

Booster sends no usage statistics today. If optional usage statistics are
offered in a future release, they will always be off by default and require
explicit opt-in.

Booster verifies every advisory document locally in PHP against two bundled
Ed25519 (`libsodium`) public keys (`advisory-primary-2026` and offline backup
`advisory-backup-2026`), enforces a 60–90 day validity window and epoch-bounded
monotonic `sequence` anti-rollback floor, pins every `action_url` strictly under
`https://github.com/RocketsAreNostalgic/`, and degrades silently on expiry or
verification failure without showing error banners to end-users.

### Vulnerability publishing runbook

For security vulnerabilities, publish the GitHub Repository Security Advisory
first (with exact `ecosystem: composer`, `package: rocketsarenostalgic/<pkg>`,
and affected version range so Packagist imports it immediately into
`composer audit`), then reference that exact
`https://github.com/RocketsAreNostalgic/.../security/advisories/GHSA-...` URL
as `action_url` in `RocketsAreNostalgic/ran-booster-advisories` and publish a
signed immutable release there (zero runtime Packagist calls).
