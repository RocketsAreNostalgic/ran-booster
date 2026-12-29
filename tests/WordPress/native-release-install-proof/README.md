# Branch-to-release switch proof

Refs #903 and #987. `ReleaseSwitchProof.php` drives the real installed Core: the
public switch preflight and admin POST processor, the release updater's
exact-release path and WordPress's own upgrader (count-one `bulk_upgrade` for a
plugin, `upgrade` for a theme). Remote HTTP is synthetic; every other component
is the installed code, attested against the Core ZIP under test before and after
each switch. Preflight and POST ZIP streams are counted separately. Only
`form-choice-current` submits the rendered standard form; PHPUnit checks version
ordering, versions that cannot be compared, the older-release consent checkbox
and the same-version notice. Each case seeds a Branch package at the case's
starting version, switches in a new process and reads back in another, which
stands in for the next admin page load.

To save WordPress starts, a case whose last process is `readback` or `retried`
also seeds the next case there. `run` and `retry` leave an update-check deletion
for request end, and `fresh` and `branch-return` change that cache too, so a
case that follows `fresh` or `branch-return` seeds in its own process, as the
first case does. Every `run` asserts that its seeded offer is still stored.

| Case | Result | Source after | Native custody |
| --- | --- | --- | --- |
| `same` | Published 1.0.0 installed over the Branch 1.0.0 build | Releases, revision 2 | Cleared |
| `newer` | 2.0.0 installed; Automatic reset to Manual | Releases, revision 2 | Cleared |
| `active` | 2.0.0 installed; activation preserved | Releases, revision 2 | Cleared |
| `compete` | A second switch, run while the first holds the installer, is refused; the first completes | Releases, revision 2 | Cleared |
| `disabled` | `policy_disabled`; files unchanged | Branch | None |
| `failed-download` | `release_unavailable` before the upgrader starts; files unchanged | Branch | None |
| `pre-install` | `switch_uncertain` while native cleanup is pending; files unchanged | Branch | None after shutdown |
| `pre-install-throw` | Interrupted after taking the updater lock, before custody and with no WordPress completion event; files unchanged | Branch | Lock cleared by shutdown |
| `stale` | Preflight confirms A (1.0.0), then B (2.0.0) appears; exactly one mutation ZIP for A is installed | Releases, revision 2 | Cleared before reply |
| `fallback-repaired` | B (2.0.0) lacks a digest at preflight, so A (1.0.0) is confirmed; B is repaired before POST, which installs only A in one mutation ZIP | Releases, revision 2 | Cleared before reply |
| `missing` | A's digest becomes corrupt after preflight while B appears; no mutation ZIP body is delivered and no switch occurs | Branch | None |
| `conflict` | Another package from the same repository is added after the install; the synchronous commit refuses it, so the updater records an uncertain outcome. The reply is uncertain | Branch, with the release files installed | Lock released when the request ends |
| `failed-install` | `switch_uncertain` after synchronous rollback to 1.0.0 | Branch | Lock released |
| `kill` | SIGKILL after the install result: 2.0.0 files, 1.0.0 backup left | Branch | The killed request still owns the updater lock |
| `fresh-finished` | As `failed-install`; after the release, a fresh start | New package on Releases | Cleared |
| `fresh-killed` | As `kill`; after the release, a fresh start | New package on Releases | Cleared |

The source changes only when the updater's finalisation reports a verified
install, in the same transaction that clears native custody. A successful exact install commits before the reply; the page the administrator lands on reads the
source back: every readback settles the reply as the landing page does, and
only a package on Releases is reported enabled. In `conflict` the commit is refused and the package stays on Branch.

The interrupted cases (`conflict`, `failed-install`, `kill`) then pass a release
phase and switch again. The readback checks that a killed request still owns the
updater lock, and that `pre-install-throw` and `failed-install` released theirs.
In the release phase the operator frees a killed request's lock through its
recorded owner (#1331). Every case must then show no lock, a byte-identical
managed row and untouched files. A fresh confirmation can then switch to the
release. The retry must report success with the source already committed and the
updater lock cleared.

The fresh-start cases prove that an operator can always start clean.
`fresh-finished` and `fresh-killed` pass the same release phase, then Stop
managing, delete the files the WordPress way and install the release through
Booster as a new package, leaving no lock.

Before the retry, the proof seeds an ordinary stored update check again. This
site cannot reach WordPress.org, and after a completed install WordPress saves
a check with no response list, to which the release updater does not add its
offer.

Every readback reads the raw `_site_transient_update_*` row and fails if the
one-off offer reached it. Each case seeds a still-fresh stored check holding an
ordinary offer. What else the readback requires of that check depends on the
case:

- `stale-confirmation` and `prerelease-no-consent` are refused before
  installation. The seeded offer must still be stored.
- `choice-disappeared`, `replaced-asset`, `failed-download`, `incompatible-zip`,
  `pre-install`, `pre-install-throw`, `missing` and `failed-install` run
  WordPress's `_maybe_update_*()`, which must leave a check newer than the
  readback's start that holds the ordinary offer again.
- `disabled`, `conflict`, the killed cases and the cases that switch get neither
  requirement. `disabled` proves the `policy_disabled` refusal with the Branch
  source and files unchanged.

A `fresh-` case follows its base case here, and `form-choice-current` switches.

## Reproduction

Provision a fresh WordPress 7.2 site with PHP 8.3, an isolated MySQL 8.4
database, `http://localhost` as its site URL and an administrator named by
`RAN_RELEASE_SWITCH_PROOF_USER` (default `admin`). Create
`.ran-booster-disposable-test-site` containing exactly
`RAN Booster disposable test site` and a newline. Never point this runner at a
retained or release-only site, a symlink or a shared development checkout.

```sh
PHP_BIN=/path/to/php8.3 \
RAN_RELEASE_SWITCH_PROOF_SITE=/absolute/disposable/wordpress \
RAN_RELEASE_SWITCH_PROOF_CORE_ZIP=/absolute/ran-booster.zip \
bash tests/WordPress/native-release-install-proof/switch.sh
```

CI runs every case, the interrupted ones included, for both package types on
the critical MySQL 8.4 and MariaDB 10.11 rows. Each interrupted case releases
its own lock, so all of them run in sequence on one site. A single case runs with, for
example:

```sh
RAN_RELEASE_SWITCH_PROOF_TYPES=plugin RAN_RELEASE_SWITCH_PROOF_CASES=kill \
bash tests/WordPress/native-release-install-proof/switch.sh
```
