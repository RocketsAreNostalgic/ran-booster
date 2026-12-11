---
name: code-simplification
description: Simplifies RAN Booster PHP, WordPress, HTMX, JS, and CSS code for clarity without changing behavior. Use when code works but is harder to read, maintain, or extend than it should be.
---

# RAN Booster Code Simplification

Use this skill to simplify code by reducing complexity while preserving exact behavior. The goal is not fewer lines for its own sake — it is code that another maintainer can understand, modify, and verify faster.

## Upstream foundation — integrated and self-contained

This skill is a self-contained RAN Booster adaptation of Addy Osmani's `code-simplification` skill. It has no runtime dependency on a separately installed workstation or user-scoped skill.

Current upstream provenance:

- Source: `github.com/addyosmani/agent-skills`
- Skill: `skills/code-simplification/SKILL.md` (blob `c4f794aa3fc63ea041989b30be7a3887c79c53ed`)
- Stable release reviewed: `0.6.19`
- Immutable upstream commit: `57d90c8b288b6d87787e6451f24af6e095ef4488`

## When to Use

- After a feature or fix works and tests pass, but the implementation is heavier or more nested than necessary
- During code review when readability, duplication, or structural complexity is flagged
- When touching deeply nested logic, long methods/functions, or unclear names
- When consolidating duplicated logic or removing dead wrappers introduced during iterative work

**When NOT to use:**

- The code is already clear and idiomatic — do not churn for cosmetic preference
- You do not yet understand what the code does or why it exists — comprehend first
- The change is a bulk cosmetic sweep across untouched files (`AGENTS.md` prohibits drive-by sweeps)
- The module is about to be retired or replaced (e.g., pre-HTMX state machines queued for deletion)

## The Five Principles

### 1. Preserve Behavior Exactly

Do not change what the code does — only how it expresses it. All inputs, outputs, side effects, nonce/capability checks, escaping boundaries, error behavior, and edge cases must remain identical. If you are not sure a simplification preserves behavior, do not make it.

Before every change, verify:
- same output and WordPress hook/filter behavior for every input;
- same error handling, failure modes, and transaction/lock ordering;
- all existing tests pass without modification.

### 2. Follow Project Conventions

Simplification makes code more consistent with Booster's conventions, not external preferences:

1. Check `AGENTS.md` (single source of repository policy) and neighboring files first.
2. Match `RANWordPressPlugin` PHPCS (`snake_case` methods/variables, Yoda conditions, WordPress spacing, strict types) and PHPStan Level 8 (`composer check`).
3. Match `@rocketsarenostalgic/quality-config` Prettier, ESLint, and Stylelint rules (`pnpm check`).
4. Respect `AGENTS.md`'s low-concept-count policy: prefer deleting abstractions and collapsing branches over adding new helpers/DTOs.

### 3. Prefer Clarity Over Cleverness

Explicit, boring code beats clever one-liners that force a reader to mentally unpack control flow or hide PHPStan types.

### 4. Maintain Balance (Chesterton's Fence)

Avoid over-simplification:
- Do not inline a helper that gives a domain invariant a clear name.
- Do not merge two unrelated flows into one branch-heavy method.
- Do not strip defensive boundary checks (nonce, capability, `realpath` containment, escaping, strict comparisons) because they look repetitive.
- Do not strip PHPStan Level 8 `object`-typed `$wpdb` or test-double seams that preserve arbitrary WordPress objects and magic accessors.
- Do not strip `?.querySelector?.` (or similar optional chaining) required by `tests/assets/*.test.mjs` `vm` tests where lightweight DOM doubles omit full `Element` prototypes.
- Do not optimize for raw line count at the expense of readability.

### 5. Scope to What Changed

Default to simplifying code within the current task's diff and owned files. Avoid drive-by refactors of unrelated code. Submit standalone refactors separately from feature or bug-fix PRs whenever mixing them clouds review or rollback.

## The Simplification Process

### Step 1: Understand Before Touching (Chesterton's Fence)

Never remove or rewrite a guard, lock, hook, or fallback without understanding why it exists:

- What is this code's responsibility and owning boundary?
- What calls it, what does it call, and which tests define its contract?
- Check `git log` / `git blame` for WordPress Core quirks, upgrade safety, or security invariants before changing it.

### Step 2: Identify Simplification Opportunities

Check [`../code-review/references/booster-code-smells.md`](../code-review/references/booster-code-smells.md) alongside these concrete signals:

**Structural complexity:**

| Pattern | Signal | Simplification |
|---|---|---|
| Deep nesting (3+ levels) | Indented `if` pyramids | Invert conditions into early returns / guard clauses |
| Long functions (50+ lines) | Multiple responsibilities | Extract cohesive private helpers or split along real ownership boundaries |
| Nested ternaries | Hard-to-parse inline branches | Replace with `match`, `if`/early return, or a small lookup map |
| Boolean parameter flags | `sync_package( true, false, true )` | Replace with named/explicit options or separate focused methods |
| Repeated conditionals | Same check duplicated across branches | Extract a well-named predicate helper |

**Naming and readability:**

| Pattern | Signal | Simplification |
|---|---|---|
| Generic names | `$data`, `$result`, `$item`, `$temp` | Rename to domain terms: `$package_record`, `$validation_errors` |
| Cryptic abbreviations | `$pkg`, `$cfg`, `$btn`, `$evt` | Use full words unless universal (`id`, `url`, `api`, `css`) |
| Misleading names | `get_*()` that mutates options or remote state | Separate read from write, or rename to reflect mutation |
| "What" comments | `// Increment counter.` above `++$count;` | Remove noise; keep short "why" comments for invariants and WP gotchas |

**Redundancy:**

| Pattern | Signal | Simplification |
|---|---|---|
| Duplicated logic | Same 5+ lines repeated across call sites | Reuse existing canonical helper or extract one shared helper |
| Dead code | Unreachable branches, unused imports, retired shims | Delete after confirming zero remaining callers |
| Unnecessary abstractions | Pass-through wrapper adding no invariant or clarity | Inline and call the underlying collaborator directly |
| Over-engineered patterns | Factory-for-a-factory, single-implementation strategy | Replace with direct construction or call |
| Redundant casts/assertions | Casting a value PHPStan Level 8 already proves | Remove redundant casts while keeping boundary validation intact |

### Step 3: Apply Changes Incrementally

Make one simplification at a time and re-run focused tests after each step. If tests fail, revert and reassess — a broken test usually means behavior changed.

**Rule of 500:** If a mechanical cleanup would touch more than ~500 lines, prefer deterministic tooling or split it into reviewable, bounded slices rather than hand-editing in one noisy diff.

### Step 4: Verify the Result

Compare before and after honestly:
- Is the simplified version faster for a maintainer to read?
- Did it reduce concept count or branches rather than just moving code around?
- Does it stay strictly within scope and pass `composer check` / `pnpm check` cleanly?

## Booster Stack Examples

### PHP 8.3+ / WordPress (`RANWordPressPlugin` + PHPStan Level 8)

Target the repository's `composer.json` PHP `8.3` floor (typed class constants, `#[\Override]`, `json_validate()`, and PHP 8 `match`/union types are available where they improve clarity).

```php
// SIMPLIFY: Nested ternary -> PHP 8 match expression
// Before
$tone = $is_failed ? 'error' : ( $is_pending ? 'warning' : ( $is_active ? 'success' : 'neutral' ) );

// After
$tone = match ( true ) {
	$is_failed  => 'error',
	$is_pending => 'warning',
	$is_active  => 'success',
	default     => 'neutral',
};
```

```php
// SIMPLIFY: Deep nesting -> early-return guard clauses (Yoda conditions preserved)
// Before
public function resolve_branch_label( ?array $record ): string {
	if ( null !== $record ) {
		if ( isset( $record['branch'] ) && is_string( $record['branch'] ) ) {
			$branch = trim( $record['branch'] );
			if ( '' !== $branch ) {
				return $branch;
			}
		}
	}

	return 'main';
}

// After
public function resolve_branch_label( ?array $record ): string {
	if ( null === $record || ! isset( $record['branch'] ) || ! is_string( $record['branch'] ) ) {
		return 'main';
	}

	$branch = trim( $record['branch'] );

	return '' !== $branch ? $branch : 'main';
}
```

### Vanilla JavaScript (Prettier-Compliant, Behavior-Preserving)

```js
// SIMPLIFY: Deeply nested toggle handler -> early-return guard clauses (behavior preserved)
// Before
function focusDisclosureTarget(event) {
	const target = event.target;
	if (target && target.tagName === 'DETAILS') {
		if (target.open) {
			const autofocus = target.querySelector?.('[data-ran-autofocus]');
			if (autofocus && typeof autofocus.focus === 'function') {
				autofocus.focus();
			}
		}
	}
}

// After
function focusDisclosureTarget(event) {
	const target = event.target;
	if (!target || target.tagName !== 'DETAILS' || !target.open) {
		return;
	}
	target.querySelector?.('[data-ran-autofocus]')?.focus?.();
}
```

## Common Rationalizations

| Rationalization | Reality |
|---|---|
| "It's working, no need to touch it" | Hard-to-read code slows every future fix and hides bugs. Clean up complexity in files you already own for the task. |
| "Fewer lines is always simpler" | A dense nested ternary is harder to read than a 5-line `match` or guard-clause sequence. Optimize for comprehension speed. |
| "I'll just quickly clean up this unrelated file too" | Unscoped cleanup creates noisy diffs, risks regressions, and breaks parallel-lane file disjointness. Stay in scope. |
| "The types make it self-documenting" | Types describe shape, not domain intent. Clear method names and brief invariant comments explain *why*. |
| "This abstraction might be useful later" | Speculative abstractions violate `AGENTS.md`. Delete unused indirection and add it only when a real second consumer exists. |
| "The original author must have had a reason" | Check `git blame` (Chesterton's Fence) — keep real platform/security guards, remove leftover complexity whose reason no longer holds. |
| "I'll refactor while adding this feature" | Keep structural refactors separate from behavioral changes whenever mixing them makes review or revert harder. |

## Red Flags

- Simplification that requires modifying existing behavioral tests to pass (behavior changed)
- "Simplified" code that is harder to trace or introduces more concepts than the original
- Removing nonce, capability, escaping, lock, or error-handling guards for brevity
- Introducing `Reflection*`, `extract()`, or reverse `RAN\Admin\*` imports while simplifying
- Refactoring untouched files outside the current task scope

## Verification

After completing a simplification pass:

- [ ] All existing tests pass without modification
- [ ] `composer check` passes (syntax, PHPCS/WPCS, PHPStan Level 8, unit/quality tests)
- [ ] `pnpm check` passes (UI checks, Prettier, ESLint, Stylelint, asset tests)
- [ ] No security, error-handling, or transaction guard was removed or weakened
- [ ] No dead code, unused imports, or unrelated diff noise remains
- [ ] Diff is small, cohesive, and clearly easier to read than before
