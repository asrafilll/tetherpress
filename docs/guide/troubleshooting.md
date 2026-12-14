# Troubleshooting

Start with the Health check: open **TetherPress → Home** and run it. It tests the problems below and fixes most of them for you. If it does not solve the problem, find your case here.

## "Unauthorized" or "not allowed" when using a key

**Your host removes the sign-in header.** Some hosting setups (often Apache with PHP running as CGI or FastCGI) drop the `Authorization` header before WordPress sees it. Apps that sign in with a key then fail, while sign-in links may still work.

- The Health check finds this and shows **Fix it for me**. It adds one line to your `.htaccess` file. You can remove it again from the same place.
- To fix it by hand on Apache, add this near the top of `.htaccess`, before the WordPress block:

  ```apache
  SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1
  ```

- On Nginx, ask your host to pass the header to PHP (`fastcgi_param HTTP_AUTHORIZATION $http_authorization;`).

**Check the details.** Use your WordPress username, and the application password exactly as WordPress showed it. Spaces in the password are fine.

## Application passwords are missing or turned off

You cannot see **Application Passwords** under **Users → Profile**, or keys stop working.

- **Security plugins** can turn them off. In Wordfence the setting is under **Login Security**. Other security plugins have a similar option, often called "Disable application passwords" or "Disable REST API for logged-out users". Allow application passwords, or connect with a sign-in link instead.
- **HTTPS is required.** WordPress only offers application passwords on sites that use HTTPS, except on local development sites.
- Sign-in links (OAuth) do not need application passwords. If your app supports them, use those instead.

## A cloud app cannot reach a site on your computer

Claude on the web or phone and ChatGPT run on their own servers. They cannot reach `localhost` or a site that only runs on your computer or office network.

- Use an app that runs on your computer, such as Claude Code, Cursor, VS Code, Codex or Gemini CLI.
- Or test on a site that is online, such as a staging copy.
- A tunnel service can make a local site reachable from the internet. Turn the tunnel off when you are done.

## "Not found" (404) at /wp-json/

**Permalinks are set to Plain.** WordPress only serves `/wp-json/` addresses when pretty permalinks are on. Go to **Settings → Permalinks**, choose any option except **Plain** (for example **Post name**) and save.

**Your server does not use the WordPress rules.** On Apache, check that `.htaccess` exists and that the host allows it. On Nginx, ask your host to send unknown addresses to WordPress (`try_files $uri $uri/ /index.php?$args;`).

**A plugin turns off the REST API.** Some plugins block `/wp-json/` for everyone or for logged-out visitors. TetherPress needs `/wp-json/mcp/tetherpress` to be reachable. Allow it in that plugin's settings.

## Caching or a CDN blocks /wp-json/

Page caches and CDNs (such as Cloudflare) can cache or block requests that AI apps send.

- Exclude `/wp-json/` from page caching in your caching plugin and at your CDN.
- Settings that challenge visitors, such as "I'm under attack" modes, bot protection or "block AI bots", can block AI apps too. Add a rule that skips them for `/wp-json/mcp/tetherpress` and for the sign-in addresses the Health check lists.
- After changing these settings, purge the cache and run the Health check again.

## A firewall (WAF) blocks requests

Web application firewalls, at your host (for example ModSecurity) or in a plugin, sometimes block requests that contain HTML or code, which is normal for page content. You may see errors such as 403 Forbidden or 406 Not Acceptable only for some changes.

- Check the firewall's log for blocked requests to `/wp-json/mcp/tetherpress`.
- Allow that address in the firewall, or ask your host to.
- Wordfence's firewall has a learning mode that can help it accept these requests.

## The sign-in page does not open, or Allow does nothing

- Make sure you are logged in to WordPress in the same browser, or log in when asked.
- Some servers or security rules block addresses that start with `/.well-known/`. The Health check tests these; ask your host to let them through to WordPress.
- Check that your user role is allowed to connect apps under **TetherPress → Settings → Who can connect AI apps**.

## The app says AI access is paused or an ability is turned off

An administrator switched it off. See [Turning things off](turning-things-off.md) to switch it back on.

## See why a call failed: the developer log

Activity shows every failed call with a short reason. When you or a developer need more detail, turn on **TetherPress → Settings → Advanced → Developer log**. From then on, every failed or refused call writes one line to the PHP error log, for example:

```
[TetherPress] failed tetherpress/update-post | user 3 (dewi) | app Claude | No post with id 999. … | input {"id":999,"title":"Spring menu"}
```

Passwords, tokens and keys are replaced with `[redacted]` before the line is written.

Where the log is:

- If `WP_DEBUG_LOG` is on in `wp-config.php` (add `define( 'WP_DEBUG_LOG', true );`), the lines go to `wp-content/debug.log`.
- Otherwise they go to your server's PHP error log. Most hosts show it in their control panel, often under **Logs** or **Error log**.

Turn the developer log off when you are done. It only writes failed calls, but the lines can include parts of what the AI app sent.

## Still stuck?

Open an issue at [github.com/asrafilll/tetherpress/issues](https://github.com/asrafilll/tetherpress/issues) and paste the Health check results. Leave out passwords and anything private.
