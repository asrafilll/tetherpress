=== TetherPress ===
Contributors: asrafildev
Tags: mcp, ai, ai agent, claude, chatgpt
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Let any AI app work on your WordPress site through MCP. Every change is saved, and you can undo it.

== Description ==

TetherPress connects your WordPress site to the AI app you already use, such as Claude, ChatGPT, Cursor, VS Code with Copilot, Codex or Gemini CLI. It does this through MCP (Model Context Protocol), the open standard these apps use to talk to other tools.

Once connected, you can ask the AI app to do things on your site in plain words: write a draft, fix a typo on a page, tidy up categories, or tell you which plugins are active.

**What an AI app can do on your site**

* Write and edit posts, pages and other content, set featured images, and move posts to the trash.
* Change a single block on a page (a heading, a paragraph, a button) without touching the rest.
* Add images from a web address with alt text, and fix titles, captions and alt text in the media library.
* Create, rename and assign categories and tags.
* Add, rename, move and remove menu links.
* Change everyday settings such as the site title, tagline, time zone, homepage and permalinks. Settings that control security, like the site address or the admin email, stay out of reach.
* Approve, reply to, edit or clean up comments.
* See who writes on the site, list plugins and themes, turn plugins on or off, and switch the theme.

**Everything is allowed, and everything can be undone.**

TetherPress does not ask you to set up permissions. The AI app can use every ability on your site, including abilities added by other plugins. What keeps your site safe is the change history:

* Every change is saved before it happens, with what it looked like before.
* You can undo a change from the Activity screen, or ask the AI app to undo it.
* The few actions that cannot be undone, such as clearing a cache, are marked "No undo" in Activity.
* Posts an AI app created go to the trash on undo. Nothing is deleted for good.
* An AI app can try a change first (a "dry run") and show you the before and after without saving it.

**Off switches when you want them.**

* One switch pauses all AI access to the site.
* You can turn off any single ability, for example "delete posts".
* The switches apply everywhere an AI app can reach the site.

**Easy to connect.**

* Paste your site's address into the AI app and sign in with your WordPress account. No passwords to copy, no config files.
* Claude has a one-click "Add to Claude" button on the TetherPress → Connect screen.
* Apps that cannot sign in this way can still connect with an application password (a "key").

**Built for ordinary sites.**

* Works on bare WordPress 6.9 and newer, on shared hosting.
* A Health check finds common hosting problems (for example a server that removes the sign-in header) and fixes most of them for you.
* Plugin packs for Yoast SEO, Rank Math, Slim SEO, Polylang, WooCommerce, Advanced Custom Fields and Kadence Blocks. A pack turns on only when its plugin is active, and every change it makes can be undone.

**Known limits**

* Undo cannot take back what already left your database: emails WooCommerce or another plugin sent, files left on disk, or data another plugin created while it was active.
* Advanced Custom Fields repeater and flexible content fields can be read, but not changed.
* TetherPress is tested on WordPress 6.9 and 7.2.

**No lock-in.**

TetherPress is free and open source (GPLv2 or later). There is no account, no licence key, no upsell and no phone-home.

TetherPress is built on the WordPress Abilities API (part of WordPress 6.9) and the official WordPress MCP Adapter.

Source code and issue tracker: https://github.com/asrafilll/tetherpress

The admin screens are a React app. The compiled JavaScript in the build/ folder is made from the readable source in the src-ui/ folder of the GitHub repository. To build it yourself, run npm ci and then npm run build.

== Installation ==

1. In your WordPress admin, go to Plugins → Add New and search for "TetherPress". Or upload the tetherpress zip under Plugins → Add New → Upload Plugin.
2. Activate TetherPress.
3. Open TetherPress in the admin menu and go to Connect.
4. Pick your AI app and follow the steps on screen. For most apps you paste your site's MCP address, which looks like https://example.com/wp-json/mcp/tetherpress, and then sign in with your WordPress account.
5. Ask the AI app something simple, like "What is the name of my WordPress site?", to check that it works.

If the connection fails, run the Health check from the TetherPress Home screen. It tests the things that usually go wrong and explains how to fix each one.

Step-by-step guides for each AI app are in the documentation: https://github.com/asrafilll/tetherpress/tree/main/docs/guide

== External services ==

TetherPress does not send data to any service of its own. It contacts other services only in these two cases:

* **Signing in an AI app (OAuth).** When an AI app asks to connect, it gives TetherPress a web address that describes the app (an OAuth client metadata document), for example on claude.ai. TetherPress downloads that document once to read the app's name and allowed sign-in addresses, and saves it for a while. Nothing about your site is sent in this request. The data belongs to the AI app you are connecting, and that app's terms and privacy policy apply. For Claude: https://www.anthropic.com/legal/consumer-terms and https://www.anthropic.com/legal/privacy
* **The "Add to Claude" button.** On the Connect screen, this button opens claude.ai in your browser. The link carries your site's name and its MCP address, so Claude can fill in the connector for you. Nothing is sent until you click the button. Claude's terms: https://www.anthropic.com/legal/consumer-terms and privacy policy: https://www.anthropic.com/legal/privacy

The Health check also calls your own site (a loopback request) to test whether sign-in headers reach WordPress. That request stays on your site.

== Frequently Asked Questions ==

= Which AI apps work with TetherPress? =

Any app that supports MCP servers. That includes Claude (web, desktop, phone and Claude Code), ChatGPT, Cursor, VS Code with GitHub Copilot, OpenAI Codex and Gemini CLI. Apps that can add a remote MCP server by URL connect directly. Apps that only run local MCP servers can connect through a small helper (@automattic/mcp-wordpress-remote) and an application password.

= Is my data sent anywhere? =

TetherPress itself sends nothing anywhere. There is no phone-home, no tracking and no account. Your site's content goes only to the AI app you connect, and only when that app asks for it. What the AI app does with that data is covered by that app's own privacy policy.

= Can I undo what the AI app did? =

Yes. Every change made through TetherPress is saved with its previous state. Open TetherPress → Activity, pick the change and choose "Undo this change". You can also ask the AI app to undo it. If someone edited the same item after the AI app did, TetherPress tells you before it undoes anything.

A few actions cannot be undone because there is nothing to put back, for example clearing a cache or sending an email through another plugin. Activity marks these "No undo".

= Can I stop the AI app from doing certain things? =

Yes. TetherPress → Abilities lists everything an AI app can do on your site. Turn off any ability you do not want used. To stop all AI access at once, turn off "AI access" under TetherPress → Settings. Your connections stay saved, so you can turn it back on later.

= Who can connect an AI app? =

You choose this under TetherPress → Settings → "Who can connect AI apps". An AI app gets the same rights as the person who connected it, so an editor's AI app cannot change settings that need an administrator.

= What if my host blocks it? =

Some hosts remove the sign-in header that AI apps send, or security plugins turn off application passwords. Run the Health check from the TetherPress Home screen. It finds these problems and shows the fix. For the removed header it can add one line to your .htaccess file for you, and remove it again if you want.

= Does it work on a site on my own computer? =

Apps that run on your computer, such as Claude Code, Cursor or VS Code, can reach a local site. Cloud apps, such as Claude on the web or ChatGPT, cannot reach a site that only runs on your computer. Use a site that is online, or a tunnel, for those.

= Does it work with page builders, SEO or translation plugins? =

Yes. Any plugin that registers abilities with the WordPress Abilities API works right away. For popular plugins that do not do this yet, TetherPress includes plugin packs. A pack turns on only when its plugin is active, and you can switch packs off under TetherPress → Settings → Plugin support.

= Does it cost anything? =

No. TetherPress is free and open source. You may need a paid plan with your AI app to use MCP connections, depending on the app.

= What happens when I delete the plugin? =

Connected apps are signed out. The change history, activity log and settings stay in the database, so reinstalling picks up where you left off. To remove them too, turn on "Remove all TetherPress data when I delete the plugin" under TetherPress → Settings → Advanced before you delete it. Your posts and pages stay as they are either way.

= Can I get a weekly summary by email? =

Yes. Turn on "Email me a weekly summary" under TetherPress → Settings → History. Every administrator then gets a short email on Monday morning with what each AI app changed, anything that failed, and what needs a look. No email is sent in a week without AI activity.

== Screenshots ==

1. Home: what needs your attention and the latest changes, each with an Undo button.
2. Connect an AI: pick your app, then copy the address or use "Add to Claude".
3. Sign-in page: the AI app asks to connect, and you allow it with your WordPress account.
4. Activity: every change an AI app made, newest first.
5. Change detail: before and after, with the Undo button.
6. Abilities: everything an AI app can do on your site, grouped, each with its own off switch.
7. Connected apps: the AI apps that can reach your site, and a way to disconnect each one.
8. Settings: pause all AI access and choose who can connect AI apps.
9. Health check: tests for common hosting problems, with a fix for each.

== Changelog ==

= 1.0.1 =
* Tested with WordPress 7.2.
* Safer database queries: table names go through WordPress's own placeholder.
* Readme: a new External services section explains the only two times TetherPress contacts another site.

= 1.0.0 =
* New: allow-all policy. Every ability is on by default, with no permission tiers or approval prompts.
* New: off switches. Pause all AI access, or turn off single abilities.
* New: change history with undo and redo for every change an AI app makes.
* New: sign in with your WordPress account (OAuth 2.1), including a one-click "Add to Claude" button.
* New: admin screens for Home, Connect, Activity, Abilities, Connected apps, Settings and Health check.
* New: Health check that finds common hosting problems and explains the fix.
* New: plugin packs for popular plugins, turned on only when their plugin is active.
* New: activity log of every AI call, with secrets removed.
* New: work with media, categories and tags, menus, site settings, comments, users, plugins and themes. Every change can be undone.
* New: edit one block of a page without rewriting the rest.
* New: weekly summary email for administrators, sent only when AI apps were busy.
* New: developer log of failed calls, for when someone is fixing a problem.
* Improved: the Abilities screen opens with each group closed, so it is easy to scan.
* Improved: when an AI app hits a problem, the message tells it what to do next.
* Fixed: the Health check no longer reports a failure when it simply could not test your site.
* Known limits: undo cannot take back emails other plugins sent, files left on disk, or data a plugin created while it was active. ACF repeater and flexible content fields are read-only.

= 0.1.0 =
* First development release: MCP server, off switches, change journal, undo and core post tools.

== Upgrade Notice ==

= 1.0.1 =
Works with WordPress 7.2. No changes to how you use it.

= 1.0.0 =
First stable release: sign in with your WordPress account, undo and redo from Activity, a Health check, plugin packs and an optional weekly summary email.
