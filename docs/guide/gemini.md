# Connect Gemini CLI

## Connect with your site address

1. In WordPress, go to **TetherPress → Connect an AI → Gemini CLI** and copy your site's MCP address.
2. Add your site to Gemini CLI's settings file, `~/.gemini/settings.json` (or `.gemini/settings.json` inside a project to use it there only):

   ```json
   {
     "mcpServers": {
       "tetherpress": {
         "httpUrl": "https://example.com/wp-json/mcp/tetherpress"
       }
     }
   }
   ```

   Recent versions can do this for you with
   `gemini mcp add --transport http tetherpress https://example.com/wp-json/mcp/tetherpress`.
3. Start Gemini CLI and run:

   ```
   /mcp auth tetherpress
   ```

   Your browser opens a page on your site. Check your name and press **Allow**.

Run `/mcp` to see your site and its tools. Then ask, for example:

> What content types does my site have?

## Fallback: connect with a key

Create an application password first, see [Connect with a key](getting-started.md#connect-with-a-key). Then use this in `settings.json`:

```json
{
  "mcpServers": {
    "tetherpress": {
      "command": "npx",
      "args": ["-y", "@automattic/mcp-wordpress-remote@0.5"],
      "env": {
        "WP_API_URL": "https://example.com/wp-json/mcp/tetherpress",
        "WP_API_USERNAME": "your-username",
        "WP_API_PASSWORD": "xxxx xxxx xxxx xxxx xxxx xxxx"
      }
    }
  }
}
```

Gemini CLI runs on your computer, so it can also reach a WordPress site that runs locally.

## Not working?

See [Troubleshooting](troubleshooting.md).
