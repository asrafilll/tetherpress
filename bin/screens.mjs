#!/usr/bin/env node
/**
 * Screenshots every TetherPress admin screen and state for comparison with
 * design/exports/v2. Run against a seeded local site (bin/demo/seed.sh).
 *
 * Usage: TP_URL=http://localhost:8894 [CHROME_PATH=...] node bin/screens.mjs [name-filter]
 * Output: design/screens/*.png
 *
 * Some states change data (undo, turn all off, disconnect), so shots run in order.
 */
import { chromium } from 'playwright';
import { execSync } from 'node:child_process';
import { mkdirSync } from 'node:fs';

const BASE = ( process.env.TP_URL || 'http://localhost:8894' ).replace( /\/$/, '' );
const OUT = new URL( '../design/screens/', import.meta.url ).pathname;
const only = process.argv[ 2 ] || '';
mkdirSync( OUT, { recursive: true } );

// WP-CLI in the wp-env container. Failures (like deleting a value that is not there) are ignored.
const wp = ( cmd ) => {
	try {
		return execSync( `npx -y @wordpress/env@10 run cli -- wp ${ cmd }`, { stdio: [ 'ignore', 'pipe', 'ignore' ] } ).toString().trim();
	} catch {
		return '';
	}
};
const sleep = ( ms ) => new Promise( ( r ) => setTimeout( r, ms ) );

const browser = await chromium.launch( { executablePath: process.env.CHROME_PATH || undefined } );
const errors = [];
let expectErrors = false; // The error-state shot answers with a 500 on purpose.

async function session( user, viewport = { width: 1440, height: 900 } ) {
	const ctx = await browser.newContext( { viewport, deviceScaleFactor: 1 } );
	const page = await ctx.newPage();
	page.on( 'console', ( m ) => m.type() === 'error' && ! expectErrors && errors.push( `${ page.url() }: ${ m.text() }` ) );
	page.on( 'pageerror', ( e ) => errors.push( `${ page.url() }: ${ e.message }` ) );
	await page.goto( `${ BASE }/wp-login.php` );
	await page.fill( '#user_login', user );
	await page.fill( '#user_pass', 'password' );
	await page.click( '#wp-submit' );
	await page.waitForLoadState( 'networkidle' );
	return page;
}

async function go( page, route, slug = 'tetherpress' ) {
	// A fresh load every time, so data is fetched again and no toast carries over.
	await page.goto( 'about:blank' );
	await page.goto( `${ BASE }/wp-admin/admin.php?page=${ slug }#${ route }` );
	await page.waitForLoadState( 'networkidle' );
	await page.waitForSelector( '#tetherpress-root main' );
	await page.waitForFunction( () => ! document.querySelector( '#tetherpress-root [aria-busy="true"]' ) );
	await sleep( 350 );
}

async function shot( page, name, { full = true } = {} ) {
	if ( only && ! name.includes( only ) ) {
		return;
	}
	await sleep( 250 );
	await page.screenshot( { path: `${ OUT }${ name }.png`, fullPage: full } );
	console.log( 'saved', name );
}

const api = ( page, path, method = 'GET', data ) => page.evaluate( ( [ p, m, d ] ) => window.wp.apiFetch( { path: '/tetherpress/v1/admin' + p, method: m, data: d } ), [ path, method, data ] );

// --- Admin -------------------------------------------------------------------
wp( 'user meta delete 1 tetherpress_dismissed_todos' );
let page = await session( 'admin' );

await go( page, '/' );
await shot( page, '01-home' );

await go( page, '/activity' );
await shot( page, '04-activity' );

// Keyboard focus is visible.
await page.keyboard.press( 'Tab' );
for ( let i = 0; i < 40; i++ ) {
	const inApp = await page.evaluate( () => !! document.activeElement?.closest( '#tetherpress-root main' ) );
	if ( inApp ) {
		break;
	}
	await page.keyboard.press( 'Tab' );
}
await page.keyboard.press( 'Tab' );
await shot( page, '04-activity-focus-visible', { full: false } );

await page.fill( 'input[type="search"]', 'harga kopi zzz' );
await sleep( 900 );
await page.waitForLoadState( 'networkidle' );
await shot( page, '04-activity-no-results' );

// Loading skeleton and error state.
await page.route( '**/tetherpress/v1/admin/changes**', async ( route ) => {
	await sleep( 4000 );
	await route.continue().catch( () => {} );
} );
await page.goto( `${ BASE }/wp-admin/admin.php?page=tetherpress-activity#/activity` );
await page.waitForSelector( '#tetherpress-root [aria-busy="true"]' );
await shot( page, '04-activity-loading', { full: false } );
await page.unroute( '**/tetherpress/v1/admin/changes**', { behavior: 'ignoreErrors' } );
expectErrors = true;
await page.route( '**/tetherpress/v1/admin/changes**', ( route ) => route.fulfill( { status: 500, contentType: 'application/json', body: JSON.stringify( { code: 'internal_server_error', message: 'The database didn’t answer in time. Try again in a minute.' } ) } ) );
await page.goto( 'about:blank' );
await page.goto( `${ BASE }/wp-admin/admin.php?page=tetherpress-activity#/activity` );
await page.waitForSelector( '[role="alert"]' );
await shot( page, '04-activity-error', { full: false } );
expectErrors = false;
await page.unroute( '**/tetherpress/v1/admin/changes**' );

// Change detail: About us (clean), Menu & Harga (edited since), a failure.
const list = await api( page, '/changes?range=all&per_page=25' );
const about = list.items.find( ( i ) => i.title.includes( 'About us' ) );
const menu = list.items.find( ( i ) => i.title.includes( 'Menu & Harga' ) );
const failed = list.items.find( ( i ) => i.kind === 'failed' );
const noUndo = list.items.find( ( i ) => i.kind === 'no_undo' );

await go( page, `/activity/${ menu.id }` );
await shot( page, '05-change-detail-edited-since' );
await go( page, `/activity/${ failed.id }` );
await shot( page, '05-change-detail-failed' );
await go( page, `/activity/${ noUndo.id }` );
await shot( page, '05-change-detail-no-undo' );

await go( page, `/activity/${ about.id }` );
await shot( page, '05-change-detail' );
await page.click( 'text=Switch to side by side' );
await shot( page, '05-change-detail-side-by-side' );
await page.click( 'text=Switch to one view' );
await page.click( 'button:has-text("Undo this change")' );
await page.waitForSelector( '[role="alertdialog"]' );
await shot( page, '05-change-detail-undo-confirm', { full: false } );
await page.click( '[role="alertdialog"] button:has-text("Undo change")' );
await page.waitForSelector( 'text=Change undone.' );
await page.waitForLoadState( 'networkidle' );
await sleep( 400 );
await shot( page, '05-change-detail-undone-toast', { full: false } );

// Abilities.
wp( 'option delete tetherpress_known_abilities' );
await go( page, '/abilities' );
await shot( page, '06-abilities' );
// Groups start closed; one opens on click, and search opens every group with a match.
await page.locator( 'main section h2 button' ).first().click();
await shot( page, '06-abilities-group-open' );
await page.fill( 'input[type="search"]', 'order' );
await sleep( 300 );
await shot( page, '06-abilities-search' );
await page.fill( 'input[type="search"]', '' );
await page.click( 'button:has-text("Open all groups")' );
await shot( page, '06-abilities-all-open' );
wp( `eval 'update_option( "tetherpress_known_abilities", array_values( array_filter( array_map( fn( $a ) => $a->get_name(), wp_get_abilities() ), fn( $n ) => ! str_starts_with( $n, "yoast/" ) ) ) );'` );
await go( page, '/abilities' );
await shot( page, '06-abilities-new-plugin-found' );
await page.click( 'button:has-text("Dismiss")' );
await page.fill( 'input[type="search"]', 'hapus semua pesanan' );
await shot( page, '06-abilities-no-results' );
await page.fill( 'input[type="search"]', '' );
await page.click( 'button:has-text("Turn all off")' );
await page.waitForSelector( '[role="alertdialog"]' );
await shot( page, '06-abilities-turn-all-off-confirm', { full: false } );
await page.click( '[role="alertdialog"] button:has-text("Turn all off")' );
await page.waitForSelector( 'text=All abilities are off' );
await sleep( 300 );
await shot( page, '06-abilities-all-off' );
await page.click( 'button:has-text("Turn all on")' );
await page.waitForSelector( 'text=Everything is on again.' );
// One switch off, so a group shows "x of y on".
wp( `option update tetherpress_disabled_abilities '["woocommerce/refund-order","woocommerce/delete-product"]' --format=json` );

// Connected apps.
await go( page, '/apps' );
await shot( page, '07-connected-apps' );
await page.locator( 'li', { hasText: 'Cursor' } ).locator( 'button:has-text("Disconnect")' ).click();
await page.waitForSelector( '[role="alertdialog"]' );
await shot( page, '07-connected-apps-disconnect-confirm', { full: false } );
await page.click( '[role="alertdialog"] button:has-text("Cancel")' );

// Settings.
await go( page, '/settings' );
await shot( page, '08-settings-general' );
await page.click( 'button[role="combobox"]' );
await page.waitForSelector( '[role="listbox"]' );
await shot( page, '08-settings-select-open', { full: false } );
await page.click( '[role="option"]:has-text("Administrators only")' );
await page.waitForSelector( 'text=Only administrators can connect' );
await page.click( 'button[role="combobox"]' );
await page.click( '[role="option"]:has-text("Administrators and Editors")' );
await page.waitForSelector( 'text=Editors can now connect AI apps' );
await shot( page, '08-settings-general-toast', { full: false } );
await go( page, '/settings/history' );
await shot( page, '08-settings-history' );
await page.click( 'button:has-text("Delete history")' );
await page.waitForSelector( '[role="alertdialog"]' );
await shot( page, '08-settings-history-delete-confirm', { full: false } );
await page.click( '[role="alertdialog"] button:has-text("Cancel")' );
await go( page, '/settings/plugins' );
await shot( page, '08-settings-plugin-support' );
await go( page, '/settings/advanced' );
await shot( page, '08-settings-advanced' );

// Health check.
await go( page, '/health' );
await page.click( 'button:has-text("Run again")' );
await page.waitForSelector( 'text=Checked again' );
await shot( page, '09-health' );

// Connect: choose, one-click (Claude), connected, steps (ChatGPT), app key.
await go( page, '/connect', 'tetherpress-connect' );
await shot( page, '02-connect-choose-app' );
await go( page, '/connect/claude', 'tetherpress-connect' );
await shot( page, '02-connect-claude' );
await sleep( 3500 );
wp( 'user application-password create admin "TetherPress: Claude (sign-in)" --porcelain' );
await page.waitForSelector( 'text=Claude is connected', { timeout: 20000 } );
await sleep( 300 );
await shot( page, '02-connect-connected', { full: false } );
await go( page, '/connect/chatgpt', 'tetherpress-connect' );
await shot( page, '02-connect-chatgpt-steps' );
await go( page, '/connect/other', 'tetherpress-connect' );
await page.click( 'button:has-text("Use an app key instead")' );
await shot( page, '02-connect-another-app' );
await page.fill( '#tp-key-name', 'Zed editor on my laptop' );
await page.click( 'button:has-text("Create key")' );
await page.waitForSelector( 'text=Copy it now' );
await shot( page, '02-connect-another-app-key' );

// Home with the to-do that has "Fix it for me", then nothing to do, then paused.
wp( 'user meta delete 1 tetherpress_dismissed_todos' );
const home = await api( page, '/home' );
for ( const t of home.todos ) {
	if ( t.dismissible ) {
		await api( page, `/todos/${ t.id }/dismiss`, 'POST' );
	}
}
await go( page, '/' );
await shot( page, '01-home-nothing-to-do' );
await api( page, '/settings', 'POST', { enabled: false } );
await go( page, '/' );
await shot( page, '01-home-paused' );
await api( page, '/settings', 'POST', { enabled: true } );
wp( 'user meta delete 1 tetherpress_dismissed_todos' );

// Empty Connected apps: disconnect everything (last, it removes the keys).
await go( page, '/apps' );
let left = await page.locator( 'button:has-text("Disconnect")' ).count();
for ( let tries = 0; left > 0 && tries < 20; tries++ ) {
	await page.locator( 'button:has-text("Disconnect")' ).first().click();
	await page.click( '[role="alertdialog"] button:has-text("Disconnect")' );
	await page.waitForSelector( '[role="alertdialog"]', { state: 'detached' } );
	await sleep( 300 );
	left = await page.locator( 'button:has-text("Disconnect")' ).count();
}
await shot( page, '07-connected-apps-empty', { full: false } );
await page.context().close();

// --- Phone width -------------------------------------------------------------
page = await session( 'admin', { width: 390, height: 844 } );
await go( page, '/activity', 'tetherpress-activity' );
await shot( page, '04-activity-mobile-390' );
await page.context().close();

// --- A contributor with no changes -------------------------------------------
page = await session( 'tamu' );
await go( page, '/' );
await shot( page, '01-home-empty-contributor' );
await go( page, '/activity', 'tetherpress-activity' );
await shot( page, '04-activity-empty' );
await page.context().close();

await browser.close();
console.log( errors.length ? `\nConsole errors:\n${ errors.join( '\n' ) }` : '\nNo console errors.' );
process.exit( errors.length ? 1 : 0 );
