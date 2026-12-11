# Refreshing the Upstream Code-Review Foundation

Adopting a newer upstream release is a dedicated maintenance change, never a side effect of reviewing an unrelated PR.

1. Query the latest stable release from the explicit public upstream `github.com/addyosmani/agent-skills`; do not let `GH_HOST` redirect resolution to another host.
2. Resolve and **peel that release tag once to an immutable commit SHA**. Record the tag and commit SHA.
3. Fetch that exact commit into a temporary/staging location.
4. Inspect the complete `skills/code-review-and-quality` tree at that commit. Review **every file and its contents**, not only `SKILL.md`.
5. Compare the complete reviewed upstream tree and guidance with the current integrated RAN foundation. If the upstream introduces supporting scripts/references/assets, review them explicitly before deciding whether their guidance should be incorporated or whether a reviewed portable file should be vendored.
6. If any fetch, resolution, inspection, or review step fails or is incomplete, stop. Do not apply partial or unreviewed content.
7. Update this RAN skill and its provenance in a dedicated Conventional Commit/PR. If files are vendored in the future, replace their tracked directory from a clean reviewed staging tree; never overlay/force-update a directory in a way that can retain files removed upstream.

For release discovery, prefer an explicitly hosted query such as:

```sh
GH_HOST=github.com gh release view \
  --repo github.com/addyosmani/agent-skills \
  --json tagName \
  --jq '.tagName'
```

Then resolve/peel that tag to a commit SHA using the public Git remote or `gh api --hostname github.com`. All subsequent fetch/comparison work must use the immutable **commit SHA**, not the tag.

Do not use `gh skill update --force` as this repository's refresh mechanism. Do not place review and application in one shell block. Staging/review and applying a reviewed change are separate deliberate steps.
