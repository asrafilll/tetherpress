# Architecture

## Request path

```
MCP client ──HTTP──▶ /wp-json/mcp/tetherpress  (mcp-adapter HttpTransport)
                        │
                        ├─ direct tool  tetherpress/*            ┐
                        └─ execute-ability → any public ability   ├─▶ WP_Ability::execute()
REST /wp-abilities/v1/…/run ─────────────────────────────────────┤      1. validate input
nested $ability->execute() ──────────────────────────────────────┘      2. permission_callback ◀── Gate (wrapped)
                                                                         3. wp_before_execute_ability ◀── Audit
                                                                         4. execute_callback ◀── Journal records before-state
                                                                         5. wp_after_execute_ability ◀── Audit done
```

## Gate (`src/Gate.php`)

- Hooks `wp_register_ability_args` at the latest priority and wraps every ability's `permission_callback`: the original check runs first, then TetherPress policy.
- Applies only to agent requests: application-password auth, the `/mcp/` route, `wp mcp-adapter serve` (STDIO), or the `tetherpress_is_agent_request` filter. People using wp-admin and plain WP-CLI commands are not affected.
- Policy is allow-all with off switches: the master switch (`tetherpress_enabled`) and the list of turned-off abilities. Risk tiers (read / write / manage, from annotations) are labels for the activity log and admin screen only; they never block.
- No side effects, because mcp-adapter checks permission more than once per call.

## Journal (`src/Journal.php`)

- Table `{prefix}tetherpress_changes`: one row per object touched, grouped by `change_set` (the `change_id` returned to the agent).
- Records before-state for posts (selected fields), metadata (raw stored values) and options (raw value and autoload).
- `undo(change_id)` checks every object can be restored, then restores in reverse order. Created posts go to the trash, never deleted.
- Known limit: undo is not transactional; if a restore fails halfway, earlier restores stay applied and the set stays marked not undone.

## Activity log

- `{prefix}tetherpress_audit`: ability, tier label, user, status (`started` → `done`), redacted and truncated input.

## Server (`src/Server.php`)

- Server id `tetherpress`, route `mcp/tetherpress`, created on `mcp_adapter_init`.
- Tools: the TetherPress core abilities plus mcp-adapter's discover / get-info / execute for everything else.
- The server description doubles as the MCP `instructions` sent at initialize.

## OAuth sign-in (`src/OAuth/`)

Lets any MCP client connect with "paste the link, press Allow". Built from the MCP authorization spec (2025-06-18) and RFCs 9728, 8414, 7591, 7636, 8707, 7009, plus Client ID Metadata Documents.

```
client ──POST /mcp/tetherpress──▶ 401  WWW-Authenticate: Bearer resource_metadata="<REST PRM URL>"
       ──GET  protected resource metadata ──▶ { resource: MCP URL, authorization_servers: [issuer] }
       ──GET  {issuer}/.well-known/openid-configuration (or RFC 8414 well-known) ──▶ AS metadata
       ──POST /oauth/register (public client) ──▶ client_id         (or client_id = https URL of a metadata document)
browser──GET  /oauth/authorize ──▶ wp-login if needed ──▶ consent page ──POST Allow (nonce)──▶ redirect_uri?code&state&iss
client ──POST /oauth/token (code + PKCE verifier + resource) ──▶ access 1 h + refresh 90 d
       ──POST /mcp/tetherpress  Authorization: Bearer … ──▶ runs as the user who pressed Allow
```

- **Routes** live under `tetherpress/v1/oauth/`: `protected-resource`, `authorization-server`, `.well-known/openid-configuration`, `.well-known/oauth-authorization-server`, `register`, `authorize`, `token`, `revoke`. REST works on hosts where `/.well-known/` does not, and with plain permalinks (`?rest_route=`).
- **Well-known paths** (`oauth-protected-resource` with and without the resource path, `oauth-authorization-server`, `openid-configuration`) are answered on `init` priority 1, before canonical redirects and 404 handling (`Discovery::intercept_well_known`). Paths with another plugin's resource suffix are left alone.
- **Issuer:** the REST base (`…/wp-json/tetherpress/v1/oauth`) with pretty permalinks; the site root with plain permalinks (RFC 8414 forbids a query in the issuer).
- **Audience:** tokens are bound to the MCP endpoint URL (`Discovery::mcp_url()`). `resource` values are compared after normalising scheme, trailing slash and permalink form.
- **Clients** (`Clients`): dynamic registration accepts public clients only (`token_endpoint_auth_method: none`); redirect URIs must be https, loopback http (any port at use time, RFC 8252) or an app scheme, never with a fragment. 20 registrations per IP per hour, at most 200 never-approved clients, and never-approved clients are deleted after 24 h (daily cron `tetherpress_oauth_cleanup`). An https `client_id` is fetched as a metadata document with `wp_safe_remote_get` (no redirects, 10 s, 64 KB), only after every resolved IP is public, cached 1 h, and it must name itself as `client_id`.
- **Consent page** (`Authorize`, `ConsentPage`): the client and redirect URI are verified before anything else; until then every problem is shown on the page and never redirected. Then: signed in (logged_in cookie, else wp-login and back) → AI access on (else Paused) → role allowed by `tetherpress_connect_role` (`editor` = `edit_others_posts`, `administrator` = `manage_options`, filter `tetherpress_can_connect`; else No rights) → Allow / Cancel with a nonce bound to the client and redirect URI. App-scheme redirects get a "connected, you can close this tab" page. The page has no external assets or scripts, sends `X-Frame-Options: DENY` and a strict CSP.
- **Tokens** (`Tokens`): opaque, only sha256 hashes stored in `{prefix}tetherpress_oauth_tokens`. Codes: transient, 60 s, single use, bound to client, redirect URI, PKCE challenge (S256 only), resource and user; a reused code revokes what it issued. Refresh rotates: the old row is marked rotated, and presenting a rotated refresh token revokes the whole grant. Revoking a refresh token ends the grant; revoking an access token ends that token.
- **Authentication** (`Auth`): `determine_current_user` (priority 30, after cookies and application passwords) reads `Authorization: Bearer` (also `REDIRECT_HTTP_AUTHORIZATION` and `getallheaders()`) only for `/mcp/…` and `/wp-abilities/…`, in both URL forms. Invalid tokens get 401 with `error="invalid_token"`. OAuth requests count as agent requests for the Gate (`tetherpress_is_agent_request`), and `tetherpress_audit_client` returns the app name for the activity log.
- **CORS:** OAuth routes (except the consent page), metadata and MCP answer `Access-Control-Allow-Origin: *` without credentials, allow `Authorization, Content-Type, Mcp-Session-Id, Mcp-Protocol-Version` and expose `WWW-Authenticate, Mcp-Session-Id`.
- **Connections** (`Connections`): `all()` lists live OAuth grants and application passwords named `TetherPress: …`; `create_key()` and `revoke()` back the Connected apps screen.

## Connect links (`src/Connect/Links.php`)

`Links::all( $mcp_url, $site_name )` returns, per client (claude, chatgpt, cursor, vscode, codex, gemini, claude-code, other): name, one-click URL only where the app documents a handler (Claude custom connector link, Cursor deeplink, VS Code `vscode:mcp/install`), a manual config, an app-key fallback config (`@automattic/mcp-wordpress-remote@0.5`), short steps, and `reachable` (false for cloud apps when the site is on localhost, `.local`, `.test` or a private IP). Filter: `tetherpress_connect_links`.

## Health check (`src/Health/Checks.php`)

`Checks::run( $fresh )` (cached 10 min) checks: REST API loopback, whether the `Authorization` header reaches PHP (loopback to `tetherpress/v1/health/auth-echo`, which only reports true/false), application passwords (and which plugin turns them off, found by reflecting on the filter callbacks), OAuth metadata at REST and `/.well-known/`, public reachability, permalinks, PHP/WordPress versions and TetherPress tables. A failed loopback is reported as "not checked", not as a failure. The same results appear in Tools › Site Health.

`Checks::fix( 'authorization_header' )` writes a `# BEGIN TetherPress` block at the top of `.htaccess` (Apache only) with `SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1` inside `<IfModule mod_setenvif.c>`; it never writes `CGIPassAuth`. `Checks::unfix()` removes it, and so does plugin deactivation. `fix( 'tables' )` recreates missing tables.

## Roadmap

1. Admin screens, designed in `design/tetherpress.lembar` (latest version of each row): Home (needs you + latest 10), Connect an AI, sign-in page, Activity, change detail, Abilities, Connected apps, Settings, Health check.
2. ~~OAuth 2.1 sign-in~~ (done, see above).
3. More core abilities: media, terms, menus, options (with protected-option denylist and secret masking), blocks (server-side parse/serialize with diff).
4. Packs (detected, optional): Kadence Blocks, Slim SEO / Yoast / Rank Math, Polylang / WPML, Meta Box / ACF, Imagify. One documented pack interface with contract tests.
5. Visual QA on the agent side (Playwright + axe-core) with short-lived wp-admin login.
