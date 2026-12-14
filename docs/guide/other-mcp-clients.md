# Other MCP apps

TetherPress is a standard MCP server, so any app that supports MCP can use it. Look for a setting called MCP, MCP servers, connectors, tools or integrations.

## What to enter

| Setting | Value |
| --- | --- |
| Server address (URL) | `https://example.com/wp-json/mcp/tetherpress` |
| Transport | Streamable HTTP (sometimes just called HTTP) |
| Sign-in | OAuth. The app finds the sign-in details by itself from the address. |

When the app connects, it opens a page on your site. Check your name and press **Allow**. The app then shows up under **TetherPress → Connected apps**.

## Apps that support headers but not OAuth

Some apps can connect to a URL and send extra headers, but cannot sign in with OAuth. Create an application password (see [Connect with a key](getting-started.md#connect-with-a-key)) and send it as a Basic auth header:

```
Authorization: Basic <base64 of your-username:your-application-password>
```

On macOS or Linux you can make the value with:

```sh
printf '%s' 'your-username:xxxx xxxx xxxx xxxx xxxx xxxx' | base64
```

## Apps that only run local servers

Apps that can only start a program on your computer (a "stdio" server) can use the helper `@automattic/mcp-wordpress-remote`. It needs [Node.js](https://nodejs.org/) 18 or newer.

| Setting | Value |
| --- | --- |
| Command | `npx` |
| Arguments | `-y @automattic/mcp-wordpress-remote@0.5` |
| `WP_API_URL` | `https://example.com/wp-json/mcp/tetherpress` |
| `WP_API_USERNAME` | your WordPress username |
| `WP_API_PASSWORD` | your application password |

In the common JSON format:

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

## Using WP-CLI instead of HTTP

If the app runs on the same server as WordPress, it can also start the MCP server over STDIO with WP-CLI:

```sh
wp mcp-adapter serve --server=tetherpress --user=your-username
```

The off switches and the change history work the same way on this path.

## Not working?

See [Troubleshooting](troubleshooting.md).
