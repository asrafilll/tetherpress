# Connect VS Code and GitHub Copilot

VS Code uses MCP servers in GitHub Copilot Chat when it is in Agent mode.

## Connect with your site address

1. In WordPress, go to **TetherPress → Connect an AI → VS Code** and copy your site's MCP address.
2. In VS Code, open the Command Palette and run **MCP: Add Server**.
3. Choose **HTTP**, paste the address, and give the server a name such as `tetherpress`.
4. Choose whether to add it for all your workspaces (global) or only the current one.
5. VS Code asks to sign in. Allow it; your browser opens a page on your site. Check your name and press **Allow**.

VS Code saves the server in an `mcp.json` file. For one workspace that file is `.vscode/mcp.json` and looks like this:

```json
{
  "servers": {
    "tetherpress": {
      "type": "http",
      "url": "https://example.com/wp-json/mcp/tetherpress"
    }
  }
}
```

Open Copilot Chat, switch to **Agent** mode, and check that the TetherPress tools are turned on in the tools picker. Then ask, for example:

> Which plugins are active on my site?

## Fallback: connect with a key

Create an application password first, see [Connect with a key](getting-started.md#connect-with-a-key). Then add this to `mcp.json`. VS Code asks for the password the first time and stores it securely, so it is not written in the file:

```json
{
  "inputs": [
    {
      "type": "promptString",
      "id": "wp-password",
      "description": "WordPress application password",
      "password": true
    }
  ],
  "servers": {
    "tetherpress": {
      "type": "stdio",
      "command": "npx",
      "args": ["-y", "@automattic/mcp-wordpress-remote@0.5"],
      "env": {
        "WP_API_URL": "https://example.com/wp-json/mcp/tetherpress",
        "WP_API_USERNAME": "your-username",
        "WP_API_PASSWORD": "${input:wp-password}"
      }
    }
  }
}
```

VS Code runs on your computer, so it can also reach a WordPress site that runs locally.

## Not working?

See [Troubleshooting](troubleshooting.md). In VS Code, **MCP: List Servers** shows each server's status and lets you open its log.
