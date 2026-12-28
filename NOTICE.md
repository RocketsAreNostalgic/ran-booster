# RAN Booster notices

RAN Booster is copyright Rockets Are Nostalgic and is distributed under the GNU
General Public License, either version 2 of the License, or (at your option)
any later version (`GPL-2.0-or-later`). The GNU General Public License version
2 text is included in `license.txt`.

RAN Booster originated as a fork of WP Pusher 3.0.13, created by Peter Suhm and
distributed under GPLv2. All inherited WP Pusher source code has since been
replaced; no upstream WP Pusher source expression remains in this distribution.
Rockets Are Nostalgic acknowledges Peter Suhm's original work and core idea of
deploying WordPress plugins and themes from version-controlled repositories
through WordPress's native updater. RAN Booster is independent and is not
affiliated with or endorsed by Peter Suhm, WP Pusher, or its owners.

Rockets Are Nostalgic™ and RAN Booster™ are trademarks of Rockets Are
Nostalgic. The GPL lets you use, change, and share this plugin, including its
code and documentation, but it does not grant rights to use those names or our
logos as the brand of your own version or to suggest that we made or endorse it.

WordPress, GitHub, Bitbucket, Atlassian, GitLab, Codeberg, and WP Pusher are
trademarks of their respective owners. Rockets Are Nostalgic is independent and
is not affiliated with or endorsed by any of them. Third-party trademarks and
brand icons remain the property of their respective owners and are excluded from
the GPL license; they are used solely to identify compatible services.

Release archives bundle four RAN libraries under GPL-2.0-or-later. Their
licenses are retained beside the bundled runtimes under:

- `vendor/rocketsarenostalgic/booster-github/LICENSE`
- `vendor/rocketsarenostalgic/wp-release-updater/LICENSE`
- `vendor/rocketsarenostalgic/wp-branch-updater/LICENSE`
- `vendor/rocketsarenostalgic/updater-support/LICENSE`

RAN Booster also ships synced `ran/admin-shell` runtime files
(`views/generated/ran-admin-shell.php`,
`views/generated/ran-admin-shell-footer.php`, `assets/ran-admin-shell.css`,
`assets/ran-admin-shell-transitions.css`, and
`assets/ran-section-navigation.js`) distributed under GPL-2.0-or-later.

RAN Booster bundles HTMX 2.0.10, copyright Big Sky Software, under the
Zero-Clause BSD license. Its license is retained beside the bundled runtime
under `assets/lib/htmx/LICENSE`.

The bundled UI runtime includes @wordpress/ui 0.26.0 and portions of
@wordpress/icons and @wordpress/primitives, distributed
under GPL-2.0-or-later, together with generated static CSS from @wordpress/ui
and @wordpress/theme (`assets/lib/ran-booster-wp-ui-static.css` and
`assets/lib/ran-booster-wpds-tokens.css`). The Gutenberg license and notices
are retained at `assets/lib/ran-booster-ui-licenses/GUTENBERG-LICENSE.md`. It
also includes @base-ui/react 1.9.0 and @base-ui/utils 0.5.0 (MIT), and
clsx 2.1.1 (MIT); their license notices are retained in that directory.

The shared foundation and picker overlay also include portions of
@wordpress/compose, @wordpress/deprecated, @wordpress/hooks,
@wordpress/private-apis and @wordpress/theme under the Gutenberg
GPL-2.0-or-later license above. The public @wordpress/ui entry is used;
private-apis is a bundled transitive implementation dependency, not a Booster
integration API. WordPress supplies its own i18n and accessibility services.

The runtime also includes MIT-licensed @floating-ui/core, @floating-ui/dom,
@floating-ui/react-dom and @floating-ui/utils; colorjs.io, memize, tabbable
and use-sync-external-store. Their license texts are retained in
`assets/lib/ran-booster-ui-licenses/`.

## Third-party icon attributions

The admin icon set in `RAN/Admin/Component/AdminIcon.php` includes the
following third-party vector glyphs alongside Booster's own 24x24 stroke icons:

- **GitHub Primer Octicons** (`@primer/octicons`): 30 UI and domain glyphs
  (`repo` via `git-merge`, `broadcast`, `git-branch`, `tag`, `beaker`, `key`,
  `lock`, `history`, `pulse`, `checklist`, `download`, `sync`, `sliders`,
  `paintbrush`, `server`, `terminal`, `file-code`, `book`, `bookmark`, `home`,
  `gear`, `tools`, `rocket`, `eye`, `eye-off`, `close`, `copy`, `check`,
  `chevron-left`, and `chevron-right`) adapted and bundled under the MIT License
  (Copyright (c) 2026 GitHub Inc.).

The bundled `rocketsarenostalgic/booster-github` package
(`vendor/rocketsarenostalgic/booster-github/src/GitHubProvider.php`) also includes the
`@primer/octicons` `mark-github` glyph under the MIT License below; the GitHub
mark remains a trademark of GitHub, Inc. and is excluded from the GPL license.

MIT License text applicable to the bundled GitHub Primer Octicons
(`@primer/octicons`) icon paths above:

```text
MIT License

Copyright (c) 2026 GitHub Inc. (GitHub Primer Octicons / @primer/octicons)

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.
```
