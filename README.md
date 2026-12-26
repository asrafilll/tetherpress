# CordWP – MCP for WordPress

CordWP is an open-source MCP server for WordPress. It lets an AI agent work on your site's content as the user who connected it, with a change history and one-call undo for most changes. It never manages plugins, themes or users.

It works with any MCP client (Claude, ChatGPT, Cursor, Codex, Gemini CLI, VS Code and others), on any WordPress 6.9+ site, on ordinary shared hosting. No account, no licence key, nothing sent home.

> Status: 1.1.0, in review for the WordPress.org plugin directory. Until 1.1.0 the plugin was called TetherPress; see [CHANGELOG.md](CHANGELOG.md) if you run a 1.0.x install from GitHub.

## What it does today

- **Everything is allowed by default.** AI apps can use every ability on the site, including other plugins'. No permission tiers, no approval prompts.
- **Off switches.** One switch pauses all AI access. Any single ability can be turned off. The switches apply on every path: MCP over HTTP, MCP over STDIO (`wp mcp-adapter serve`), the Abilities REST API and nested calls.
- **Change history and undo.** Every write records the previous state first. Writes return a `change_id`; `cordwp/undo` reverts it and returns a `redo_id`. If someone edited the same thing since, undo asks first instead of overwriting their work. Posts an AI app created go to the trash, never deleted.
- **Dry run.** Every write accepts `dry_run: true` and returns a before/after diff without saving.
- **Activity log.** Agent calls are logged with secrets redacted.

### Abilities

Every write returns a `change_id` for `cordwp/undo` and accepts `dry_run`. **Bold** ones are direct MCP tools; the rest are reachable through the standard discover / get-info / execute tools, like every other public ability on the site.

| Group | Abilities |
|---|---|
| Site and history | **`site-info`**, **`list-changes`**, **`undo`** |
| Posts, pages and custom types | **`list-posts`**, **`get-post`**, **`create-post`**, **`update-post`** (also featured image and registered custom fields), `delete-post` (trash) |
| Blocks | **`get-blocks`**, **`update-block`** (one block by path or id; the rest of the page stays byte for byte the same), `list-block-types` |
| Media | **`upload-media`** (from a URL, with alt text), `list-media`, `get-media`, `update-media`, `delete-media` (trash) |
| Categories, tags and other taxonomies | `list-terms`, `create-term`, `update-term`, `delete-term`, `assign-terms` |
| Menus (classic themes) | `list-menus`, `list-menu-items`, `add-menu-item`, `update-menu-item`, `delete-menu-item`, `reorder-menu-items` |
| Site settings | `get-options`, `update-options` (allowlist of safe settings; site address, admin email, roles, keys and similar are always refused) |
| Comments | `list-comments`, `moderate-comments` (approve, unapprove, spam, trash), `reply-to-comment`, `update-comment` |
| Users | `list-users`, `get-user` (read only; emails only for people who can list users) |
| Plugins and themes | `list-plugins`, `list-themes` (read only) |

All names start with `cordwp/` (MCP tool names use `-`: `cordwp-update-block`). CordWP never installs, activates, deactivates, updates or deletes plugins or themes, never switches the theme and never manages users: those stay in wp-admin. Block themes keep their menus in navigation posts; edit those with `get-blocks` and `update-block`.

### Plugin packs

A pack adds abilities for one popular plugin. It turns on by itself when that plugin is active, and an administrator can switch any pack off. Pack abilities are reached through discover / execute, and `site-info` lists the active packs. Every write records its before-state, so you can undo it from Activity.

| Pack | Plugin | Abilities (`cordwp/…`) |
|---|---|---|
| `yoast` | Yoast SEO | `yoast-get-seo` (fields plus SEO and readability scores), `yoast-update-seo` (title, description, focus keyphrase, canonical, noindex, nofollow, Open Graph and Twitter/X title, description and image, primary category), `yoast-get-site-settings`, `yoast-update-site-settings` (title separator) |
| `rankmath` | Rank Math SEO | `rankmath-get-seo` (with SEO score), `rankmath-update-seo` (title, description, focus keyword, robots, canonical, Open Graph, Twitter/X, primary category) |
| `slimseo` | Slim SEO | `slimseo-get-seo`, `slimseo-update-seo` (title, description, noindex, canonical) |
| `polylang` | Polylang | `polylang-list-languages`, `polylang-get-translations`, `polylang-set-language`, `polylang-link-translations`, `polylang-create-translation` (a draft copy to translate) |
| `woocommerce` | WooCommerce | `woocommerce-list-products`, `woocommerce-get-product`, `woocommerce-create-product`, `woocommerce-update-product` (simple products: name, prices, SKU, stock, status, descriptions, categories, images), `woocommerce-list-orders`, `woocommerce-get-order` (no payment data; email and phone masked unless you can manage WooCommerce), `woocommerce-update-order-status`, `woocommerce-add-order-note` |
| `acf` | Advanced Custom Fields | `acf-list-fields`, `acf-get-fields` (repeater, group and flexible content come back with names), `acf-update-fields` (type checks for text, textarea, wysiwyg, number, range, select, radio, button group, checkbox, true/false, image, url, email, date) |
| `kadence` | Kadence Blocks | `kadence-list-blocks`, `kadence-get-block`, `kadence-update-block` (attributes by path; the rest of the page stays byte for byte the same) |

Other plugins can add their own pack with the `cordwp_packs` filter; see [docs/architecture.md](docs/architecture.md#packs-srcpacks).

## Guides

- [Getting started](docs/guide/getting-started.md): install the plugin and connect your first AI app
- Connect your app: [Claude](docs/guide/claude.md) (web, desktop, phone, Claude Code) · [ChatGPT](docs/guide/chatgpt.md) · [Cursor](docs/guide/cursor.md) · [VS Code / Copilot](docs/guide/vscode.md) · [Codex](docs/guide/codex.md) · [Gemini CLI](docs/guide/gemini.md) · [Other MCP apps](docs/guide/other-mcp-clients.md)
- [Undo and history](docs/guide/undo-and-history.md)
- [Plugin packs](docs/guide/packs.md): Yoast SEO, Rank Math, Slim SEO, Polylang, WooCommerce, ACF and Kadence Blocks
- [Turning things off](docs/guide/turning-things-off.md)
- [Troubleshooting](docs/guide/troubleshooting.md)

## How it is built

- WordPress core [Abilities API](https://developer.wordpress.org/apis/abilities-api/) (WordPress 6.9).
- The official [MCP Adapter](https://github.com/WordPress/mcp-adapter), bundled through the Jetpack Autoloader, which loads one copy for the whole site (the newest any plugin ships, the MCP Adapter plugin included). See [docs/architecture.md](docs/architecture.md#bundled-code-only-mcp-adapter).
- Endpoint: `POST /wp-json/mcp/cordwp` (streamable HTTP).

See [docs/architecture.md](docs/architecture.md).

## Connect a client

Your site's MCP link is `https://your-site.com/wp-json/mcp/cordwp`.

- **Claude:** press **Add to Claude** in CordWP › Connect an AI (or add a custom connector at claude.ai and paste the link). Your site opens; check it shows your name and press **Allow**.
- **ChatGPT, Cursor, VS Code, Codex, Gemini CLI, Claude Code and other apps that add MCP servers by link:** paste the link, then press **Allow** when your site opens. Cursor and VS Code also get a one-click install link.

There are no passwords or config files to copy. Behind the scenes this is standard OAuth 2.1 sign-in (discovery, dynamic client registration, PKCE), so any MCP client that follows the MCP authorization spec works.

Who can connect: editors and administrators by default. To allow administrators only:

```sh
wp option update cordwp_connect_role administrator
```

Every connection shows up in CordWP › Connected apps, where you can end it.

### Fallback: app keys

For apps that can't sign in with a link, or hosts that block it, use an application password (CordWP can create one, or Users › Profile › Application Passwords) with the mcp-wordpress-remote proxy:

```json
{
  "mcpServers": {
    "my-site": {
      "command": "npx",
      "args": ["-y", "@automattic/mcp-wordpress-remote@0.5"],
      "env": {
        "WP_API_URL": "https://example.com/wp-json/mcp/cordwp",
        "WP_API_USERNAME": "your-user",
        "WP_API_PASSWORD": "xxxx xxxx xxxx xxxx xxxx xxxx"
      }
    }
  }
}
```

If something doesn't connect, the health check (also in Tools › Site Health) finds host settings that block AI apps and can fix the most common one: hosts that strip the `Authorization` header.

## Admin screens

CordWP adds a menu to wp-admin:

- **Home**: what needs you (failed calls, health problems, edits that undo would overwrite) and the latest 10 changes.
- **Connect an AI**: one-click links where the app supports them, setup steps for the rest, and an app-key fallback.
- **Activity**: every change by AI apps, with filters, a field-by-field diff per change, undo and redo.
- **Abilities**: everything AI apps can do, grouped by area and plugin, each with an off switch.
- **Connected apps**: who connected which app, how many changes it made, and Disconnect.
- **Settings**: AI access (the master switch), who can connect, history length, plugin support and moving settings between sites.

The same settings work from WP-CLI:

```sh
wp option update cordwp_enabled 0                                            # pause all AI access (1 = on)
wp option update cordwp_disabled_abilities '["some/ability"]' --format=json  # turn off single abilities
```

## Develop

Requires Docker and Node.

```sh
docker run --rm -v "$PWD":/app -w /app composer:2 install
npx @wordpress/env@10 start
npm install && npm run build   # the admin app (src-ui/ → build/)
bin/check            # php -l, coding standards, static analysis, unit tests
bin/smoke.sh         # end-to-end checks: MCP, REST, the off switches and the OAuth sign-in flow
bin/demo/seed.sh && node bin/screens.mjs   # seed demo data, then screenshot every admin screen into design/screens/
```

## Release

```sh
bin/bump-version.sh 1.2.0   # version strings + CHANGELOG.md
bin/make-pot.sh             # languages/cordwp.pot
bin/build-zip.sh            # dist/cordwp-<version>.zip
bin/test-zip.sh             # install the zip into a throwaway WordPress and call initialize
TP_KEEP=1 bin/test-zip.sh && TP_URL=http://localhost:8896 node bin/fresh-site.mjs   # first-run walkthrough + MCP sessions, screenshots in design/screens/fresh-*
```

Pushing a `v*` tag on `main` builds the zip and attaches it to a GitHub Release. Full steps: [docs/release-checklist.md](docs/release-checklist.md). Changes are listed in [CHANGELOG.md](CHANGELOG.md).

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md). Report security problems privately, see [SECURITY.md](SECURITY.md).

## Licence

GPL-2.0-or-later.
