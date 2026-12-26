#!/usr/bin/env node
// End-to-end check of CordWP OAuth sign-in against a local wp-env site. No dependencies.
// Usage: TP_URL=http://localhost:8888 node bin/oauth-smoke.mjs
// Needs WP-CLI for state changes; defaults to wp-env. Override with TP_WP="wp --path=/srv/www".

import { execSync } from 'node:child_process';
import { createHash, randomBytes } from 'node:crypto';

// Slow WP-CLI calls between requests outlive Apache's keep-alive timeout, and fetch may then
// reuse a socket the server already closed. Retry once on that error; nothing reached PHP.
const rawFetch = globalThis.fetch;
globalThis.fetch = async (url, opts) => {
	try {
		return await rawFetch(url, opts);
	} catch (e) {
		if (e?.cause?.code === 'UND_ERR_SOCKET') return rawFetch(url, opts);
		throw e;
	}
};

const base = (process.env.TP_URL || 'http://localhost:8888').replace(/\/$/, '');
const WP = process.env.TP_WP || 'npx -y @wordpress/env@10 run cli wp';
const ADMIN = { user: process.env.TP_ADMIN_USER || 'admin', pass: process.env.TP_ADMIN_PASS || 'password' };
const SUB = { user: 'cordwp-smoke-subscriber', pass: 'cordwp-smoke-' + randomBytes(6).toString('hex') };
const mcpUrl = `${base}/wp-json/mcp/cordwp`;
const REDIRECT = 'http://127.0.0.1:33418/callback';

let failures = 0;
let passes = 0;

function check(cond, label, extra) {
	console.log(`${cond ? 'PASS' : 'FAIL'}  ${label}`);
	if (cond) passes++;
	else {
		failures++;
		if (extra !== undefined) console.log('      ', (typeof extra === 'string' ? extra : JSON.stringify(extra)).slice(0, 600));
	}
}

function wp(args) {
	return execSync(`${WP} ${args}`, { stdio: ['ignore', 'pipe', 'pipe'] }).toString();
}

const b64url = (buf) => buf.toString('base64').replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
function pkce() {
	const verifier = b64url(randomBytes(32));
	return { verifier, challenge: b64url(createHash('sha256').update(verifier).digest()) };
}

async function json(res) {
	const text = await res.text();
	try { return JSON.parse(text); } catch { return { _raw: text }; }
}

// --- cookies -----------------------------------------------------------------
function cookieJar() {
	const jar = new Map();
	return {
		add(res) {
			for (const c of res.headers.getSetCookie?.() || []) {
				const [pair] = c.split(';');
				const i = pair.indexOf('=');
				const name = pair.slice(0, i).trim();
				const value = pair.slice(i + 1).trim();
				if (/expires=Thu, 01 Jan 1970|max-age=0/i.test(c) || value === '' || value === '+') jar.delete(name);
				else jar.set(name, value);
			}
		},
		header() { return [...jar].map(([k, v]) => `${k}=${v}`).join('; '); },
		has(prefix) { return [...jar.keys()].some((k) => k.startsWith(prefix)); },
	};
}

async function login(user, pass) {
	const jar = cookieJar();
	const body = new URLSearchParams({ log: user, pwd: pass, 'wp-submit': 'Log In', testcookie: '1', redirect_to: `${base}/wp-admin/` });
	const res = await fetch(`${base}/wp-login.php`, {
		method: 'POST', redirect: 'manual', body,
		headers: { 'Content-Type': 'application/x-www-form-urlencoded', Cookie: 'wordpress_test_cookie=WP%20Cookie%20check' },
	});
	jar.add(res);
	return jar;
}

// --- OAuth helpers -----------------------------------------------------------
async function register(meta) {
	const res = await fetch(asMeta.registration_endpoint, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(meta) });
	return { status: res.status, body: await json(res) };
}

function authorizeUrl(params) {
	const u = new URL(asMeta.authorization_endpoint);
	for (const [k, v] of Object.entries(params)) if (v !== undefined) u.searchParams.set(k, v);
	return u.toString();
}

function hiddenFields(html) {
	const out = {};
	for (const m of html.matchAll(/<input type="hidden" name="([^"]+)" value="([^"]*)">/g)) {
		out[m[1]] = m[2].replace(/&amp;/g, '&').replace(/&quot;/g, '"').replace(/&#039;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>');
	}
	return out;
}

async function openConsent(jar, params) {
	const res = await fetch(authorizeUrl(params), { redirect: 'manual', headers: { Cookie: jar.header() } });
	return { status: res.status, location: res.headers.get('location'), html: await res.text(), headers: res.headers };
}

async function decide(jar, fields, decision) {
	const res = await fetch(asMeta.authorization_endpoint, {
		method: 'POST', redirect: 'manual',
		headers: { 'Content-Type': 'application/x-www-form-urlencoded', Cookie: jar.header() },
		body: new URLSearchParams({ ...fields, decision }),
	});
	return { status: res.status, location: res.headers.get('location'), html: await res.text() };
}

async function tokenRequest(params) {
	const res = await fetch(asMeta.token_endpoint, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams(params) });
	return { status: res.status, body: await json(res), headers: res.headers };
}

// Full browser flow: consent as admin, return { code, verifier }.
async function getCode(jar, clientId, redirectUri = REDIRECT) {
	const { verifier, challenge } = pkce();
	const state = b64url(randomBytes(8));
	const page = await openConsent(jar, { response_type: 'code', client_id: clientId, redirect_uri: redirectUri, code_challenge: challenge, code_challenge_method: 'S256', state, resource: mcpUrl, scope: 'mcp' });
	const allowed = await decide(jar, hiddenFields(page.html), 'allow');
	const loc = allowed.location ? new URL(allowed.location) : null;
	return { code: loc?.searchParams.get('code'), state, returnedState: loc?.searchParams.get('state'), iss: loc?.searchParams.get('iss'), verifier, page, allowed };
}

async function mcp(token, method, params = {}, session = null, url = mcpUrl) {
	const headers = { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream', Authorization: `Bearer ${token}` };
	if (session) headers['Mcp-Session-Id'] = session;
	const res = await fetch(url, { method: 'POST', headers, body: JSON.stringify({ jsonrpc: '2.0', id: 1, method, params }) });
	const text = await res.text();
	let body = {};
	try { body = JSON.parse(text.includes('data:') ? text.split('\n').filter((l) => l.startsWith('data:')).pop().slice(5) : text); } catch { body = { _raw: text }; }
	return { status: res.status, body, session: res.headers.get('mcp-session-id'), www: res.headers.get('www-authenticate') };
}

let asMeta;

async function main() {
	// 1. Unauthenticated MCP call -> 401 + WWW-Authenticate.
	const r401 = await fetch(mcpUrl, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{}}' });
	const www = r401.headers.get('www-authenticate') || '';
	check(r401.status === 401, `MCP without token answers 401 (got ${r401.status})`);
	const prmUrl = (www.match(/resource_metadata="([^"]+)"/) || [])[1];
	check(!!prmUrl && www.startsWith('Bearer'), 'WWW-Authenticate: Bearer resource_metadata=...', www);
	const abil401 = await fetch(`${base}/wp-json/wp-abilities/v1/abilities/cordwp/site-info/run`);
	check(abil401.status === 401 && /resource_metadata=/.test(abil401.headers.get('www-authenticate') || ''), 'Abilities REST without auth: 401 + WWW-Authenticate');

	// 2. Discovery.
	const prm = await json(await fetch(prmUrl));
	check(prm.resource === mcpUrl && prm.authorization_servers?.length === 1, 'protected resource metadata (REST)', prm);
	const wkPrm = await fetch(`${base}/.well-known/oauth-protected-resource`);
	check(wkPrm.status === 200 && (await json(wkPrm)).resource === mcpUrl, '/.well-known/oauth-protected-resource');
	const wkPrmSuffix = await fetch(`${base}/.well-known/oauth-protected-resource/wp-json/mcp/cordwp`);
	check(wkPrmSuffix.status === 200, '/.well-known/oauth-protected-resource/<resource path>');
	const issuer = prm.authorization_servers[0];
	const issuerPath = new URL(issuer).pathname;
	asMeta = await json(await fetch(`${issuer}/.well-known/openid-configuration`));
	check(asMeta.issuer === issuer && asMeta.code_challenge_methods_supported?.join() === 'S256', 'AS metadata at {issuer}/.well-known/openid-configuration (REST)', asMeta);
	const wkAs = await json(await fetch(`${base}/.well-known/oauth-authorization-server${issuerPath}`));
	check(wkAs.token_endpoint === asMeta.token_endpoint, 'AS metadata at /.well-known/oauth-authorization-server/<issuer path> (RFC 8414)');
	const wkRoot = await fetch(`${base}/.well-known/oauth-authorization-server`);
	check(wkRoot.status === 200, '/.well-known/oauth-authorization-server at root');
	const wkOidc = await fetch(`${base}/.well-known/openid-configuration`);
	check(wkOidc.status === 200, '/.well-known/openid-configuration at root');
	const notOurs = await fetch(`${base}/.well-known/oauth-protected-resource/wp-json/mcp/someone-else`, { redirect: 'manual' });
	check(notOurs.status !== 200 || !(await notOurs.text()).includes('authorization_servers'), 'well-known for another resource path is not answered as ours');

	// CORS preflight.
	const pre = await fetch(asMeta.token_endpoint, { method: 'OPTIONS', headers: { Origin: 'https://app.example', 'Access-Control-Request-Method': 'POST', 'Access-Control-Request-Headers': 'content-type' } });
	check(pre.status < 300 && pre.headers.get('access-control-allow-origin') === '*', `CORS preflight on token endpoint (status ${pre.status})`);
	const preMcp = await fetch(mcpUrl, { method: 'OPTIONS', headers: { Origin: 'https://app.example', 'Access-Control-Request-Method': 'POST', 'Access-Control-Request-Headers': 'authorization, mcp-session-id' } });
	check(preMcp.headers.get('access-control-allow-origin') === '*' && /Mcp-Session-Id/i.test(preMcp.headers.get('access-control-allow-headers') || ''), 'CORS preflight on MCP endpoint allows Mcp-Session-Id');
	check(/WWW-Authenticate/i.test(r401.headers.get('access-control-expose-headers') || ''), 'CORS exposes WWW-Authenticate');

	// 3. Dynamic client registration.
	const reg = await register({ client_name: 'Smoke Test App', redirect_uris: [REDIRECT], token_endpoint_auth_method: 'none', grant_types: ['authorization_code', 'refresh_token'], response_types: ['code'] });
	check(reg.status === 201 && reg.body.client_id, 'register public client (201)', reg);
	const clientId = reg.body.client_id;
	const badReg = await register({ client_name: 'Bad', redirect_uris: ['http://evil.example/cb'] });
	check(badReg.status === 400 && badReg.body.error === 'invalid_redirect_uri', 'register refuses non-loopback http redirect', badReg);
	const fragReg = await register({ client_name: 'Bad', redirect_uris: ['https://app.example/cb#x'] });
	check(fragReg.status === 400, 'register refuses redirect with #fragment', fragReg);
	const secretReg = await register({ client_name: 'Bad', redirect_uris: [REDIRECT], token_endpoint_auth_method: 'client_secret_basic' });
	check(secretReg.status === 400 && secretReg.body.error === 'invalid_client_metadata', 'register refuses confidential clients', secretReg);

	// 4. Not signed in -> wp-login, then back.
	const anon = await openConsent(cookieJar(), { response_type: 'code', client_id: clientId, redirect_uri: REDIRECT, code_challenge: pkce().challenge, code_challenge_method: 'S256' });
	check(anon.status === 302 && /wp-login\.php\?redirect_to=/.test(anon.location || ''), 'consent page sends signed-out users to wp-login', anon.location);

	const admin = await login(ADMIN.user, ADMIN.pass);
	check(admin.has('wordpress_logged_in_'), 'admin logs in to wp-login.php');

	// 5. Bad requests are refused without redirecting.
	const badRedirect = await openConsent(admin, { response_type: 'code', client_id: clientId, redirect_uri: 'https://evil.example/cb', code_challenge: pkce().challenge, code_challenge_method: 'S256' });
	check(badRedirect.status === 400 && !badRedirect.location && /can’t be used/.test(badRedirect.html), 'unregistered redirect_uri: error page, no redirect', { status: badRedirect.status, location: badRedirect.location });
	const otherPort = await openConsent(admin, { response_type: 'code', client_id: clientId, redirect_uri: 'http://127.0.0.1:5999/callback', code_challenge: pkce().challenge, code_challenge_method: 'S256' });
	check(otherPort.status === 200 && /wants to work on/.test(otherPort.html), 'loopback redirect on another port is accepted (RFC 8252)');
	const unknown = await openConsent(admin, { response_type: 'code', client_id: 'cordwp_doesnotexist', redirect_uri: REDIRECT, code_challenge: pkce().challenge, code_challenge_method: 'S256' });
	check(unknown.status === 400 && !unknown.location, 'unknown client_id: error page, no redirect');
	const noPkce = await openConsent(admin, { response_type: 'code', client_id: clientId, redirect_uri: REDIRECT, state: 'xyz' });
	const noPkceLoc = noPkce.location ? new URL(noPkce.location) : null;
	check(noPkce.status === 302 && noPkceLoc?.searchParams.get('error') === 'invalid_request' && noPkceLoc?.searchParams.get('state') === 'xyz', 'missing PKCE: redirect with error=invalid_request', noPkce.location);
	const plain = await openConsent(admin, { response_type: 'code', client_id: clientId, redirect_uri: REDIRECT, code_challenge: pkce().challenge, code_challenge_method: 'plain' });
	check(new URL(plain.location || 'http://x').searchParams.get('error') === 'invalid_request', 'PKCE plain method refused');

	// 6. Consent page and Cancel.
	const { challenge } = pkce();
	const consent = await openConsent(admin, { response_type: 'code', client_id: clientId, redirect_uri: REDIRECT, code_challenge: challenge, code_challenge_method: 'S256', state: 's1', resource: mcpUrl });
	check(consent.status === 200 && /Smoke Test App wants to work on/.test(consent.html) && /Secured by CordWP/.test(consent.html), 'consent page shows app and site');
	check(consent.headers.get('x-frame-options') === 'DENY' && /frame-ancestors 'none'/.test(consent.headers.get('content-security-policy') || ''), 'consent page cannot be framed');
	check(!/fonts\.googleapis|cdn\.|<script/i.test(consent.html), 'consent page loads nothing external and runs no script');
	const fields = hiddenFields(consent.html);
	check(!!fields.cordwp_consent_nonce, 'consent form carries a nonce');
	const forged = await decide(admin, { ...fields, cordwp_consent_nonce: 'bad' }, 'allow');
	check(forged.status === 400 && !forged.location, 'POST with a bad nonce is refused, no redirect');
	const cancel = await decide(admin, fields, 'cancel');
	check(new URL(cancel.location || 'http://x').searchParams.get('error') === 'access_denied', 'Cancel redirects with error=access_denied', cancel.location);

	// 7. Allow -> code -> tokens (wrong PKCE verifier first).
	const flow = await getCode(admin, clientId);
	check(flow.allowed.status === 302 && !!flow.code && flow.returnedState === flow.state, 'Allow redirects to the app with code and state', flow.allowed.location);
	check(flow.iss === issuer, 'redirect carries iss (RFC 9207)');
	const wrongPkce = await tokenRequest({ grant_type: 'authorization_code', code: flow.code, client_id: clientId, redirect_uri: REDIRECT, code_verifier: pkce().verifier, resource: mcpUrl });
	check(wrongPkce.status === 400 && wrongPkce.body.error === 'invalid_grant', 'wrong PKCE verifier refused', wrongPkce.body);
	const wrongClient = await tokenRequest({ grant_type: 'authorization_code', code: flow.code, client_id: 'cordwp_other', redirect_uri: REDIRECT, code_verifier: flow.verifier });
	check(wrongClient.status >= 400, 'code cannot be used by another client');
	const tok = await tokenRequest({ grant_type: 'authorization_code', code: flow.code, client_id: clientId, redirect_uri: REDIRECT, code_verifier: flow.verifier, resource: mcpUrl });
	check(tok.status === 200 && tok.body.access_token && tok.body.refresh_token && tok.body.token_type === 'Bearer' && tok.body.expires_in === 3600, 'code exchange returns access + refresh tokens', tok.body);
	check(/no-store/.test(tok.headers.get('cache-control') || ''), 'token response is Cache-Control: no-store');

	// 8. Use the token.
	const init = await mcp(tok.body.access_token, 'initialize', { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'oauth-smoke', version: '0' } });
	check(init.status === 200 && init.body.result?.serverInfo?.name === 'CordWP', 'MCP initialize with Bearer token', init.body);
	const call = await mcp(tok.body.access_token, 'tools/call', { name: 'cordwp-site-info', arguments: {} }, init.session);
	const callText = (call.body.result?.content || []).map((c) => c.text || '').join('');
	check(call.status === 200 && !call.body.result?.isError && /cordwp/.test(callText), 'tools/call cordwp-site-info with Bearer token', call.body);
	const viaQuery = await mcp(tok.body.access_token, 'initialize', { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'oauth-smoke', version: '0' } }, null, `${base}/?rest_route=/mcp/cordwp`);
	check(viaQuery.status === 200, 'Bearer works on the ?rest_route= form');
	const abilities = await fetch(`${base}/wp-json/wp-abilities/v1/abilities/cordwp/site-info/run`, { headers: { Authorization: `Bearer ${tok.body.access_token}` } });
	check(abilities.status === 200, `Bearer works on the Abilities REST API (status ${abilities.status})`);
	const bogus = await mcp('cordwp_a_' + 'f'.repeat(64), 'initialize');
	check(bogus.status === 401 && /error="invalid_token"/.test(bogus.www || ''), 'invalid token: 401 with error="invalid_token"', bogus.www);
	const otherRoute = await fetch(`${base}/wp-json/wp/v2/users/me`, { headers: { Authorization: `Bearer ${tok.body.access_token}` } });
	check(otherRoute.status === 401, 'token is not accepted outside MCP and Abilities routes');
	const reused = await tokenRequest({ grant_type: 'authorization_code', code: flow.code, client_id: clientId, redirect_uri: REDIRECT, code_verifier: flow.verifier });
	check(reused.status === 400, 'a code works only once');
	const afterReuse = await mcp(tok.body.access_token, 'initialize', { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'x', version: '0' } });
	check(afterReuse.status === 401, 'reusing a code revokes the tokens it issued');

	// 8b. Two exchanges of one code at the same moment: at most one gets tokens, and none stay valid.
	const raceFlow = await getCode(admin, clientId);
	const raceParams = { grant_type: 'authorization_code', code: raceFlow.code, client_id: clientId, redirect_uri: REDIRECT, code_verifier: raceFlow.verifier, resource: mcpUrl };
	const race = await Promise.all([tokenRequest(raceParams), tokenRequest(raceParams), tokenRequest(raceParams)]);
	const winners = race.filter((r) => r.status === 200);
	check(winners.length <= 1 && race.filter((r) => r.status === 400).length >= 2, 'concurrent exchanges of one code: only one can win', race.map((r) => r.status));
	for (const w of winners) {
		const still = await mcp(w.body.access_token, 'initialize', { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'x', version: '0' } });
		check(still.status === 401, 'a replayed code revokes the tokens the winning exchange got');
	}

	// 9. Refresh with rotation; reuse of an old refresh token ends the whole grant.
	const flow2 = await getCode(admin, clientId);
	const t2 = (await tokenRequest({ grant_type: 'authorization_code', code: flow2.code, client_id: clientId, redirect_uri: REDIRECT, code_verifier: flow2.verifier, resource: mcpUrl })).body;
	const r1 = await tokenRequest({ grant_type: 'refresh_token', refresh_token: t2.refresh_token, client_id: clientId, resource: mcpUrl });
	check(r1.status === 200 && r1.body.refresh_token && r1.body.refresh_token !== t2.refresh_token, 'refresh returns a new refresh token (rotation)', r1.body);
	const newWorks = await mcp(r1.body.access_token, 'initialize', { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'x', version: '0' } });
	check(newWorks.status === 200, 'refreshed access token works');
	const oldAccess = await mcp(t2.access_token, 'initialize');
	check(oldAccess.status === 401, 'old access token stops working after rotation');
	const replay = await tokenRequest({ grant_type: 'refresh_token', refresh_token: t2.refresh_token, client_id: clientId });
	check(replay.status === 400 && replay.body.error === 'invalid_grant', 'old refresh token is refused');
	const grantGone = await mcp(r1.body.access_token, 'initialize');
	check(grantGone.status === 401, 'reusing a rotated refresh token revokes the whole grant (new access token dead)');
	const grantGone2 = await tokenRequest({ grant_type: 'refresh_token', refresh_token: r1.body.refresh_token, client_id: clientId });
	check(grantGone2.status === 400, 'reusing a rotated refresh token revokes the whole grant (new refresh token dead)');

	// 10. Revocation endpoint.
	const flow3 = await getCode(admin, clientId);
	const t3 = (await tokenRequest({ grant_type: 'authorization_code', code: flow3.code, client_id: clientId, redirect_uri: REDIRECT, code_verifier: flow3.verifier })).body;
	const conns = JSON.parse(wp(`eval 'echo wp_json_encode( \\CordWP\\OAuth\\Connections::all() );'`).trim().split('\n').pop());
	const mine = conns.find((c) => c.type === 'oauth' && c.client_name === 'Smoke Test App');
	check(!!mine && mine.user_name && mine.id.startsWith('oauth:'), 'Connections::all() lists the OAuth grant', conns.slice(0, 3));
	const rev = await fetch(asMeta.revocation_endpoint, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ token: t3.refresh_token, client_id: clientId }) });
	check(rev.status === 200, 'revocation endpoint answers 200');
	const afterRevoke = await mcp(t3.access_token, 'initialize');
	check(afterRevoke.status === 401, 'revoking the refresh token ends the access token too');
	const revUnknown = await fetch(asMeta.revocation_endpoint, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ token: 'nonsense', client_id: clientId }) });
	check(revUnknown.status === 200, 'revoking an unknown token still answers 200 (RFC 7009)');

	// Connections::revoke and app keys.
	const flow4 = await getCode(admin, clientId);
	const t4 = (await tokenRequest({ grant_type: 'authorization_code', code: flow4.code, client_id: clientId, redirect_uri: REDIRECT, code_verifier: flow4.verifier })).body;
	const keyOut = wp(`eval '$k = \\CordWP\\OAuth\\Connections::create_key( 1, "Smoke key" ); $all = \\CordWP\\OAuth\\Connections::all(); $g = array_values( array_filter( $all, fn( $c ) => "oauth" === $c["type"] ) ); echo wp_json_encode( array( "key" => $k, "has_key" => (bool) array_filter( $all, fn( $c ) => $c["id"] === $k["id"] ), "revoked_key" => \\CordWP\\OAuth\\Connections::revoke( $k["id"] ), "revoked_grant" => \\CordWP\\OAuth\\Connections::revoke( $g[0]["id"] ) ) );'`).trim().split('\n').pop();
	const keyRes = JSON.parse(keyOut);
	check(keyRes.key.password && keyRes.key.id.startsWith('key:1:') && keyRes.has_key, 'Connections::create_key() makes a "CordWP: " app key that all() lists', keyRes);
	check(keyRes.revoked_key === true && keyRes.revoked_grant === true, 'Connections::revoke() ends a key and a grant', keyRes);
	const afterConnRevoke = await mcp(t4.access_token, 'initialize');
	check(afterConnRevoke.status === 401, 'token of a revoked connection stops working');

	// 11. App-scheme redirect shows the Done page.
	const appReg = await register({ client_name: 'Desk App', redirect_uris: ['cordwp-smoke://oauth/callback'] });
	const appFlow = await getCode(admin, appReg.body.client_id, 'cordwp-smoke://oauth/callback');
	check(appFlow.allowed.status === 200 && /Desk App is connected/.test(appFlow.allowed.html) && /cordwp-smoke:\/\/oauth\/callback\?code=/.test(appFlow.allowed.html), 'app-scheme redirect shows "connected, you can close this tab"', appFlow.allowed.html.slice(0, 300));

	// 12. Paused.
	wp('option update cordwp_enabled 0');
	try {
		const paused = await openConsent(admin, { response_type: 'code', client_id: clientId, redirect_uri: REDIRECT, code_challenge: pkce().challenge, code_challenge_method: 'S256' });
		check(paused.status === 403 && /AI access is paused/.test(paused.html), 'paused site shows the Paused state', paused.status);
	} finally {
		wp('option update cordwp_enabled 1');
	}

	// 13. Subscriber has no rights.
	try { wp(`user delete ${SUB.user} --yes`); } catch { /* not there */ }
	wp(`user create ${SUB.user} ${SUB.user}@example.com --role=subscriber --user_pass=${SUB.pass}`);
	try {
		const sub = await login(SUB.user, SUB.pass);
		const noRights = await openConsent(sub, { response_type: 'code', client_id: clientId, redirect_uri: REDIRECT, code_challenge: pkce().challenge, code_challenge_method: 'S256' });
		check(noRights.status === 403 && /can’t connect AI apps/.test(noRights.html) && /Editor/.test(noRights.html), 'subscriber sees the No rights state', noRights.status);
		wp('option update cordwp_connect_role administrator');
		wp(`user set-role ${SUB.user} editor`);
		const editor = await openConsent(sub, { response_type: 'code', client_id: clientId, redirect_uri: REDIRECT, code_challenge: pkce().challenge, code_challenge_method: 'S256' });
		check(editor.status === 403 && /Administrator role/.test(editor.html), 'editor is refused when only administrators may connect');
		wp('option delete cordwp_connect_role');
		const editorOk = await openConsent(sub, { response_type: 'code', client_id: clientId, redirect_uri: REDIRECT, code_challenge: pkce().challenge, code_challenge_method: 'S256' });
		check(editorOk.status === 200 && /wants to work on/.test(editorOk.html), 'editor may connect by default');
	} finally {
		try { wp('option delete cordwp_connect_role'); } catch { /* fine */ }
		wp(`user delete ${SUB.user} --yes`);
	}

	// 14. Application passwords still work.
	if (process.env.TP_PASS) {
		const basic = 'Basic ' + Buffer.from(`${process.env.TP_USER || 'admin'}:${process.env.TP_PASS}`).toString('base64');
		const res = await fetch(mcpUrl, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream', Authorization: basic }, body: JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'initialize', params: { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'x', version: '0' } } }) });
		check(res.status === 200, 'application-password (Basic) auth still works on MCP');
	}
}

main()
	.catch((e) => { console.error(e); failures++; })
	.finally(() => {
		console.log(failures ? `\nOAuth: ${passes} passed, ${failures} failed` : `\nOAuth: all ${passes} checks passed`);
		process.exit(failures ? 1 : 0);
	});
