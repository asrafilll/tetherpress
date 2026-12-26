# Architecture

## Request path

```
MCP client ──HTTP──▶ /wp-json/mcp/cordwp  (mcp-adapter HttpTransport)
                        │
                        ├─ direct tool  cordwp/*            ┐
                        └─ execute-ability → any public ability   ├─▶ WP_Ability::execute()
REST /wp-abilities/v1/…/run ─────────────────────────────────────┤      1. validate input
nested $ability->execute() ──────────────────────────────────────┘      2. permission_callback ◀── Gate (wrapped)
                                                                         3. wp_before_execute_ability ◀── Audit
                                                                         4. execute_callback ◀── Journal::write (transaction, before/after)
                                                                         5. wp_after_execute_ability ◀── Audit done (errors: see Audit)
```

## Gate (`src/Gate.php`)

- Hooks `wp_register_ability_args` at the latest priority and wraps every ability's `permission_callback`: the original check runs first, then CordWP policy.
- Applies only to agent requests: application-password auth, the `/mcp/` route, `wp mcp-adapter serve` (STDIO), or the `cordwp_is_agent_request` filter. People using wp-admin and plain WP-CLI commands are not affected.
- Policy is allow-all with off switches: the master switch (`cordwp_enabled`) and the list of turned-off abilities. Risk tiers (read / write / manage, from annotations) are labels for the activity log and admin screen only; they never block.
- No side effects, because mcp-adapter checks permission more than once per call.

## Journal (`src/Journal.php`, `src/ChangeSet.php`, `src/JournalTypes.php`)

Every write goes through one call:

```php
$result = Journal::write( 'cordwp/update-post', function ( ChangeSet $cs ) use ( $id, $data ) {
	$cs->meta_before( 'post', $id, '_wp_old_slug' ); // related objects first
	$cs->post_before( $id );                          // then the object itself
	$saved = wp_update_post( wp_slash( $data + array( 'ID' => $id ) ), true );
	return is_wp_error( $saved ) ? $saved : array( 'id' => $id );
} );
// array( 'id' => …, 'change_id' => '…' ) or WP_Error
```

- `write()` starts a transaction (a savepoint when nested, or when the `cordwp_journal_in_transaction` filter says someone else owns the transaction), runs the callback, takes an **after** snapshot of every recorded object, inserts the rows and commits. If the callback returns a `WP_Error`, throws, records nothing, or any journal insert fails, it rolls back, deletes the set's rows (for tables without transactions) and returns a `WP_Error`. A `change_id` is only returned after the rows are counted back. Object caches of touched objects are cleared after commit and after rollback.
- Table `{prefix}cordwp_changes`: one row per object, grouped by `change_set`. Columns: ability, user, client (AI app name), object type / id / key, label, `existed`, `before_value`, `after_value`, `created_at`, `undone_at`, `undone_by`, `redo_id`, `undo_of`. Values are stored as `b64:` + base64(serialize()), so meta and option bytes come back exactly (no lossy JSON); they are read back with `allowed_classes => false`. Objects recorded "just in case" that did not change are dropped at commit.
- Types are adapters (`current`, `restore`, `remove`, `label`, optional `normalize`, `can`, `flush`, `removed`, `related`). `CoreTypes` adds `post_terms`, `comment`, `plugin` and `theme` (see Abilities). Built in: `post` (raw row: title, content, excerpt, status, slug, parent, menu order, dates, author, password, comment/ping status; `post_modified` is kept for "who changed it" but never restored), `meta:<type>` (every raw value of one key), `option` (raw value + autoload), `term` (term + taxonomy row + linked objects). Restores use the WordPress API first so hooks run, then write raw values directly when a filter changed them. Other code adds types with `Journal::register_type()`.
- Read API for the admin screens: `recent( $filters )` → `{items, total}` (filters: user_id, ability, client, object_type, object_id, date_from, date_to, search, status `active|undone`, page, per_page); `get( $change_id )` → the set with rows (`row`, `object_type`, `object_id`, `key`, `label`, `existed`, `before`, `after`, and per-field `fields` for posts); `conflicts( $change_id )` → objects whose current state differs from the stored after-state, with `changed_by` / `changed_at` when known (later CordWP change, post revision, `post_modified` + `_edit_last`).
- `undo( $change_id, [ dry_run, force, only ] )`:
  1. Refuses unknown, already undone, and other users' sets (unless the user can `manage_options`), and objects the user cannot change. Undo never lets anyone do what they could not do directly: each adapter's `can( $key, $action, $state, $fields )` sees the state it would restore. Putting a post back to `publish`, `future` or `private` needs the type's `publish_posts` (core REST does the same), handing it back to another author needs `edit_others_posts`, registered custom fields need `edit_post_meta`, a comment is never moved back to a post the user cannot edit, and a WooCommerce product needs `publish_products` to go live again. The refusal names the reason; a partial undo with `only` that leaves the status alone still works.
  2. Refuses with `cordwp_conflict` (data: the conflicts) when anything changed since, unless `force`, or `only` limits the undo to parts that did not change. `only` takes post field names (`title`, `post_content`) and row ids from `get()` (`post:12`, `meta:post:12:_thumbnail_id`).
  3. Claims the set atomically (`UPDATE … SET undone_at = … WHERE change_set = … AND undone_at IS NULL`); a second, concurrent undo is refused.
  4. Restores in reverse order inside `Journal::write( 'cordwp/undo', … )`, so the undo is itself a change set. Then checks the postcondition (every object equals its before-state); on any failure it rolls back and releases the claim.
  5. Returns `redo_id`. Undoing that set is a redo; after a full redo the original change is active again and can be undone again.
- Created posts go to the trash, never deleted (also when the site turned trash off). Trashing an already trashed post counts as done, so a retried undo succeeds.
- Retention: a daily cron job (`cordwp_prune_history`) deletes journal and activity rows older than `cordwp_history_days` (default 90).
- Known limits: side effects outside the database (emails, remote calls by other plugins, files a plugin writes on activation, uploaded files of a trashed attachment) are not rolled back; DDL run by another plugin inside a write (for example a plugin creating its tables on activation) commits the transaction early; on tables without transactions (MyISAM) a failed write deletes its journal rows but cannot undo half-applied core writes.

## Activity log (`src/Audit.php`)

- `{prefix}cordwp_audit`: ability, tier label, user, client (AI app name), status, detail (error or denial reason), redacted input, time.
- Status `started` → `done`, `error` or `denied`. Executions are tracked by token: WordPress skips `wp_after_execute_ability` when an ability returns a `WP_Error`, so a wrapper around every execute callback marks those (and exceptions) as `error`; `mcp_adapter_tool_call_result`, `rest_post_dispatch` and a shutdown handler close anything left open (with `error_get_last()` after a fatal). Nested calls keep their own rows.
- Denials: `Gate` notes them in memory (permission callbacks stay side-effect free); `Audit` writes one `denied` row per ability per request.
- Client name: mcp-adapter's session `clientInfo.name`, filterable with `cordwp_audit_client` (the OAuth sign-in hooks in here). The same name is stored on journal rows.
- `Audit::scrub()` masks secrets in free text (bearer and basic credentials, CordWP tokens, application passwords); error details are scrubbed before they are stored.
- Redaction masks keys whose parts are secret words (auth, authorization, token, password, pass, secret, api key, cookie, salt, private key, nonce, credentials…), so `author` is kept. Input is cut to 4,000 bytes on a UTF-8 boundary.
- Read API: `Audit::recent( $filters )` → `{items, total}` (user_id, ability, status, client, tier, hide_reads, date_from, date_to, search, page, per_page); `Audit::failures( $since_ts )` → errors and denials since then.

## Settings (`src/Settings.php`)

Plain options with defaults in `Settings::DEFAULTS`, read through getters: `cordwp_enabled` ('1'), `cordwp_disabled_abilities` ([]), `cordwp_history_days` (90), `cordwp_show_reads` ('0'), `cordwp_connect_role` ('editor' or 'administrator'), `cordwp_remove_data` ('0'), `cordwp_dev_log` ('0'), `cordwp_weekly_email` ('0'), `cordwp_packs_disabled` ([]). Deleting the plugin keeps tables and options unless `cordwp_remove_data` is '1'.

- **Weekly email** (`src/WeeklyEmail.php`): while `cordwp_weekly_email` is '1', a `weekly` cron event `cordwp_weekly_email` runs on Monday at 9:00 site time. It is scheduled and removed when the option is added, updated or deleted, on `init` when out of step, on activation, and removed on deactivation and uninstall. Each user with `manage_options` (filter `cordwp_weekly_email_recipients`) gets an HTML email with a plain-text `AltBody`: change sets per app in the past 7 days (undo sets left out, app names merged through `Apps::identity()`), failed calls (`Audit::failures()`, at most 5 by name), Home's "Needs you" for that person without the failed-call cards, and a link to Home. Weeks without changes or failures send nothing. Free text goes through `Audit::scrub()`.
- **Developer log** (`cordwp_dev_log`): `Audit` writes one `error_log()` line per failed or refused agent call: `[CordWP] failed|refused <ability> | user <id> (<login>) | app <name> | <reason> | input <redacted JSON>`. With `WP_DEBUG_LOG` it lands in `wp-content/debug.log`.

## Abilities (`src/Abilities/`)

One class per group, registered by `Registry::abilities()`: `Site`, `Posts`, `Changes`, `Media`, `Terms`, `Menus`, `Options`, `Comments`, `Users`, `Blocks`, `Plugins`, `Themes`. `Plugins` and `Themes` only list what is installed. `Registry::add()` takes an optional output schema; WordPress validates every result against it, so the schemas stay honest (`Shape` holds the shared fragments, and output objects refuse unknown keys). Every write runs its validation first, returns the same diff on `dry_run`, then writes inside `Journal::write()` and returns the values read back after the write.

**No remote administration.** No ability installs, activates, deactivates, updates or deletes plugins or themes, switches the theme, creates, edits or signs in users, or changes security settings. `activate-plugin`, `deactivate-plugin` and `switch-theme` existed up to 1.0.x and were removed in 1.1.0 (WordPress.org review). A test (`PluginsThemesTest::test_no_remote_administration_abilities`) fails if a `cordwp/` ability that touches plugins, themes or users is not a read-only list or get.

### Direct tools (`Registry::CORE`)

Ten abilities are direct MCP tools, so small models can act without a discovery round trip: `site-info`, `list-posts`, `get-post`, `create-post`, `update-post`, `get-blocks`, `update-block`, `upload-media`, `list-changes`, `undo`. Together with the three mcp-adapter tools that is 13 tools.

Rule for joining the list: the ability is needed in most content sessions, and nothing else on the list can do its job. Block editing (read the tree, change one block) and putting an image in the media library meet it. Everything else is reachable through `mcp-adapter-discover-abilities` / `get-ability-info` / `execute-ability`: terms, menus, settings, comments, users and the plugin and theme lists are occasional tasks, and listing them all would double the tool list every client loads at start. `delete-post`, `list-media` and the other reads stay behind discovery for the same reason. The server instructions name the groups so the model knows to discover them.

### Journal types for the new objects (`src/CoreTypes.php`)

Registered with `Journal::register_type()` at boot, like a third-party type:

- `post_terms` (`post_id:taxonomy` → sorted term ids). The built-in `term` type leaves links out of its comparison, so assignments get their own type.
- `comment` (raw row: content, author fields, status, parent, dates, user). Restore uses `wp_update_comment()`, then writes back what filters changed and recounts the post. Remove (undo of a reply) moves to the trash and never deletes, also when the site turned trash off. Related rows: the trash meta.

Media and menu items are posts, so they use the built-in `post` and `meta:post` types. Trash goes through `JournalTypes::post_remove()`, which never deletes for good.

### Undo details per group

- `delete-post` records every comment of the post first: trashing a post marks its comments `post-trashed`, and undoing only the post would leave them hidden.
- `delete-term` records each linked post's terms and each child term first: WordPress gives posts left without a category the default one and moves child terms up a level, and undo must reverse both.
- Menu changes record every item whose position or parent moves (`add-menu-item` at a position shifts the items after it; `delete-menu-item` moves sub-items up a level).
- `update-options` with a permalink setting calls `WP_Rewrite::set_permalink_structure()` (or the category/tag base setter), flushes rules and records `rewrite_rules` first, so undo puts back the old rules with the old structure.
- `upload-media` downloads with `download_url()` (which uses `wp_safe_remote_get()`, so private addresses are refused) before the write, sideloads inside it, and deletes the copied files if the write rolls back.

### Blocks

`get-blocks` and `update-block` use WordPress 6.9's `WP_Block_Processor` to find the byte offsets of every delimiter. Each block gets a path (indexes among its siblings, top-level whitespace skipped; non-whitespace top-level HTML is a `core/freeform` block) and a `block_id`: the first 12 hex characters of md5(path + the block's exact bytes), so an id from an earlier read is refused once that block or its position changed. An edit replaces only bytes of the target block: the opening delimiter for `attrs` (re-encoded with `serialize_block_attributes()`), the span between the delimiters for `inner_html` (only for blocks without inner blocks), or the whole block for `markup` (`""` deletes it; markup with an unclosed block is refused). The rest of `post_content` stays byte-identical; nothing is re-serialized from a parsed tree. If a save filter (kses for users without `unfiltered_html`) changes the content anyway, the result lists it under `adjusted`. Synced patterns (`wp_block`) and block-theme navigation (`wp_navigation`) can be edited this way too.

### Site settings

`get-options` / `update-options` work on an allowlist of content-presentation settings (`Options::defaults()`: title, tagline, time zone, date and time format, week start, language, reading, homepage, permalinks, discussion, media sizes, site icon, default category), each with a type and limits. Search engine visibility (`blog_public`) left the list in 1.1.0. Permalink changes flush rewrite rules softly (`flush_rewrite_rules( false )`, never writing `.htaccess`) and undo restores the old rules. The list is filterable with `cordwp_allowed_options` (name => spec, or plain names handled as text). A denylist is applied after the filter and cannot be lifted: `siteurl`, `home`, `admin_email`, `users_can_register`, `default_role`, `blog_public`, `ping_sites`, notification settings, plugin and theme options, automatic update settings, cron, upload paths, mail server settings, user roles, transients, `cordwp_*`, any name with an `email`, `mail`, `url`, `uri`, `domain`, `host` or `path` part, and any name that looks like a key, secret, token, salt, password or nonce. Values go through the type check, then WordPress's own `sanitize_option()`.

### Who sees what in lists

Reads follow the same rules as wp-admin and the REST API (`src/Abilities/Visibility.php`). `get-post`, `get-blocks`, `get-media` and every pack read that takes a post id need `edit_post` on that post. `list-posts` and the WooCommerce product list add a status condition on top of `perm => readable` (which only limits private posts): drafts, pending and scheduled posts of other people are listed only for roles with the type's `edit_others_posts`, private ones only with `read_private_posts`; own posts always show, and every item is checked with `read_post`. `list-media` leaves out files attached to a post the user may not read, `list-comments` leaves out comments the user may not edit, Polylang translations the user may not read show only their id, and `list-changes` (and the Activity screen for non-administrators) hides change sets that touch posts the user can no longer edit.

### Users

Read only. Callers with `list_users` see username, email, roles and sign-up date. Others see only people with published posts and public fields (like the REST API), plus their own email. Password hashes, activation keys, sessions and application passwords are never returned.

## Packs (`src/Packs/`)

A pack is a set of abilities for one third-party plugin. It loads only when that plugin is active.

- **Interface** (`Pack`): `id()` (lowercase letters, digits and dashes), `label()`, `description()`, `detect(): bool` (cheap, no side effects), `register(): void` (registers the abilities), `abilities(): string[]` (names, also when inactive, for the admin screen). Built-in packs extend `BasePack`, which declares abilities once in `definitions()` so `abilities()` and `register()` cannot drift apart.
- **Loader** (`Packs`): `Packs::register()` runs at boot. On `wp_abilities_api_categories_init` and `wp_abilities_api_init` it registers a category and the abilities of every pack whose status is `active`. `Packs::all()` returns every pack with `status` (`active`, `not_installed`, `off`), `detected`, `enabled`, `category` and `abilities`; `site-info` lists the active ones. A pack that throws in `detect()` counts as not installed; one that throws in `register()` is skipped. Bad entries from the filter (not a `Pack`, invalid or duplicate id) are dropped and reported by `Packs::errors()`.
- **Off switch:** `Settings::packs_disabled()` (`cordwp_packs_disabled`). A turned-off pack registers nothing, so its abilities are gone from discovery, execute and REST. Single abilities are still turned off by the Gate as usual.
- **Admin screens:** Settings › Plugin support reads `Packs::all()` through `Admin\SiteSettings::packs()` (`plugin_active` = detected, `enabled` = status active, plus `status` and `abilities`); its switch saves `cordwp_packs_disabled`. The Abilities screen groups pack abilities by their category and shows the plugin's name and description (`group.pack` holds the pack id); the activity log names the plugin the same way. `bin/demo/cordwp-demo.php` shows some real packs as found for screenshots, without registering their abilities.
- **Category: one per pack**, `cordwp-pack-<id>`, labelled "<Plugin> (CordWP pack)". We chose this over one shared `cordwp-packs` category because clients and the Abilities screen group by category, and "Yoast SEO" tells a person more than "Packs". Third-party packs get theirs for free from `Packs::ability()`.
- **Names:** built-in abilities are `cordwp/<pack>-<verb>-<noun>`. Third-party packs should use their own namespace.
- **Clean room and version drift:** packs use only each plugin's public functions, classes, documented meta keys and options, and check `function_exists` / `class_exists` / `method_exists` first. When something is missing the ability returns `cordwp_pack_unavailable` (501) instead of a fatal error.
- **Writes** go through `Journal::write()` like every other ability. Meta-based packs (Yoast, Rank Math, Slim SEO) share `MetaFields`: one spec per input field (meta keys, `read`, `write`), so the diff, the dry run and the write come from one code path, and the result reads values back and lists anything the plugin changed under `adjusted`. ACF records the field's meta row and its `_name` reference row. Kadence records the post. Polylang and WooCommerce add journal types (`Types::register()`, registered on every request so history stays readable after a plugin is switched off; their `can` refuses undo while the plugin is inactive):
  - `cordwp-pll-language` (post id → language slug) and `cordwp-pll-group` (post id → its translation group). Restores use `pll_set_post_language()` and `pll_save_post_translations()`.
  - `cordwp-wc-product` (the fields the pack edits, read with `wc_get_product()` in `edit` context; restored through the product setters and `save()`), `cordwp-wc-order-status` (restored with `set_status()` + `save()`), `cordwp-wc-order-note` (created notes; undo deletes them). A status change also journals the notes WooCommerce adds, so undo removes them. Emails WooCommerce sends cannot be taken back.
- **Kadence block paths** (`BlockPath`): delimiters are found with core's `WP_Block_Parser::next_token()`, which gives byte offsets. Paths follow the same rule as core `get-blocks` (indexes among siblings, top-level whitespace skipped, non-blank top-level HTML counts as one freeform block), and a test checks the two agree. An update replaces only the block's opening comment. The helper is separate from `Abilities\Blocks` (whose tree code is private); merging the two is a follow-up.

A minimal third-party pack:

```php
add_filter( 'cordwp_packs', function ( array $packs ) {
	$packs['my-forms'] = new class() implements \CordWP\Packs\Pack {
		public function id(): string { return 'my-forms'; }
		public function label(): string { return 'My Forms'; }
		public function description(): string { return 'List form entries.'; }
		public function detect(): bool { return function_exists( 'my_forms_get_entries' ); }
		public function abilities(): array { return array( 'my-forms/list-entries' ); }
		public function register(): void {
			\CordWP\Packs\Packs::ability( $this, 'my-forms/list-entries', array(
				'label'               => 'List form entries',
				'description'         => 'Latest entries of one form.',
				'input_schema'        => array( 'type' => 'object', 'properties' => array( 'form' => array( 'type' => 'integer' ) ), 'required' => array( 'form' ) ),
				'execute_callback'    => fn( $input ) => array( 'entries' => my_forms_get_entries( (int) $input['form'] ) ),
				'permission_callback' => fn() => current_user_can( 'edit_posts' ), // No side effects.
				'annotations'         => array( 'readonly' => true ),
			) );
		}
	};
	return $packs;
} );
```

Writes in a third-party pack must use `Journal::write()` and record before-states (`meta_before()`, `option_before()`, or a type registered with `Journal::register_type()`).

**Tests.** `.wp-env.json` installs the supported plugins in the tests environment only (Yoast SEO 28.7 and WooCommerce 11.0.2 are pinned: later versions need WordPress 7.0). `tests/bootstrap.php` loads them and installs WooCommerce's tables. `bin/check` runs PHPUnit twice: with the plugins, and with `CORDWP_TESTS_NO_PACK_PLUGINS=1` to check that every pack reports `not_installed`, registers nothing and refuses undo politely. `bin/smoke.sh` installs the same plugins in the dev site, runs `bin/packs-smoke.mjs` over MCP (packs whose plugin is missing print SKIP), checks the pack off switch, then uninstalls them (`TP_SKIP_PACKS=1` skips this).

## Server (`src/Server.php`)

- Server id `cordwp`, route `mcp/cordwp`, created on `mcp_adapter_init`.
- Tools: the CordWP core abilities (`Registry::CORE`) plus mcp-adapter's discover / get-info / execute for everything else.
- The server description doubles as the MCP `instructions` sent at initialize.

### Bundled code: only mcp-adapter

The release zip ships CordWP's own code, Composer's autoloader files, the Jetpack Autoloader (`automattic/jetpack-autoloader`) and one library: `wordpress/mcp-adapter`. Pack classes are named `<Plugin>Pack` (`AcfPack`, `YoastPack`, …) so no file looks like a copy of the plugin it talks to; packs call those plugins' public APIs and bundle none of their code.

mcp-adapter is loaded the way its project documents for plugins that bundle it: through the Jetpack Autoloader, which loads one copy of `wordpress/mcp-adapter` for the whole site, the newest version shipped by any plugin that uses it (the canonical MCP Adapter plugin uses it too). Two copies therefore never collide. A copy that another plugin loaded without the Jetpack Autoloader wins, because PHP cannot load a class twice; `Plugin::mcp_adapter_ok()` then checks that `WP\MCP\Core\McpAdapter` exists and is at least `Plugin::MCP_ADAPTER_MIN` (0.7.0) before the MCP server starts, and otherwise shows one notice on the Plugins screen. We considered prefixing it with Strauss into `CordWP\Vendor\`, but that only renames PHP classes: mcp-adapter also registers global names (the `mcp_adapter_init` hook, the `mcp-adapter/*` abilities, the `WP_MCP_*` constants, the `wp mcp-adapter` command), so a scoped copy next to the canonical plugin would register those twice and cause the collision it is meant to prevent.

## OAuth sign-in (`src/OAuth/`)

Lets any MCP client connect with "paste the link, press Allow". Built from the MCP authorization spec (2025-06-18) and RFCs 9728, 8414, 7591, 7636, 8707, 7009, plus Client ID Metadata Documents.

```
client ──POST /mcp/cordwp──▶ 401  WWW-Authenticate: Bearer resource_metadata="<REST PRM URL>"
       ──GET  protected resource metadata ──▶ { resource: MCP URL, authorization_servers: [issuer] }
       ──GET  {issuer}/.well-known/openid-configuration (or RFC 8414 well-known) ──▶ AS metadata
       ──POST /oauth/register (public client) ──▶ client_id         (or client_id = https URL of a metadata document)
browser──GET  /oauth/authorize ──▶ wp-login if needed ──▶ consent page ──POST Allow (nonce)──▶ redirect_uri?code&state&iss
client ──POST /oauth/token (code + PKCE verifier + resource) ──▶ access 1 h + refresh 90 d
       ──POST /mcp/cordwp  Authorization: Bearer … ──▶ runs as the user who pressed Allow
```

- **Routes** live under `cordwp/v1/oauth/`: `protected-resource`, `authorization-server`, `.well-known/openid-configuration`, `.well-known/oauth-authorization-server`, `register`, `authorize`, `token`, `revoke`. REST works on hosts where `/.well-known/` does not, and with plain permalinks (`?rest_route=`).
- **Well-known paths** (`oauth-protected-resource` with and without the resource path, `oauth-authorization-server`, `openid-configuration`) are answered on `init` priority 1, before canonical redirects and 404 handling (`Discovery::intercept_well_known`). Paths with another plugin's resource suffix are left alone.
- **Issuer:** the REST base (`…/wp-json/cordwp/v1/oauth`) with pretty permalinks; the site root with plain permalinks (RFC 8414 forbids a query in the issuer).
- **Audience:** tokens are bound to the MCP endpoint URL (`Discovery::mcp_url()`). `resource` values are compared after normalising scheme, trailing slash and permalink form.
- **Clients** (`Clients`): dynamic registration accepts public clients only (`token_endpoint_auth_method: none`); redirect URIs must be https, loopback http (any port at use time, RFC 8252) or an app scheme, never with a fragment. 20 registrations per IP per hour, at most 200 never-approved clients, and never-approved clients are deleted after 24 h (daily cron `cordwp_oauth_cleanup`). An https `client_id` is fetched as a metadata document with `wp_safe_remote_get` (no redirects, 10 s, 64 KB), only after every resolved IP is public, cached 1 h, and it must name itself as `client_id`.
- **Consent page** (`Authorize`, `ConsentPage`): the client and redirect URI are verified before anything else; until then every problem is shown on the page and never redirected. Then: signed in (logged_in cookie, else wp-login and back) → AI access on (else Paused) → role allowed by `cordwp_connect_role` (`editor` = `edit_others_posts`, `administrator` = `manage_options`, filter `cordwp_can_connect`; else No rights) → Allow / Cancel with a nonce bound to the client and redirect URI. App-scheme redirects get a "connected, you can close this tab" page. The page has no external assets or scripts; its CSS is a registered style handle (`cordwp-consent`) with `wp_add_inline_style()`, printed in the head with `wp_print_styles()`. It sends `X-Frame-Options: DENY` and a strict CSP.
- **Tokens** (`Tokens`): opaque, only sha256 hashes stored in `{prefix}cordwp_oauth_tokens`. Codes: table `{prefix}cordwp_oauth_codes` (hash only), 60 s, bound to client, redirect URI, PKCE challenge (S256 only), resource and user. Single use is decided by the database, never by transients an object cache could race: the exchange claims the row with one `UPDATE … SET used = 1 WHERE code_hash = … AND used = 0 AND expires >= now` and goes on only when exactly one row changed. A code presented again is marked `used = 2` and revokes the grant it issued (RFC 6749 §4.1.2); the winning exchange re-reads the mark after inserting its tokens, so a replay that arrives mid-issue revokes those too. Expired codes are deleted a day later by the cleanup job. Refresh rotates: the old row is marked rotated, and presenting a rotated refresh token revokes the whole grant. Revoking a refresh token ends the grant; revoking an access token ends that token.
- **Authentication** (`Auth`): `determine_current_user` (priority 30, after cookies and application passwords) reads `Authorization: Bearer` (also `REDIRECT_HTTP_AUTHORIZATION` and `getallheaders()`) only for `/mcp/…` and `/wp-abilities/…`, in both URL forms. Invalid tokens get 401 with `error="invalid_token"`. OAuth requests count as agent requests for the Gate (`cordwp_is_agent_request`), and `cordwp_audit_client` returns the app name for the activity log.
- **CORS:** OAuth routes (except the consent page), metadata and MCP answer `Access-Control-Allow-Origin: *` without credentials, allow `Authorization, Content-Type, Mcp-Session-Id, Mcp-Protocol-Version` and expose `WWW-Authenticate, Mcp-Session-Id`.
- **Connections** (`Connections`): `all()` lists live OAuth grants and application passwords named `CordWP: …`; `create_key()` and `revoke()` back the Connected apps screen.

## Connect links (`src/Connect/Links.php`)

`Links::all( $mcp_url, $site_name )` returns, per client (claude, chatgpt, cursor, vscode, codex, gemini, claude-code, other): name, one-click URL only where the app documents a handler (Claude custom connector link, Cursor deeplink, VS Code `vscode:mcp/install`), a manual config, an app-key fallback config (`@automattic/mcp-wordpress-remote@0.5`), short steps, and `reachable` (false for cloud apps when the site is on localhost, `.local`, `.test` or a private IP). Filter: `cordwp_connect_links`.

## wp-admin footprint (`src/Admin/Admin.php`, `src/Plugin.php`)

CordWP keeps to its own screens (Guideline 11). No dashboard widgets, upsells or banners. The "AI access on / paused" indicator shows in the admin bar only in wp-admin and only for users with `manage_options`; its CSS is an inline style on the registered `cordwp-admin-bar` handle, enqueued on `admin_enqueue_scripts`. Setup notices: "needs WordPress 6.9" and "missing vendor folder" appear only on the Plugins screen for users who can activate plugins; "missing admin files" appears only on CordWP's own screens. `AdminScopeTest` checks all of this.

## Health check (`src/Health/Checks.php`)

`Checks::run( $fresh )` (cached 10 min) checks: REST API loopback, whether the `Authorization` header reaches PHP (loopback to `cordwp/v1/health/auth-echo`, which only reports true/false), application passwords (and which plugin turns them off, found by reflecting on the filter callbacks), OAuth metadata at REST and `/.well-known/`, public reachability, permalinks, PHP/WordPress versions and CordWP tables. A failed loopback is reported as "not checked", not as a failure. The same results appear in Tools › Site Health.

`Checks::fix( 'authorization_header' )` writes a `# BEGIN CordWP` block at the top of `.htaccess` (Apache only) with `SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1` inside `<IfModule mod_setenvif.c>`; it never writes `CGIPassAuth`. `Checks::unfix()` removes it, and so does plugin deactivation. `fix( 'tables' )` recreates missing tables.

## Public names (hooks, stored data, routes)

Every name CordWP puts into WordPress starts with `cordwp` (renamed from `tetherpress` / `tp_` in 1.1.0; there is no migration, see CHANGELOG).

**Filters**

| Filter | What it changes |
|---|---|
| `cordwp_packs` | The list of packs (add your own `CordWP\Packs\Pack`). |
| `cordwp_allowed_options` | Settings `get-options` / `update-options` may touch (the denylist still applies). |
| `cordwp_post_types` | Content types the post abilities work on. |
| `cordwp_taxonomies` | Taxonomies the term abilities work on. |
| `cordwp_is_agent_request` | Whether the current request counts as an AI app (the Gate applies). |
| `cordwp_gate_cli` | Whether a WP-CLI run counts as an AI app (default: `wp mcp-adapter serve`). |
| `cordwp_ability_tier` | Risk label (read / write / manage) shown in the activity log; never blocks. |
| `cordwp_audit_client` | AI app name stored on activity and journal rows. |
| `cordwp_journal_in_transaction` | Tell the journal a transaction is already open (tests). |
| `cordwp_server_tools` | Direct MCP tools of the `cordwp` server. |
| `cordwp_can_connect` | Whether the signed-in user may connect an AI app. |
| `cordwp_connect_links` | Per-app connect instructions on the Connect screen. |
| `cordwp_oauth_client_ip` | Client IP used for the registration limit (behind proxies). |
| `cordwp_weekly_email_recipients` | Who gets the weekly summary. |

**Actions:** `cordwp_before_undo_claim` (fires right before an undo claims its change set).

**Options:** `cordwp_enabled`, `cordwp_disabled_abilities`, `cordwp_history_days`, `cordwp_show_reads`, `cordwp_connect_role`, `cordwp_remove_data`, `cordwp_dev_log`, `cordwp_weekly_email`, `cordwp_packs_disabled`, `cordwp_known_abilities`, `cordwp_health_checked`, `cordwp_db_version`, `cordwp_oauth_db_version`.

**Transients:** `cordwp_health` (health check cache), `cordwp_oauth_reg_<hash>` (registrations per IP), `cordwp_oauth_cimd_<hash>` (client metadata document cache).

**User meta:** `cordwp_dismissed_todos`.

**Tables:** `{prefix}cordwp_changes`, `{prefix}cordwp_audit`, `{prefix}cordwp_oauth_clients`, `{prefix}cordwp_oauth_tokens`, `{prefix}cordwp_oauth_codes`.

**Cron hooks:** `cordwp_prune_history`, `cordwp_weekly_email`, `cordwp_oauth_cleanup`.

**Constants:** `CORDWP_VERSION`, `CORDWP_FILE`, `CORDWP_DIR`.

**Routes and ids:** REST namespace `cordwp/v1` (admin, health, OAuth and `.well-known` routes), MCP server id `cordwp` at `/wp-json/mcp/cordwp`, ability names and category `cordwp/*` / `cordwp`, pack categories `cordwp-pack-<id>`, journal types `cordwp-pll-*` and `cordwp-wc-*`, admin menu slug `cordwp`, script and style handles `cordwp-admin`, `cordwp-admin-bar`, `cordwp-consent`, admin bar node `cordwp-status`, CSS prefix `cordwp-` (app root `#cordwp-root`), OAuth token prefixes `cordwp_a_` / `cordwp_r_` / `cordwp_c_` and client ids `cordwp_…`, `.htaccess` block `# BEGIN CordWP`.

## Roadmap

1. Admin screens, designed in `design/tetherpress.lembar` (latest version of each row): Home (needs you + latest 10), Connect an AI, sign-in page, Activity, change detail, Abilities, Connected apps, Settings, Health check.
2. ~~OAuth 2.1 sign-in~~ (done, see above).
3. ~~More core abilities: media, terms, menus, options, comments, users, blocks, plugins and themes~~ (done, see Abilities). Next: create and delete menus, menu locations, widgets.
4. ~~Packs: Yoast SEO, Rank Math, Slim SEO, Polylang, WooCommerce, ACF, Kadence Blocks~~ (done, see Packs). Next: WPML, Meta Box, Imagify; ACF repeater and flexible content writes.
5. Visual QA on the agent side (Playwright + axe-core) with short-lived wp-admin login.
