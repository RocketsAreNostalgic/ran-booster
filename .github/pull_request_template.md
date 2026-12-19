## Summary

Describe the change and the user-visible or maintenance outcome.

## Why

Explain the problem this solves and any important scope boundary.

## Verification

List the focused checks you ran and their results.

## Checklist

- [ ] The pull-request title uses the repository's Conventional Commit classification so the squash subject is truthful Release Please metadata.
- [ ] The change is focused and does not include unrelated files.
- [ ] I ran `composer check` and `pnpm check`.
- [ ] For changes touching `views/`, `assets/`, or rendered admin UI, I ran `.agents/skills/accessibility-engineering/SKILL.md` (reviewers run it too).
- [ ] For non-trivial changes (`> ~100` changed lines or touching a `>500`-line file), I ran a scoped `.agents/skills/code-simplification/SKILL.md` pass on the diff before opening the PR.
- [ ] Every PR review runs `.agents/skills/code-review/SKILL.md` + `.agents/skills/code-review/references/booster-code-smells.md`.
- [ ] I updated public documentation when behavior or support expectations changed.
- [ ] This PR's title, description, branch, commits, and changes have no local paths, computer or login names, local site names or URLs, or links that only open on one machine.
- [ ] I did not include generated release ZIPs, credentials, secrets, signed URLs, WordPress runtime state, customer data, private source, private repository or site identities, private workbench material, Dex identifiers, vulnerability details, exploit steps, or sensitive reproduction traces.
- [ ] I understand that review does not guarantee merge or release; a maintainer makes those decisions separately.
