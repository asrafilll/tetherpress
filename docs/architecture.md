# Architecture

## Request path

```
MCP client ──HTTP──▶ /wp-json/mcp/tetherpress  (mcp-adapter HttpTransport)
                        │
                        ├─ direct tool  tetherpress/*            ┐
                        └─ execute-ability → any public ability   ├─▶ WP_Ability::execute()
REST /wp-abilities/v1/…/run ─────────────────────────────────────┤      1. validate input
nested $ability->execute() ──────────────────────────────────────┘      2. permission_callback ◀── Gate (wrapped)
                                                                         3. wp_before_execute_ability ◀── Audit + rate count
                                                                         4. execute_callback ◀── Journal records before-state
                                                                         5. wp_after_execute_ability ◀── Audit done
```

## Gate (`src/Gate.php`)

- Hooks `wp_register_ability_args` at the latest priority and wraps every ability's `permission_callback`: the original check runs first, then TetherPress policy.
- Applies only to agent requests: application-password auth, the `/mcp/` route, or the `tetherpress_is_agent_request` filter. People using wp-admin are not affected.
- Policy: disabled abilities, allowed risk tiers (read / write / manage from annotations, overridable), per-user rate limit.
- No side effects, because mcp-adapter checks permission more than once per call.

## Journal (`src/Journal.php`)

- Table `{prefix}tetherpress_changes`: one row per object touched, grouped by `change_set` (the `change_id` returned to the agent).
- Records before-state for posts (selected fields), metadata (raw stored values) and options (raw value and autoload).
- `undo(change_id)` checks every object can be restored, then restores in reverse order. Created posts go to the trash, never deleted.
- Known limit: undo is not transactional; if a restore fails halfway, earlier restores stay applied and the set stays marked not undone.

## Audit and rate limit

- `{prefix}tetherpress_audit`: ability, tier, user, status (`started` → `done`), redacted and truncated input.
- `{prefix}tetherpress_rate`: one row per user per minute, incremented with an atomic upsert.

## Server (`src/Server.php`)

- Server id `tetherpress`, route `mcp/tetherpress`, created on `mcp_adapter_init`.
- Tools: the TetherPress core abilities plus mcp-adapter's discover / get-info / execute for everything else.
- The server description doubles as the MCP `instructions` sent at initialize.

## Roadmap

1. Admin screen (enable, tiers, disabled abilities, audit and change history with restore buttons). Designed first, then built.
2. More core abilities: media, terms, menus, options (with protected-option denylist and secret masking), blocks (server-side parse/serialize with diff).
3. OAuth 2.1 sign-in with scopes.
4. Approval queue: abilities an admin marks "needs approval" wait for a person in wp-admin.
5. Packs (detected, optional): Kadence Blocks, Slim SEO / Yoast / Rank Math, Polylang / WPML, Meta Box / ACF, Imagify. One documented pack interface with contract tests.
6. Visual QA on the agent side (Playwright + axe-core) with short-lived wp-admin login.
