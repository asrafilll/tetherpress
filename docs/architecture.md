# Architecture

## Request path

```
MCP client ──HTTP──▶ /wp-json/mcp/tetherpress  (mcp-adapter HttpTransport)
                        │
                        ├─ direct tool  tetherpress/*            ┐
                        └─ execute-ability → any public ability   ├─▶ WP_Ability::execute()
REST /wp-abilities/v1/…/run ─────────────────────────────────────┤      1. validate input
nested $ability->execute() ──────────────────────────────────────┘      2. permission_callback ◀── Gate (wrapped)
                                                                         3. wp_before_execute_ability ◀── Audit
                                                                         4. execute_callback ◀── Journal::write (transaction, before/after)
                                                                         5. wp_after_execute_ability ◀── Audit done (errors: see Audit)
```

## Gate (`src/Gate.php`)

- Hooks `wp_register_ability_args` at the latest priority and wraps every ability's `permission_callback`: the original check runs first, then TetherPress policy.
- Applies only to agent requests: application-password auth, the `/mcp/` route, `wp mcp-adapter serve` (STDIO), or the `tetherpress_is_agent_request` filter. People using wp-admin and plain WP-CLI commands are not affected.
- Policy is allow-all with off switches: the master switch (`tetherpress_enabled`) and the list of turned-off abilities. Risk tiers (read / write / manage, from annotations) are labels for the activity log and admin screen only; they never block.
- No side effects, because mcp-adapter checks permission more than once per call.

## Journal (`src/Journal.php`, `src/ChangeSet.php`, `src/JournalTypes.php`)

Every write goes through one call:

```php
$result = Journal::write( 'tetherpress/update-post', function ( ChangeSet $cs ) use ( $id, $data ) {
	$cs->meta_before( 'post', $id, '_wp_old_slug' ); // related objects first
	$cs->post_before( $id );                          // then the object itself
	$saved = wp_update_post( wp_slash( $data + array( 'ID' => $id ) ), true );
	return is_wp_error( $saved ) ? $saved : array( 'id' => $id );
} );
// array( 'id' => …, 'change_id' => '…' ) or WP_Error
```

- `write()` starts a transaction (a savepoint when nested, or when the `tetherpress_journal_in_transaction` filter says someone else owns the transaction), runs the callback, takes an **after** snapshot of every recorded object, inserts the rows and commits. If the callback returns a `WP_Error`, throws, records nothing, or any journal insert fails, it rolls back, deletes the set's rows (for tables without transactions) and returns a `WP_Error`. A `change_id` is only returned after the rows are counted back. Object caches of touched objects are cleared after commit and after rollback.
- Table `{prefix}tetherpress_changes`: one row per object, grouped by `change_set`. Columns: ability, user, client (AI app name), object type / id / key, label, `existed`, `before_value`, `after_value`, `created_at`, `undone_at`, `undone_by`, `redo_id`, `undo_of`. Values are stored as `b64:` + base64(serialize()), so meta and option bytes come back exactly (no lossy JSON); they are read back with `allowed_classes => false`. Objects recorded "just in case" that did not change are dropped at commit.
- Types are adapters (`current`, `restore`, `remove`, `label`, optional `normalize`, `can`, `flush`, `removed`, `related`). Built in: `post` (raw row: title, content, excerpt, status, slug, parent, menu order, dates, author, password, comment/ping status; `post_modified` is kept for "who changed it" but never restored), `meta:<type>` (every raw value of one key), `option` (raw value + autoload), `term` (term + taxonomy row + linked objects). Restores use the WordPress API first so hooks run, then write raw values directly when a filter changed them. Other code adds types with `Journal::register_type()`.
- Read API for the admin screens: `recent( $filters )` → `{items, total}` (filters: user_id, ability, client, object_type, object_id, date_from, date_to, search, status `active|undone`, page, per_page); `get( $change_id )` → the set with rows (`row`, `object_type`, `object_id`, `key`, `label`, `existed`, `before`, `after`, and per-field `fields` for posts); `conflicts( $change_id )` → objects whose current state differs from the stored after-state, with `changed_by` / `changed_at` when known (later TetherPress change, post revision, `post_modified` + `_edit_last`).
- `undo( $change_id, [ dry_run, force, only ] )`:
  1. Refuses unknown, already undone, and other users' sets (unless the user can `manage_options`), and objects the user cannot change.
  2. Refuses with `tetherpress_conflict` (data: the conflicts) when anything changed since, unless `force`, or `only` limits the undo to parts that did not change. `only` takes post field names (`title`, `post_content`) and row ids from `get()` (`post:12`, `meta:post:12:_thumbnail_id`).
  3. Claims the set atomically (`UPDATE … SET undone_at = … WHERE change_set = … AND undone_at IS NULL`); a second, concurrent undo is refused.
  4. Restores in reverse order inside `Journal::write( 'tetherpress/undo', … )`, so the undo is itself a change set. Then checks the postcondition (every object equals its before-state); on any failure it rolls back and releases the claim.
  5. Returns `redo_id`. Undoing that set is a redo; after a full redo the original change is active again and can be undone again.
- Created posts go to the trash, never deleted (also when the site turned trash off). Trashing an already trashed post counts as done, so a retried undo succeeds.
- Retention: a daily cron job (`tetherpress_prune_history`) deletes journal and activity rows older than `tetherpress_history_days` (default 90).
- Known limits: side effects outside the database (emails, remote calls by other plugins) are not rolled back; DDL run by another plugin inside a write commits the transaction early; on tables without transactions (MyISAM) a failed write deletes its journal rows but cannot undo half-applied core writes.

## Activity log (`src/Audit.php`)

- `{prefix}tetherpress_audit`: ability, tier label, user, client (AI app name), status, detail (error or denial reason), redacted input, time.
- Status `started` → `done`, `error` or `denied`. Executions are tracked by token: WordPress skips `wp_after_execute_ability` when an ability returns a `WP_Error`, so a wrapper around every execute callback marks those (and exceptions) as `error`; `mcp_adapter_tool_call_result`, `rest_post_dispatch` and a shutdown handler close anything left open (with `error_get_last()` after a fatal). Nested calls keep their own rows.
- Denials: `Gate` notes them in memory (permission callbacks stay side-effect free); `Audit` writes one `denied` row per ability per request.
- Client name: mcp-adapter's session `clientInfo.name`, filterable with `tetherpress_audit_client` (the OAuth sign-in hooks in here). The same name is stored on journal rows.
- Redaction masks keys whose parts are secret words (auth, authorization, token, password, pass, secret, api key, cookie, salt, private key, nonce, credentials…), so `author` is kept. Input is cut to 4,000 bytes on a UTF-8 boundary.
- Read API: `Audit::recent( $filters )` → `{items, total}` (user_id, ability, status, client, tier, hide_reads, date_from, date_to, search, page, per_page); `Audit::failures( $since_ts )` → errors and denials since then.

## Settings (`src/Settings.php`)

Plain options with defaults in `Settings::DEFAULTS`, read through getters: `tetherpress_enabled` ('1'), `tetherpress_disabled_abilities` ([]), `tetherpress_history_days` (90), `tetherpress_show_reads` ('0'), `tetherpress_connect_role` ('editor' or 'administrator'), `tetherpress_remove_data` ('0'), `tetherpress_dev_log` ('0'), `tetherpress_weekly_email` ('0'), `tetherpress_packs_disabled` ([]). Deleting the plugin keeps tables and options unless `tetherpress_remove_data` is '1'.

## Server (`src/Server.php`)

- Server id `tetherpress`, route `mcp/tetherpress`, created on `mcp_adapter_init`.
- Tools: the TetherPress core abilities plus mcp-adapter's discover / get-info / execute for everything else.
- The server description doubles as the MCP `instructions` sent at initialize.

## Roadmap

1. Admin screens, designed in `design/tetherpress.lembar` (latest version of each row): Home (needs you + latest 10), Connect an AI, sign-in page, Activity, change detail, Abilities, Connected apps, Settings, Health check.
2. OAuth 2.1 sign-in (discovery, dynamic client registration, PKCE) with a one-click "Add to Claude" link, so users never handle passwords or config files.
3. More core abilities: media, terms, menus, options (with protected-option denylist and secret masking), blocks (server-side parse/serialize with diff).
4. Packs (detected, optional): Kadence Blocks, Slim SEO / Yoast / Rank Math, Polylang / WPML, Meta Box / ACF, Imagify. One documented pack interface with contract tests.
5. Visual QA on the agent side (Playwright + axe-core) with short-lived wp-admin login.
