## What this changes

<!-- One or two sentences. Link the issue if there is one: Fixes #123 -->

## How I tested it

<!-- Commands you ran and what you checked by hand. -->

- [ ] `bin/smoke.sh` passes
- [ ] `bin/check` passes (if it exists)

## Checklist

- [ ] The pull request targets `development`, not `main`.
- [ ] Works on bare WordPress 6.9+ with no other plugins (support for a specific plugin goes in a pack).
- [ ] New or changed writes record their before-state in the Journal, return a `change_id` and support `dry_run`.
- [ ] Permission callbacks have no side effects.
- [ ] Results are honest: nothing reports success for work that did not happen.
- [ ] New screens match the latest version in `design/tetherpress.lembar`.
- [ ] User-facing text is plain language and translatable (`tetherpress` text domain).
- [ ] No code, prompts or text copied from other MCP plugins (clean-room rule).
- [ ] `CHANGELOG.md` has a line under Unreleased, if users will notice the change.
