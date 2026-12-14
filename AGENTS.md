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

- PHP 8.1+, WordPress 6.9+, namespace `TetherPress\`, PSR-4 in `src/`. After adding a class, run `composer dump-autoload` (the Jetpack autoloader uses a class map); `bin/check` does it for you.
- WordPress coding standards, escape output, prepare SQL, `wp_slash` before `wp_insert_post` / `wp_update_post` / meta writes. Use narrow, rule-specific `phpcs:ignore` comments with a reason, never a blanket `WordPress.DB`.
- **`Journal::write()` is the only way to write.** Every ability that changes the site wraps its change in `Journal::write( $ability, function ( ChangeSet $cs ) { ... } )`. Inside: call `$cs->post_before( $id )`, `meta_before()`, `option_before()`, `term_before()` or `object_before()` right before changing an object, and `post_created()`, `term_created()` or `object_created()` right after creating one. Record related objects first (for example `_wp_old_slug` before the post). Return an array, or a `WP_Error` to roll everything back. Never write outside the callback, and never build your own change ids.
- New object kinds (menus, widgets, plugin data): register an adapter with `Journal::register_type()` instead of special-casing undo.
- Permission callbacks must have no side effects (mcp-adapter calls them more than once). Side effects belong on `wp_before_execute_ability` / `wp_after_execute_ability`. Denials are noted in memory by `Gate` and written by `Audit` once per request.
- New ability: register in `src/Abilities/`, set honest annotations (`readonly`, `destructive`, `idempotent`), object-level capability checks, `dry_run` for writes. The dry run must run the same validation as the real write and return the same diff. Return the saved values (read back after the write) and list anything WordPress changed under `adjusted`.
- Read settings through `Settings` getters (they hold the defaults).
- UI: draw screens in `design/tetherpress.lembar` first; code must match the latest version of each screen.
- Admin app: React in `src-ui/` (shadcn/ui on Radix, Tailwind scoped to `#tetherpress-root`, no preflight), built by `npm run build` into `build/` (gitignored, shipped in the zip). PHP side in `src/Admin/` (REST `tetherpress/v1/admin/*`, people only: agent requests are refused). After a UI change, run `bin/demo/seed.sh` and `node bin/screens.mjs` and compare `design/screens/` with `design/exports/v2/`.

## Branches

`development` is the default branch (staging). `main` is production. Release by merge commit from development to main; hotfix from main.

## Test

```sh
docker run --rm -v "$PWD":/app -w /app composer:2 install
npx @wordpress/env@10 start      # other ports: .wp-env.override.json {"port":8890,"testsPort":8891}
bin/check                        # php -l, phpcs (WPCS), phpstan level 6, phpunit in wp-env's tests environment
bin/smoke.sh                     # end-to-end over MCP and REST; respects TP_URL / the override port
```

PHPUnit tests live in `tests/` and run inside wp-env (`npx @wordpress/env@10 run tests-cli --env-cwd=wp-content/plugins/<folder> vendor/bin/phpunit`). Each test runs in the suite's transaction, so tests set the `tetherpress_journal_in_transaction` filter and the journal uses savepoints.
