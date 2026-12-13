# TetherPress – MCP for WordPress

TetherPress is an open-source MCP server for WordPress. It lets an AI agent work on your site with scoped access, a full change history and one-call undo.

It works with any MCP client (Claude, ChatGPT, Cursor, Codex, Gemini CLI, VS Code and others), on any WordPress 6.9+ site, on ordinary shared hosting. No account, no licence key, nothing sent home.

> Status: early development (0.1.0). Not ready for production sites yet.

## What it does today

- **One gate for every call.** TetherPress wraps the permission check of every ability on the site, including other plugins'. Policy applies the same way over MCP, the Abilities REST API and nested calls, so it cannot be bypassed by switching entry point or batching.
- **Risk tiers.** Abilities are sorted into read, write and manage (destructive) from their annotations. Destructive abilities are off until an administrator allows them.
- **Change journal and undo.** Every write records the previous state first. Writes return a `change_id`; `tetherpress/undo` reverts it.
- **Dry run.** Every write accepts `dry_run: true` and returns a before/after diff without saving.
- **Audit log and rate limit.** Agent calls are logged with secrets redacted. The per-minute limit uses an atomic counter.
- **Clone safety.** Agent access is tied to the site's host name, so a copied or migrated site does not keep accepting the old credentials.

Core tools: `site-info`, `list-posts`, `get-post`, `create-post`, `update-post`, `list-changes`, `undo`. Every other public ability on the site is reachable through the standard discover / get-info / execute tools.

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
wp option update tetherpress_allowed_tiers '["read","write","manage"]' --format=json  # allow destructive abilities
wp option update tetherpress_disabled_abilities '["some/ability"]' --format=json
wp option update tetherpress_rate_limit 60
```

## Develop

Requires Docker and Node.

```sh
docker run --rm -v "$PWD":/app -w /app composer:2 install
npx @wordpress/env start
node bin/smoke.mjs   # end-to-end check over MCP
```

## Licence

GPL-2.0-or-later.
