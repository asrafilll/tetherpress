# Connect Cursor

## Connect with your site address

1. In WordPress, go to **TetherPress → Connect an AI → Cursor** and copy your site's MCP address.
2. In Cursor, open **Cursor Settings** and go to the MCP section. Choose to add a new MCP server. Cursor opens its `mcp.json` file.
3. Add your site:

   ```json
   {
     "mcpServers": {
       "tetherpress": {
         "url": "https://example.com/wp-json/mcp/tetherpress"
       }
     }
   }
   ```

4. Save the file. Back in the MCP settings, Cursor shows your site with a button to sign in. Press it; your browser opens a page on your site. Check your name and press **Allow**.

The global file is `~/.cursor/mcp.json` and works in every project. To use the site in one project only, put the same setup in `.cursor/mcp.json` inside that project.

Use your site in Cursor's chat in Agent mode, for example:

> Read the "About us" page on my site and suggest a shorter version.

## Fallback: connect with a key

Create an application password first, see [Connect with a key](getting-started.md#connect-with-a-key). Then use this setup in `mcp.json`:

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

Do not put a project `.cursor/mcp.json` with a password into Git.

Cursor runs on your computer, so it can also reach a WordPress site that runs locally.

## Not working?

See [Troubleshooting](troubleshooting.md).
