# Connect Claude

TetherPress works with Claude on the web, the desktop app, the phone apps and Claude Code.

## Claude on the web, desktop and phone

You add your site once on claude.ai. The desktop and phone apps then pick it up by themselves.

### The quick way: Add to Claude

1. In WordPress, go to **TetherPress → Connect an AI → Claude**.
2. Press **Add to Claude**. Claude opens in a new tab with your site's name and address already filled in.
3. Check the details and press **Add**.
4. Claude opens a page on your site. Check that it shows your name, then press **Allow**.

The Connect screen shows "Connected" as soon as Claude is in.

### Add it yourself

1. In Claude, open **Settings → Connectors**.
2. Choose **Add custom connector**.
3. Give it a name, for example your site's name, and paste your site's MCP address:

   ```
   https://example.com/wp-json/mcp/tetherpress
   ```

4. Press **Add**, then **Connect**. Claude opens a page on your site. Check your name and press **Allow**.

If you do not see the option to add a custom connector, your Claude plan may not include it. On Team and Enterprise plans an owner may need to add the connector for the organisation first.

### Use it in a chat

Start a chat and make sure your site's connector is turned on in the chat's tools menu. Then ask, for example:

> List the five most recent posts on my site.

On your phone, open the Claude app signed in to the same account. The connector you added on claude.ai is already there.

## Claude Code

Add your site with one command in your terminal:

```sh
claude mcp add --transport http tetherpress https://example.com/wp-json/mcp/tetherpress
```

Then start Claude Code, type `/mcp`, pick `tetherpress` and choose to authenticate. Your browser opens a page on your site; press **Allow**.

Add `--scope user` to the command to use the site in every project, not only the current folder.

Claude Code runs on your computer, so it can also reach a WordPress site that runs locally (for example `http://localhost:8888`).

## Fallback: connect with a key

Use this if sign-in does not work for you. First create an application password, see [Connect with a key](getting-started.md#connect-with-a-key).

**Claude Code:**

```sh
claude mcp add tetherpress \
  --env WP_API_URL=https://example.com/wp-json/mcp/tetherpress \
  --env WP_API_USERNAME=your-username \
  --env "WP_API_PASSWORD=xxxx xxxx xxxx xxxx xxxx xxxx" \
  -- npx -y @automattic/mcp-wordpress-remote@0.5
```

**Claude desktop app:** open **Settings → Developer → Edit Config**. This opens `claude_desktop_config.json`. Add your site under `mcpServers`:

```json
{
  "mcpServers": {
    "my-site": {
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

Save the file and restart the desktop app. This setup only works in the desktop app on that computer, not on the web or phone.

## Not working?

See [Troubleshooting](troubleshooting.md), or run the Health check from the TetherPress Home screen.
