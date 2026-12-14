# Connect ChatGPT

ChatGPT connects to your site by its address and you sign in with your WordPress account. Because ChatGPT runs in the cloud, your site must be online and use HTTPS.

## Connect with your site address

ChatGPT calls these connections **apps** or **connectors**, and the menu names change from time to time. The steps below describe the general path.

1. In WordPress, go to **TetherPress → Connect an AI → ChatGPT** and copy your site's MCP address. It looks like this:

   ```
   https://example.com/wp-json/mcp/tetherpress
   ```

2. In ChatGPT on the web, open **Settings** and find the section for apps or connectors.
3. Adding your own MCP server may need **Developer mode**, which is usually under the advanced settings of that section. Turn it on if ChatGPT asks for it.
4. Create a new app or connector. Give it a name, paste the address, and choose **OAuth** as the sign-in method if ChatGPT asks.
5. ChatGPT opens a page on your site. Check that it shows your name, then press **Allow**.

Custom MCP connections are only available on some ChatGPT plans, and on business plans an admin may need to allow them. If you do not see the option, check ChatGPT's help pages for your plan.

## Use it in a chat

Start a new chat, choose your site's app or connector from the tools menu in the message box, and ask, for example:

> Find my draft posts and tell me which ones are older than a month.

## About keys

ChatGPT cannot use the application password setup, because it only connects to servers by address. If sign-in does not work, run the Health check from the TetherPress Home screen; it finds most problems that block sign-in. If you want to work on a site that only runs on your computer, use [Codex](codex.md) or another app that runs locally.

## Not working?

See [Troubleshooting](troubleshooting.md).
