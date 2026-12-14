#!/usr/bin/env node
// Calls one TetherPress MCP tool as a user with an application password.
// Usage: TP_URL=http://localhost:8894 TP_USER=dewi TP_PASS="xxxx" node bin/demo/mcp.mjs <tool> '<json args>'
const base = ( process.env.TP_URL || 'http://localhost:8894' ).replace( /\/$/, '' );
const auth = 'Basic ' + Buffer.from( `${ process.env.TP_USER }:${ process.env.TP_PASS }` ).toString( 'base64' );
const endpoint = `${ base }/wp-json/mcp/tetherpress`;
let session = null;
let id = 1;

async function rpc( method, params = {} ) {
	const headers = { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream', Authorization: auth };
	if ( session ) headers[ 'Mcp-Session-Id' ] = session;
	const res = await fetch( endpoint, { method: 'POST', headers, body: JSON.stringify( { jsonrpc: '2.0', id: id++, method, params } ) } );
	session = res.headers.get( 'mcp-session-id' ) || session;
	const text = await res.text();
	if ( ( res.headers.get( 'content-type' ) || '' ).includes( 'text/event-stream' ) ) {
		return JSON.parse( text.split( '\n' ).filter( ( l ) => l.startsWith( 'data:' ) ).map( ( l ) => l.slice( 5 ).trim() ).pop() );
	}
	return text ? JSON.parse( text ) : {};
}

const [ tool, args = '{}' ] = process.argv.slice( 2 );
await rpc( 'initialize', { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'tetherpress-demo', version: '0' } } );
const out = await rpc( 'tools/call', { name: tool, arguments: JSON.parse( args ) } );
const r = out.result || {};
const data = r.structuredContent ?? ( r.content || [] ).map( ( c ) => c.text || '' ).join( '' );
console.log( typeof data === 'string' ? data : JSON.stringify( data ) );
