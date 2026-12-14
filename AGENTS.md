# TetherPress – rules for agents working on this repo

TetherPress is a GPL open-source MCP server plugin for WordPress, for every WordPress user.

## Principles (owner decisions, 2026-12-14)

- **Agnostic.** Works with any MCP client and any model, on bare WordPress 6.9+ and on shared hosting. Nothing in core may assume a builder, SEO plugin, multilingual plugin or host. Support for specific plugins goes into optional packs that turn on only when their plugin is detected.
- **Allow all, make it reversible.** Users are not technical, so nothing asks them to configure permissions. Every ability is on by default; admins can pause everything or turn off single abilities. No tiers, approval prompts, rate limits or site-copy locks (owner decision 2026-12-14). What makes it safe is undo: every write records its before-state in `Journal`, returns a `change_id` and supports `dry_run`.
- **One gate.** Every agent call goes through `Gate`, which wraps every ability's permission callback, so the off switches apply on every path (HTTP MCP, STDIO MCP, REST, nested calls).
- **Honest results.** Never return success for work that did not happen. Unimplemented paths return a `not_implemented` error.
- **Short tool descriptions.** Plain language, no walls of "MUST". Small default tool list; the rest through discovery.
- **No lock-in.** No licence checks, accounts, upsells or phone-home.

## Clean-room rule

Do not copy code, prompts or playbook text from other MCP plugins (including commercial ones). Implement from WordPress and plugin documentation and our own design.

## Code

- PHP 8.1+, WordPress 6.9+, namespace `TetherPress\`, PSR-4 in `src/`.
- WordPress coding standards, escape output, prepare SQL, `wp_slash` before `wp_insert_post` / `wp_update_post` / meta writes.
- Permission callbacks must have no side effects (mcp-adapter calls them more than once). Side effects belong on `wp_before_execute_ability` / `wp_after_execute_ability`.
- New ability: register in `src/Abilities/`, set honest annotations (`readonly`, `destructive`, `idempotent`), object-level capability checks, `dry_run` for writes. Journal the before-state before changing an existing object; for a created object, journal right after insert.
- UI: draw screens in `design/tetherpress.lembar` first; code must match the latest version of each screen.

## Branches

`development` is the default branch (staging). `main` is production. Release by merge commit from development to main; hotfix from main.

## Test

```sh
docker run --rm -v "$PWD":/app -w /app composer:2 install
npx @wordpress/env@10 start
bin/smoke.sh
```
