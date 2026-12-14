#!/usr/bin/env node
/**
 * First-run walkthrough on a brand-new site with only the release zip installed
 * (TP_KEEP=1 bin/test-zip.sh), the way a non-technical administrator meets it:
 * plugin list → TetherPress menu → Connect an AI → sign-in page → Health check →
 * turn one thing off → pause AI access → undo from Activity. Between the screens it
 * runs real MCP sessions over HTTP, once with an app key (application password) and
 * once with OAuth: list tools, create a post, update one block, undo it.
 *
 * Usage: TP_URL=http://localhost:8896 [CHROME_PATH=/usr/bin/google-chrome] node bin/fresh-site.mjs
 * Output: design/screens/fresh-*.png, PASS/FAIL lines; exit code 1 on any FAIL.
 */
import { chromium } from 'playwright';
import { createHash, randomBytes } from 'node:crypto';
import { mkdirSync } from 'node:fs';

const BASE = ( process.env.TP_URL || 'http://localhost:8896' ).replace( /\/$/, '' );
const OUT = new URL( '../design/screens/', import.meta.url ).pathname;
const MCP = `${ BASE }/wp-json/mcp/tetherpress`;
const REDIRECT = 'http://127.0.0.1:33418/callback';
mkdirSync( OUT, { recursive: true } );

let failures = 0;
const check = ( ok, label, extra ) => {
	console.log( `${ ok ? 'PASS' : 'FAIL' }  ${ label }` );
	if ( ! ok ) {
		failures++;
		if ( extra !== undefined ) {
			console.log( '      ', ( typeof extra === 'string' ? extra : JSON.stringify( extra ) ).slice( 0, 700 ) );
		}
	}
};
const sleep = ( ms ) => new Promise( ( r ) => setTimeout( r, ms ) );
const b64url = ( buf ) => buf.toString( 'base64' ).replace( /\+/g, '-' ).replace( /\//g, '_' ).replace( /=+$/, '' );

// --- MCP over HTTP -------------------------------------------------------------
function mcpClient( auth, name ) {
	let session = null;
	let id = 0;
	const call = async ( method, params = {} ) => {
		const headers = { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream', Authorization: auth };
		if ( session ) {
			headers[ 'Mcp-Session-Id' ] = session;
		}
		const res = await fetch( MCP, { method: 'POST', headers, body: JSON.stringify( { jsonrpc: '2.0', id: ++id, method, params } ) } );
		session = res.headers.get( 'mcp-session-id' ) || session;
		const text = await res.text();
		let body;
		try {
			body = JSON.parse( text.includes( 'data:' ) ? text.split( '\n' ).filter( ( l ) => l.startsWith( 'data:' ) ).pop().slice( 5 ) : text );
		} catch {
			body = { _raw: text };
		}
		return { status: res.status, body };
	};
	const tool = async ( toolName, args = {} ) => {
		const r = await call( 'tools/call', { name: toolName, arguments: args } );
		const result = r.body.result || {};
		let data = result.structuredContent;
		if ( ! data && result.content?.[ 0 ]?.text ) {
			try {
				data = JSON.parse( result.content[ 0 ].text );
			} catch {
				data = { text: result.content[ 0 ].text };
			}
		}
		return { ...r, isError: !! result.isError || !! r.body.error, data: data || {}, text: result.content?.[ 0 ]?.text || r.body.error?.message || '' };
	};
	return {
		async start() {
			return call( 'initialize', { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name, version: '1.0' } } );
		},
		call,
		tool,
	};
}

/** The content round trip every AI app does first. */
async function contentSession( client, label ) {
	const init = await client.start();
	check( !! init.body.result?.serverInfo, `${ label }: initialize`, init.body );
	await client.call( 'notifications/initialized' );
	const tools = await client.call( 'tools/list' );
	const names = ( tools.body.result?.tools || [] ).map( ( t ) => t.name );
	check( names.includes( 'tetherpress-create-post' ) && names.includes( 'tetherpress-update-block' ) && names.includes( 'tetherpress-undo' ), `${ label }: tools/list has create-post, update-block, undo (${ names.length } tools)`, names );

	const created = await client.tool( 'tetherpress-create-post', {
		title: `Opening hours (${ label })`,
		content: '<!-- wp:heading --><h2 class="wp-block-heading">Opening hours</h2><!-- /wp:heading -->\n\n<!-- wp:paragraph --><p>Open every day from 8 to 5.</p><!-- /wp:paragraph -->',
		status: 'draft',
	} );
	const postId = created.data.id;
	check( ! created.isError && postId && created.data.change_id, `${ label }: create a post`, created.text );

	const blocks = await client.tool( 'tetherpress-get-blocks', { id: postId } );
	const para = ( blocks.data.blocks || [] ).find( ( b ) => b.name === 'core/paragraph' );
	check( ! blocks.isError && para, `${ label }: read the blocks`, blocks.text );

	const updated = await client.tool( 'tetherpress-update-block', { id: postId, block_id: para?.block_id, inner_html: '<p>Open every day from 7 to 6.</p>' } );
	check( ! updated.isError && updated.data.change_id, `${ label }: update one block`, updated.text );

	const read = await client.tool( 'tetherpress-get-post', { id: postId } );
	check( String( read.data.content || '' ).includes( 'from 7 to 6' ), `${ label }: the block change is saved`, read.text );

	const undo = await client.tool( 'tetherpress-undo', { change_id: updated.data.change_id } );
	check( ! undo.isError && undo.data.redo_id, `${ label }: undo the block change`, undo.text );
	const back = await client.tool( 'tetherpress-get-post', { id: postId } );
	check( String( back.data.content || '' ).includes( 'from 8 to 5' ), `${ label }: undo put the old text back`, back.text );

	// A second block edit stays, so Activity has something to undo by hand.
	const blocks2 = await client.tool( 'tetherpress-get-blocks', { id: postId } );
	const para2 = ( blocks2.data.blocks || [] ).find( ( b ) => b.name === 'core/paragraph' );
	const kept = await client.tool( 'tetherpress-update-block', { id: postId, block_id: para2?.block_id, inner_html: '<p>Open every day from 9 to 9.</p>' } );
	check( ! kept.isError, `${ label }: second block edit`, kept.text );

	// Errors tell the AI app what to do next.
	const missing = await client.tool( 'tetherpress-get-post', { id: 987654 } );
	check( missing.isError && /list-posts/.test( missing.text ), `${ label }: a missing post says how to find the right one`, missing.text );
	return { postId, keptChange: kept.data.change_id };
}

// --- Browser -------------------------------------------------------------------
const browser = await chromium.launch( { executablePath: process.env.CHROME_PATH || undefined } );
const ctx = await browser.newContext( { viewport: { width: 1440, height: 900 }, deviceScaleFactor: 1 } );
const page = await ctx.newPage();
const consoleErrors = [];
page.on( 'console', ( m ) => m.type() === 'error' && ! /127\.0\.0\.1:33418/.test( m.text() ) && consoleErrors.push( `${ page.url() }: ${ m.text() }` ) );
page.on( 'pageerror', ( e ) => consoleErrors.push( `${ page.url() }: ${ e.message }` ) );

async function shot( name, { full = true } = {} ) {
	await sleep( 300 );
	await page.screenshot( { path: `${ OUT }fresh-${ name }.png`, fullPage: full } );
	console.log( '      saved', `fresh-${ name }.png` );
}
async function settled() {
	await page.waitForLoadState( 'networkidle' );
	await page.waitForSelector( '#tetherpress-root main' );
	await page.waitForFunction( () => ! document.querySelector( '#tetherpress-root [aria-busy="true"]' ) );
	await sleep( 300 );
}
const api = ( path, method = 'GET', data ) => page.evaluate( ( [ p, m, d ] ) => window.wp.apiFetch( { path: '/tetherpress/v1/admin' + p, method: m, data: d } ), [ path, method, data ] );

// 1. Sign in and find the plugin.
await page.goto( `${ BASE }/wp-login.php` );
await page.fill( '#user_login', 'admin' );
await page.fill( '#user_pass', 'password' );
await page.click( '#wp-submit' );
await page.waitForLoadState( 'networkidle' );
await page.goto( `${ BASE }/wp-admin/plugins.php` );
check( await page.locator( 'tr[data-slug="tetherpress"].active' ).count() === 1, 'TetherPress is active on the Plugins screen' );
await shot( '01-plugins', { full: false } );

// 2. The menu opens Home.
await page.click( '#toplevel_page_tetherpress > a' );
await settled();
check( await page.locator( '#tetherpress-root main' ).isVisible() && page.url().includes( 'page=tetherpress' ), 'TetherPress menu opens Home' );
await shot( '02-home-first-run' );

// 3. Connect an AI.
await page.click( '#toplevel_page_tetherpress a:has-text("Connect an AI")' );
await settled();
await shot( '03-connect-choose' );
await page.click( '[role="radio"]:has-text("Other app")' ).catch( () => page.click( 'text=Other' ) );
await page.click( 'button:has-text("Continue with")' );
await settled();
await shot( '04-connect-other-app' );

// 4. An MCP client signs in with OAuth: register, then the consent page in the browser.
const prm = await ( await fetch( `${ BASE }/wp-json/tetherpress/v1/oauth/protected-resource` ) ).json();
const asUrl = prm.authorization_servers?.[ 0 ];
const as = await ( await fetch( asUrl.includes( 'wp-json' ) ? `${ asUrl }/.well-known/oauth-authorization-server` : `${ BASE }/.well-known/oauth-authorization-server` ) ).json().catch( () => ( {} ) );
const asMeta = as.authorization_endpoint ? as : await ( await fetch( `${ BASE }/wp-json/tetherpress/v1/oauth/authorization-server` ) ).json();
check( !! asMeta.authorization_endpoint, 'OAuth discovery finds the sign-in endpoints', asMeta );
const reg = await fetch( asMeta.registration_endpoint, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify( { client_name: 'Claude', redirect_uris: [ REDIRECT ], token_endpoint_auth_method: 'none', grant_types: [ 'authorization_code', 'refresh_token' ], response_types: [ 'code' ] } ) } );
const client = await reg.json();
check( reg.status === 201 && client.client_id, 'An AI app can register', client );

const verifier = b64url( randomBytes( 32 ) );
const challenge = b64url( createHash( 'sha256' ).update( verifier ).digest() );
const auth = new URL( asMeta.authorization_endpoint );
Object.entries( { response_type: 'code', client_id: client.client_id, redirect_uri: REDIRECT, code_challenge: challenge, code_challenge_method: 'S256', state: 'fresh', resource: MCP, scope: 'mcp' } ).forEach( ( [ k, v ] ) => auth.searchParams.set( k, v ) );
// The app's loopback address is not listening; read the code from the redirect itself.
let code = null;
page.on( 'request', ( req ) => {
	if ( req.url().startsWith( REDIRECT ) ) {
		code = new URL( req.url() ).searchParams.get( 'code' );
	}
} );
await page.goto( auth.toString() );
await page.waitForLoadState( 'networkidle' );
check( await page.locator( 'button:has-text("Allow")' ).count() > 0, 'The sign-in page asks to allow the app' );
await shot( '05-sign-in-consent' );
await page.click( 'button:has-text("Allow")' );
await page.waitForEvent( 'requestfailed', { timeout: 10000 } ).catch( () => {} );
await sleep( 500 );
check( !! code, 'Allow sends the app back with a code' );
const tokenRes = await fetch( asMeta.token_endpoint, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams( { grant_type: 'authorization_code', code, redirect_uri: REDIRECT, client_id: client.client_id, code_verifier: verifier, resource: MCP } ) } );
const token = await tokenRes.json();
check( tokenRes.status === 200 && token.access_token, 'The app gets an access token', token );

// 5. Real MCP session with OAuth.
const oauth = await contentSession( mcpClient( `Bearer ${ token.access_token }`, 'Claude' ), 'OAuth' );

// 6. App key from the Connect screen, then a real MCP session with it.
await page.goto( `${ BASE }/wp-admin/admin.php?page=tetherpress-connect#/connect/other` );
await settled();
await page.click( 'button:has-text("Use an app key instead")' ).catch( () => {} );
await sleep( 300 );
const keyName = page.locator( 'input[type="text"]' ).first();
if ( await keyName.count() ) {
	await keyName.fill( 'Cursor on my laptop' );
}
await page.click( 'button:has-text("Create key")' );
await page.waitForSelector( 'text=Key created' );
await shot( '06-connect-app-key' );
const created = await api( '/connections' );
const keyConn = ( created.items || [] ).find( ( c ) => c.type === 'app_password' || /Cursor/.test( c.label || c.client_name || '' ) );
check( !! keyConn, 'The new key shows up in Connected apps', created );
const keyText = await page.locator( 'code, pre' ).allInnerTexts();
const password = ( keyText.join( '\n' ).match( /[A-Za-z0-9]{4}(?: [A-Za-z0-9]{4}){5}/ ) || [] )[ 0 ];
check( !! password, 'The key is shown once so it can be copied' );
const basic = 'Basic ' + Buffer.from( `admin:${ password }` ).toString( 'base64' );
const keyed = await contentSession( mcpClient( basic, 'Cursor' ), 'App key' );

// 7. Health check.
await page.goto( `${ BASE }/wp-admin/admin.php?page=tetherpress#/health` );
await settled();
await page.click( 'button:has-text("Run again")' );
await page.waitForSelector( 'text=Checked again' ).catch( () => {} );
await settled();
await shot( '07-health' );

// 8. Turn one thing off, and the AI app is told.
await page.goto( `${ BASE }/wp-admin/admin.php?page=tetherpress-abilities#/abilities` );
await settled();
await shot( '08-abilities' );
await page.fill( 'input[type="search"]', 'trash' );
await sleep( 500 );
const trashSwitch = page.locator( 'main li button[role="switch"][aria-label="Delete posts and pages"]' );
const trashLabel = await trashSwitch.getAttribute( 'aria-label' );
await trashSwitch.click();
await page.waitForSelector( '[data-sonner-toast]:has-text("is off")', { timeout: 10000 } ).catch( () => {} );
await shot( '09-ability-off', { full: false } );
const abilities = await api( '/abilities' );
const deleteOff = abilities.groups.flatMap( ( g ) => g.abilities ).find( ( a ) => a.name === 'tetherpress/delete-post' );
check( deleteOff && ! deleteOff.enabled, 'The switch turns “Delete posts and pages” off', deleteOff );
const offClient = mcpClient( basic, 'Cursor' );
await offClient.start();
const refused = await offClient.tool( 'mcp-adapter-execute-ability', { ability_name: 'tetherpress/delete-post', parameters: { id: oauth.postId } } );
check( refused.isError && /turned off/i.test( refused.text ) && /TetherPress/.test( refused.text ), `Turning off “${ trashLabel }” refuses the call with a clear reason`, refused.text );
await trashSwitch.click();
await page.waitForSelector( '[data-sonner-toast]:has-text("is on")', { timeout: 10000 } ).catch( () => {} );

// 9. Pause AI access.
await page.goto( `${ BASE }/wp-admin/admin.php?page=tetherpress-settings#/settings` );
await settled();
await page.click( '#tetherpress-root [role="switch"][aria-labelledby="tp-enabled-label"]' );
await page.waitForSelector( 'text=AI access is paused' );
await shot( '10-paused', { full: false } );
const paused = await mcpClient( basic, 'Cursor' );
await paused.start();
const pausedCall = await paused.tool( 'tetherpress-site-info' );
check( pausedCall.isError && /paused/i.test( pausedCall.text ), 'While paused, the AI app is told access is paused', pausedCall.text );
await page.goto( `${ BASE }/wp-admin/admin.php?page=tetherpress#/` );
await settled();
await shot( '11-home-paused' );
await page.click( 'button:has-text("Turn back on")' );
await page.waitForSelector( 'text=back on' ).catch( () => {} );

// 10. Undo from Activity.
await page.goto( `${ BASE }/wp-admin/admin.php?page=tetherpress-activity#/activity` );
await settled();
await shot( '12-activity' );
await page.goto( `${ BASE }/wp-admin/admin.php?page=tetherpress-activity#/activity/${ keyed.keptChange }` );
await settled();
await shot( '13-change-detail' );
await page.click( 'button:has-text("Undo this change")' );
await page.waitForSelector( '[role="alertdialog"]' );
await shot( '14-undo-confirm', { full: false } );
await page.click( '[role="alertdialog"] button:has-text("Undo change")' );
await page.waitForSelector( 'text=Change undone.' );
await shot( '15-undone-toast', { full: false } );
const after = await mcpClient( basic, 'Cursor' );
await after.start();
const post = await after.tool( 'tetherpress-get-post', { id: keyed.postId } );
check( String( post.data.content || '' ).includes( 'from 8 to 5' ), 'Undo from Activity put the old text back', post.text );

await page.goto( `${ BASE }/wp-admin/admin.php?page=tetherpress#/` );
await settled();
await shot( '16-home-after' );
await page.goto( `${ BASE }/wp-admin/admin.php?page=tetherpress-apps#/apps` );
await settled();
await shot( '17-connected-apps' );

check( consoleErrors.length === 0, 'No JavaScript errors in the admin screens', consoleErrors );
await browser.close();
console.log( failures ? `\n${ failures } FAILED` : '\nALL PASS' );
process.exit( failures ? 1 : 0 );
