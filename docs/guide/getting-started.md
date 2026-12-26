# Getting started

This guide installs CordWP and connects your first AI app. It takes about five minutes.

## What you need

- A WordPress site running WordPress 6.9 or newer and PHP 8.1 or newer.
- An administrator account on that site.
- An AI app that supports MCP, such as Claude, ChatGPT, Cursor, VS Code with GitHub Copilot, Codex or Gemini CLI.

Cloud apps (Claude on the web or phone, ChatGPT) reach your site over the internet, so the site must be online and use HTTPS. Apps on your computer (Claude Code, Cursor, VS Code, Codex, Gemini CLI) can also work with a site that runs on your computer.

## 1. Install the plugin

1. Download the latest `cordwp-x.y.z.zip` from the [Releases page](https://github.com/asrafilll/tetherpress/releases). Do not use GitHub's "Source code" download; it is missing parts the plugin needs.
2. In WordPress, go to **Plugins → Add New Plugin → Upload Plugin**, choose the zip and press **Install Now**.
3. Press **Activate**.

Once CordWP is listed on WordPress.org you can also search for it under **Plugins → Add New Plugin**.

You now have a **CordWP** menu in the admin. The badge at the top says **AI access on**.

## 2. Connect your AI app

1. Go to **CordWP → Connect an AI** and pick your app.
2. Follow the steps on screen. For most apps you paste your site's MCP address into the app:

   ```
   https://example.com/wp-json/mcp/cordwp
   ```

   Replace `example.com` with your own site address. The Connect screen shows the exact address with a Copy button.
3. The app opens a page on your site. Check that it shows your name, then press **Allow**.

For Claude there is an **Add to Claude** button that fills everything in for you.

Step-by-step pages for each app:

- [Claude](claude.md) (web, desktop, phone and Claude Code)
- [ChatGPT](chatgpt.md)
- [Cursor](cursor.md)
- [VS Code and GitHub Copilot](vscode.md)
- [Codex](codex.md)
- [Gemini CLI](gemini.md)
- [Other MCP apps](other-mcp-clients.md)

## 3. Try it

Ask your AI app something simple:

> What is the name of my WordPress site, and how many published posts does it have?

Then try a small change you can see:

> Create a draft post called "Hello from my AI app".

Open **CordWP → Activity**. The new draft is listed there with an **Undo** button. See [Undo and history](undo-and-history.md).

### More things to ask

- "Change the heading at the top of the About page to Our story. Leave the rest of the page as it is."
- "Add this photo to the media library with good alt text: https://example.com/team.jpg"
- "Put the posts about recipes in a new category called Recipes."
- "Add the Contact page to the main menu, after About."
- "Set the time zone to Europe/Amsterdam and show 12 posts per page."
- "Approve the pending comments that are not spam."
- "Which plugins have updates waiting?"

Settings that control security, such as the site address, the admin email, who may register and search engine visibility, cannot be changed by an AI app. An AI app also cannot install, turn on or off, update or delete plugins and themes, or manage users.

## Connect with a key

Some apps cannot sign in with your WordPress account yet, or you may prefer not to use sign-in. These apps can connect with an **application password**, which WordPress calls a key in some places.

1. In WordPress, go to **Users → Profile** and scroll to **Application Passwords**.
2. Type a name you will recognise later, such as `Cursor on my laptop`, and press **Add New Application Password**.
3. Copy the password WordPress shows. It is shown only once. The spaces are part of it and can stay.

The app then runs a small helper, `@automattic/mcp-wordpress-remote`, that passes the password to your site. The helper needs [Node.js](https://nodejs.org/) 18 or newer on your computer. Most apps take a setup like this:

```json
{
  "mcpServers": {
    "my-site": {
      "command": "npx",
      "args": ["-y", "@automattic/mcp-wordpress-remote@0.5"],
      "env": {
        "WP_API_URL": "https://example.com/wp-json/mcp/cordwp",
        "WP_API_USERNAME": "your-username",
        "WP_API_PASSWORD": "xxxx xxxx xxxx xxxx xxxx xxxx"
      }
    }
  }
}
```

Each app page shows where this goes for that app.

Keep the password private. It lets anyone who has it act as you on the site. To stop it working, go back to **Users → Profile → Application Passwords** and press **Revoke** next to it.

## If something does not work

Run the Health check from the CordWP Home screen. It tests the things that usually go wrong, such as a host that removes the sign-in header, and fixes most of them. More help is in [Troubleshooting](troubleshooting.md).
