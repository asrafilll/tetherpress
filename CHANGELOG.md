# Changelog

All notable changes to CordWP are written down here.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project uses [Semantic Versioning](https://semver.org/spec/v2.0.0.html). The plain-language summary for WordPress users lives in the Changelog section of `readme.txt`.

## [Unreleased]

## [1.1.0] - 2026-12-27

Changes from the WordPress.org plugin review.

### Changed

- **Renamed from TetherPress to CordWP** (slug `cordwp`, main file `cordwp.php`, release folder `cordwp/`). Every public name moved with it: text domain `cordwp`, PHP namespace `CordWP\`, constants `CORDWP_*`, filters and actions `cordwp_*` (for example `tetherpress_packs` is now `cordwp_packs`), options, transients, user meta, tables and cron hooks `cordwp_*`, REST namespace `cordwp/v1`, MCP server `mcp/cordwp`, ability names and categories `cordwp/*`, admin slug, handles and CSS classes `cordwp-*`. The short `tp_` / `tp-` prefixes (OAuth transients, nonce field, client ids, token prefixes, CSS classes) are now `cordwp_` / `cordwp-`. The full list is in `docs/architecture.md` under "Public names".
- **Upgrading from TetherPress 1.0.x (GitHub installs):** there is no automatic migration. Because the folder and every stored name changed, WordPress treats CordWP as a new plugin. Deactivate and delete TetherPress, then install CordWP and connect your AI apps again. TetherPress's change history stays in its own tables until you delete it with "Remove all data" turned on.
- Pack classes are named `<Plugin>Pack` (`AcfPack`, `YoastPack`, …) so no file looks like a bundled copy of another plugin.
- The site settings allowlist keeps only content-presentation settings: search engine visibility (`blog_public`) is gone, and the denylist also refuses notification and ping settings, automatic updates, and any option named like an email, URL, domain, host or path.
- readme.txt says plainly what a connected AI app may do (act as the user who connected it, on content and everyday settings only) and no longer claims that everything can be undone.
- The admin bar indicator shows only in wp-admin and only to users with `manage_options`. The WordPress 6.9 and missing-vendor notices appear only on the Plugins screen.

### Removed

- `activate-plugin`, `deactivate-plugin` and `switch-theme`, with their journal types. CordWP no longer offers anything that installs, activates, updates or deletes plugins or themes, switches the theme, or manages users. `list-plugins` and `list-themes` stay, read only.

### Security

- OAuth authorization codes are claimed atomically in a new `cordwp_oauth_codes` table (one conditional `UPDATE`, affected rows checked) instead of transients, so two concurrent exchanges of one code cannot both get tokens. A replayed code revokes every token issued from it, also when the replay arrives while the first exchange is still issuing them.
- Lists no longer show other people's unpublished work: `list-posts` and the WooCommerce product list only include other people's drafts, pending and scheduled posts for roles that can edit them, and private posts for roles that can read them. `list-media`, `get-media`, `list-comments`, Polylang translations, `list-changes` and the Activity screen follow the same rule.
- Undo never lets a user do what they could not do directly: restoring a published, scheduled or private status needs the publish right, restoring another author needs `edit_others_posts`, registered custom fields need `edit_post_meta`, comments are not moved to posts the user cannot edit, and WooCommerce products need `publish_products`.
- Styles go through the WordPress styles API (`wp_add_inline_style()`) on the admin bar and the OAuth consent page, instead of hand-written `<style>` tags.
- CordWP checks that the loaded mcp-adapter (its bundled copy or another plugin's) exists and is at least 0.7.0 before it starts the MCP server.

## [1.0.1] - 2026-12-21

### Changed

- Tested on WordPress 7.2. On WordPress 7.1 and newer, core turns an exception thrown by an ability into a `WP_Error`; the audit log still records it as an error.
- Database queries pass plugin table and column names through the `%i` placeholder of `$wpdb->prepare()` instead of putting them in the SQL string.
- readme.txt: an External services section, a note on where the admin app's source lives, and the WordPress.org contributor name.
- The release zip keeps `composer.json` next to `vendor/`.

## [1.0.0] - 2026-12-14

### Added

- Allow-all policy: every ability on the site is on by default, including abilities from other plugins. No permission tiers, approval prompts or rate limits.
- Off switches: one switch pauses all AI access, and any single ability can be turned off. The switches apply on every path (MCP over HTTP and STDIO, the Abilities REST API, nested calls).
- Change history with undo and redo: every write saves the before-state, returns a `change_id` and can be undone from the Activity screen or by the AI app. Undo warns when the item was edited after the AI change.
- OAuth 2.1 sign-in (discovery, dynamic client registration, PKCE), so AI apps connect by URL and the user signs in with their WordPress account. One-click "Add to Claude" on the Connect screen.
- Admin screens: Home, Connect an AI, sign-in page, Activity, change detail, Abilities, Connected apps, Settings and Health check.
- Health check: tests for common hosting problems (Authorization header removed by the server, application passwords turned off, permalinks, caching or firewall blocking `/wp-json/`) with a fix for each.
- Plugin packs: abilities for Yoast SEO, Rank Math, Slim SEO, Polylang, WooCommerce, Advanced Custom Fields and Kadence Blocks. A pack loads only when its plugin is active; administrators can turn off a whole pack (`cordwp_packs_disabled`). Every pack write is journaled and can be undone, with conflict detection. WooCommerce orders never include payment data, and customer email and phone are masked for users who cannot manage WooCommerce.
- Pack API for other plugins: the `CordWP\Packs\Pack` interface, the `cordwp_packs` filter and `Packs::ability()`. Each active pack gets its own ability category, `cordwp-pack-<id>`.
- Activity log screen for every AI call, with secrets redacted.
- Translation template `languages/cordwp.pot`.
- Release tooling: `bin/build-zip.sh`, `bin/test-zip.sh`, `bin/bump-version.sh`, `bin/make-pot.sh`, and CI on the self-hosted runner.
- User guides in `docs/guide/` for each supported AI app, undo, off switches and troubleshooting.
- Abilities for media (upload from a URL with alt text, edit, trash), categories, tags and other public taxonomies, classic menus, site settings, comments, users (read only), plugins (turn on and off) and themes (switch). All writes can be undone.
- Block editing: `get-blocks` reads a post as a block tree; `update-block` changes one block by path or id and leaves the rest of the content byte for byte the same; `list-block-types`.
- `delete-post` (moves to the trash and brings comments back on undo), featured images and registered custom fields on `create-post` and `update-post`, for pages and every public content type.
- Site settings go through an allowlist (`cordwp_allowed_options` filter). Security-sensitive settings (site address, admin email, registration, roles, plugins, themes, keys, salts, tokens, cron, CordWP's own settings) are refused even when a filter adds them.
- New direct MCP tools: `get-blocks`, `update-block`, `upload-media`. Abilities can declare an output schema.
- Journal types for post terms, comments, plugin state and the active theme, so their changes undo with conflict detection.
- Weekly summary email (Settings › History): every Monday morning each administrator gets a short HTML email with a plain-text version: changes per AI app, failed calls, what needs them, and a link to Home. Nothing is sent in a week without AI activity. The cron event `cordwp_weekly_email` follows the setting, and is removed on deactivation and uninstall.
- Developer log (Settings › Advanced) writes one line per failed or refused call to the PHP error log (`wp-content/debug.log` with `WP_DEBUG_LOG`): ability, user, app, reason and the redacted input.
- `Audit::scrub()` masks bearer tokens, CordWP tokens and application passwords in free text; error details are scrubbed before they are stored.
- `bin/fresh-site.mjs`: first-run walkthrough with screenshots and real MCP sessions (app key and OAuth) against a site that has only the release zip (`TP_KEEP=1 bin/test-zip.sh`).

### Changed

- Risk tiers (read, write, manage) are labels for the activity log and admin screens only. They never block a call.
- Abilities screen: groups start closed and show their on-count and group switch, so the page stays short with many plugins. Search and the on/off filter open every group with a match; "Open all groups" opens the rest.
- Errors returned to AI apps say what to do next: which tool lists the right ids, that a person with more rights has to do it, or where an administrator turns a paused or turned-off feature back on. A post id that does not exist gets "no post with that id" instead of a permission error.
- Activity and Home speak plainly: no JSON in the change details (lists and settings show as "Name: value" lines), people's names for site settings and custom fields, and error details without the instructions meant for the AI app.
- Home groups repeated failures into one card with a count, and leaves out calls refused because an administrator paused AI access or turned something off.

### Fixed

- Health check reported "AI apps can't reach your site" with a raw cURL error when the site could not call itself (common in containers). It now says the check could not run.
- Connect › Another app read "Add your site to Another app"; it now says "your app".
- The time in Activity and Home wrapped onto two lines ("2:55" / "pm").
- readme.txt and the undo guide said deleting the plugin removes the history; it is kept unless "Remove all CordWP data" is on.

### Known limits

- Undo cannot take back side effects outside the database: emails WooCommerce or other plugins already sent, files left on disk, or data another plugin created while it was active.
- ACF repeater and flexible content fields are read-only.
- Tested on WordPress 6.9. There has been no test run on WordPress 7.x yet.

### Removed

- Tier-based blocking (destructive abilities off by default), the per-user rate limit and the site-copy lock from 0.1.0. Safety now comes from undo and the off switches.

## [0.1.0] - 2026-12-14

First development release.

### Added

- MCP server at `/wp-json/mcp/cordwp` built on the WordPress Abilities API and the official MCP Adapter (bundled, or the MCP Adapter plugin when installed).
- Gate that wraps every ability's permission check, with the master switch (`cordwp_enabled`) and the list of turned-off abilities (`cordwp_disabled_abilities`).
- Risk tiers from ability annotations, with destructive abilities off by default, a per-user rate limit and a lock that paused access on a copied site.
- Change journal for posts, post meta and options, with `cordwp/undo`. Created posts go to the trash on undo.
- `dry_run` on every write, returning a before/after diff without saving.
- Activity log table with redacted input.
- Core tools: `site-info`, `list-posts`, `get-post`, `create-post`, `update-post`, `list-changes`, `undo`. Every other public ability is reachable through discover, get-info and execute.
- End-to-end smoke test (`bin/smoke.sh`).

[Unreleased]: https://github.com/asrafilll/tetherpress/compare/v1.1.0...HEAD
[1.1.0]: https://github.com/asrafilll/tetherpress/compare/v1.0.1...v1.1.0
[1.0.1]: https://github.com/asrafilll/tetherpress/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/asrafilll/tetherpress/compare/v0.1.0...v1.0.0
[0.1.0]: https://github.com/asrafilll/tetherpress/commit/bdb6a4a
