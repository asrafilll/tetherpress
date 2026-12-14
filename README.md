# TetherPress – MCP for WordPress

TetherPress is an open-source MCP server for WordPress. It lets an AI agent work on your site with scoped access, a full change history and one-call undo.

It works with any MCP client (Claude, ChatGPT, Cursor, Codex, Gemini CLI, VS Code and others), on any WordPress 6.9+ site, on ordinary shared hosting. No account, no licence key, nothing sent home.

> Status: early development (0.1.0). Not ready for production sites yet.

## What it does today

- **Everything is allowed by default.** AI apps can use every ability on the site, including other plugins'. No permission tiers, no approval prompts.
- **Off switches.** One switch pauses all AI access. Any single ability can be turned off. The switches apply on every path: MCP over HTTP, MCP over STDIO (`wp mcp-adapter serve`), the Abilities REST API and nested calls.
- **Change history and undo.** Every write records the previous state first. Writes return a `change_id`; `tetherpress/undo` reverts it. Posts an AI app created go to the trash, never deleted.
- **Dry run.** Every write accepts `dry_run: true` and returns a before/after diff without saving.
- **Activity log.** Agent calls are logged with secrets redacted.

Core tools: `site-info`, `list-posts`, `get-post`, `create-post`, `update-post`, `list-changes`, `undo`. Every other public ability on the site is reachable through the standard discover / get-info / execute tools.

## Guides

- [Getting started](docs/guide/getting-started.md): install the plugin and connect your first AI app
- Connect your app: [Claude](docs/guide/claude.md) (web, desktop, phone, Claude Code) · [ChatGPT](docs/guide/chatgpt.md) · [Cursor](docs/guide/cursor.md) · [VS Code / Copilot](docs/guide/vscode.md) · [Codex](docs/guide/codex.md) · [Gemini CLI](docs/guide/gemini.md) · [Other MCP apps](docs/guide/other-mcp-clients.md)
- [Undo and history](docs/guide/undo-and-history.md)
- [Turning things off](docs/guide/turning-things-off.md)
- [Troubleshooting](docs/guide/troubleshooting.md)

## How it is built

- WordPress core [Abilities API](https://developer.wordpress.org/apis/abilities-api/) (WordPress 6.9).
- The official [MCP Adapter](https://github.com/WordPress/mcp-adapter). If the MCP Adapter plugin is installed, TetherPress uses it; otherwise it uses its bundled copy.
- Endpoint: `POST /wp-json/mcp/tetherpress` (streamable HTTP).

See [docs/architecture.md](docs/architecture.md).

## Connect a client

Create an application password for your user (Users → Profile → Application Passwords), then:

```json
{
  "mcpServers": {
    "my-site": {
      "command": "npx",
      "args": ["-y", "@automattic/mcp-wordpress-remote@0.5"],
      "env": {
        "WP_API_URL": "https://example.com/wp-json/mcp/tetherpress",
        "WP_API_USERNAME": "your-user",
        "WP_API_PASSWORD": "xxxx xxxx xxxx xxxx xxxx xxxx"
      }
    }
  }
}
```

Clients that support remote MCP servers over HTTP can connect to the endpoint directly with Basic auth. OAuth sign-in is planned.

## Settings (until the admin screen ships)

```sh
wp option update tetherpress_enabled 0                                            # pause all AI access (1 = on)
wp option update tetherpress_disabled_abilities '["some/ability"]' --format=json  # turn off single abilities
```

The admin screens are designed in [design/](design/) and not built yet.

## Develop

Requires Docker and Node.

```sh
docker run --rm -v "$PWD":/app -w /app composer:2 install
npx @wordpress/env@10 start
bin/smoke.sh         # end-to-end check over MCP and REST, including the off switches
```

## Release

```sh
bin/bump-version.sh 1.2.0   # version strings + CHANGELOG.md
bin/make-pot.sh             # languages/tetherpress.pot
bin/build-zip.sh            # dist/tetherpress-<version>.zip
bin/test-zip.sh             # install the zip into a throwaway WordPress and call initialize
```

Pushing a `v*` tag on `main` builds the zip and attaches it to a GitHub Release. Full steps: [docs/release-checklist.md](docs/release-checklist.md). Changes are listed in [CHANGELOG.md](CHANGELOG.md).

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md). Report security problems privately, see [SECURITY.md](SECURITY.md).

## Licence

GPL-2.0-or-later.
