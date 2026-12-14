# Connect Codex

These steps are for OpenAI's Codex CLI and the Codex IDE extension. Both read the same settings file, `~/.codex/config.toml`.

## Connect with your site address

1. In WordPress, go to **TetherPress → Connect an AI → Codex** and copy your site's MCP address.
2. In your terminal, add the site and sign in:

   ```sh
   codex mcp add tetherpress --url https://example.com/wp-json/mcp/tetherpress
   codex mcp login tetherpress
   ```

   Your browser opens a page on your site. Check your name and press **Allow**.

You can also add the server by hand in `~/.codex/config.toml`:

```toml
[mcp_servers.tetherpress]
url = "https://example.com/wp-json/mcp/tetherpress"
```

and then run `codex mcp login tetherpress`.

Start Codex and ask, for example:

> Show me the last five changes made on my site.

If your Codex version does not know these commands, update Codex, or use the key setup below.

## Fallback: connect with a key

Create an application password first, see [Connect with a key](getting-started.md#connect-with-a-key). Then add this to `~/.codex/config.toml`:

```toml
[mcp_servers.tetherpress]
command = "npx"
args = ["-y", "@automattic/mcp-wordpress-remote@0.5"]

[mcp_servers.tetherpress.env]
WP_API_URL = "https://example.com/wp-json/mcp/tetherpress"
WP_API_USERNAME = "your-username"
WP_API_PASSWORD = "xxxx xxxx xxxx xxxx xxxx xxxx"
```

Codex runs on your computer, so it can also reach a WordPress site that runs locally.

## Not working?

See [Troubleshooting](troubleshooting.md). `codex mcp list` shows the servers Codex knows about.
