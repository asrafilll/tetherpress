#!/usr/bin/env node
// End-to-end check of TetherPress over MCP (streamable HTTP) and the Abilities REST API.
// Usage: TP_URL=http://localhost:8888 TP_USER=admin TP_PASS="xxxx ..." node bin/smoke.mjs [--denied <ability>]

const base = (process.env.TP_URL || 'http://localhost:8888').replace(/\/$/, '');
const auth = 'Basic ' + Buffer.from(`${process.env.TP_USER || 'admin'}:${process.env.TP_PASS || ''}`).toString('base64');
const endpoint = `${base}/wp-json/mcp/tetherpress`;

let session = null;
let nextId = 1;
let failures = 0;

function check(cond, label, extra) {
	console.log(`${cond ? 'PASS' : 'FAIL'}  ${label}`);
	if (!cond) {
		failures++;
		if (extra !== undefined) console.log('      ', JSON.stringify(extra).slice(0, 600));
	}
}

async function rpc(method, params = {}) {
	const headers = { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream', Authorization: auth };
	if (session) headers['Mcp-Session-Id'] = session;
	const res = await fetch(endpoint, { method: 'POST', headers, body: JSON.stringify({ jsonrpc: '2.0', id: nextId++, method, params }) });
	session = res.headers.get('mcp-session-id') || session;
	const text = await res.text();
	let body;
	if ((res.headers.get('content-type') || '').includes('text/event-stream')) {
		const data = text.split('\n').filter((l) => l.startsWith('data:')).map((l) => l.slice(5).trim()).pop();
		body = JSON.parse(data);
	} else {
		body = text ? JSON.parse(text) : {};
	}
	return { status: res.status, body };
}

async function notify(method) {
	const headers = { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream', Authorization: auth };
	if (session) headers['Mcp-Session-Id'] = session;
	await fetch(endpoint, { method: 'POST', headers, body: JSON.stringify({ jsonrpc: '2.0', method }) });
}

// Calls a tool and returns { error, data } where data is the parsed tool output.
async function tool(name, args = {}) {
	const { body } = await rpc('tools/call', { name, arguments: args });
	if (body.error) return { error: body.error.message || JSON.stringify(body.error) };
	const r = body.result || {};
	const text = (r.content || []).map((c) => c.text || '').join('');
	let data = r.structuredContent ?? null;
	if (data === null) {
		try { data = JSON.parse(text); } catch { data = text; }
	}
	if (r.isError) return { error: typeof data === 'string' ? data : JSON.stringify(data), data };
	return { data };
}

async function main() {
	const deniedIdx = process.argv.indexOf('--denied');

	const init = await rpc('initialize', { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'tetherpress-smoke', version: '0' } });
	check(init.status === 200 && init.body.result, 'initialize', init.body);
	check(init.body.result?.serverInfo?.name === 'TetherPress', 'server name is TetherPress', init.body.result?.serverInfo);
	check(/change_id/.test(init.body.result?.instructions || ''), 'instructions mention change_id', init.body.result?.instructions);
	await notify('notifications/initialized');

	if (deniedIdx > -1) {
		const ability = process.argv[deniedIdx + 1];
		const toolName = ability.replace('/', '-');
		const viaTool = await tool(toolName);
		check(!!viaTool.error && /turned off|paused/.test(viaTool.error), `MCP direct tool ${toolName} is denied with a reason`, viaTool);
		const viaExec = await tool('mcp-adapter-execute-ability', { ability_name: ability, parameters: {} });
		const execErr = viaExec.error || (viaExec.data && viaExec.data.success === false ? viaExec.data.error : null);
		check(!!execErr, `execute-ability ${ability} is denied`, viaExec);
		const rest = await fetch(`${base}/wp-json/wp-abilities/v1/abilities/${ability}/run`, { headers: { Authorization: auth } });
		check(rest.status >= 400, `REST /wp-abilities/v1 ${ability} is denied too (status ${rest.status})`, await rest.text());
		return;
	}

	const list = await rpc('tools/list');
	const names = (list.body.result?.tools || []).map((t) => t.name);
	check(names.includes('tetherpress-update-post') && names.includes('tetherpress-undo'), `tools/list has core tools (${names.length} tools)`, names);

	const site = await tool('tetherpress-site-info');
	check(!site.error && site.data?.tetherpress?.version, 'site-info', site);

	const created = await tool('tetherpress-create-post', { title: 'Smoke test original', content: '<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->' });
	check(!created.error && created.data?.id && created.data?.change_id, 'create-post returns id and change_id', created);
	check(created.data?.status === 'draft' && typeof created.data?.date === 'string', 'create-post returns the saved status and date', created);
	const id = created.data?.id;

	const noDate = await tool('tetherpress-create-post', { title: 'Scheduled without date', status: 'future' });
	check(!!noDate.error && /future/.test(noDate.error), 'status future without a date is refused', noDate);
	const emptyPreview = await tool('tetherpress-create-post', { title: ' ', dry_run: true });
	check(!!emptyPreview.error, 'dry_run runs the same validation (empty post refused)', emptyPreview);

	const preview = await tool('tetherpress-update-post', { id, title: 'Smoke test edited', dry_run: true });
	check(preview.data?.dry_run === true && preview.data?.changed?.title?.after === 'Smoke test edited', 'update-post dry_run shows diff', preview);
	const afterPreview = await tool('tetherpress-get-post', { id });
	check(afterPreview.data?.title === 'Smoke test original', 'dry_run did not save', afterPreview);

	const updated = await tool('tetherpress-update-post', { id, title: 'Smoke test edited', content: '<p>Changed</p>' });
	check(updated.data?.change_id, 'update-post returns change_id', updated);
	const afterUpdate = await tool('tetherpress-get-post', { id });
	check(afterUpdate.data?.title === 'Smoke test edited', 'update saved', afterUpdate);

	const changes = await tool('tetherpress-list-changes', { limit: 5 });
	check((changes.data?.changes || []).some((c) => c.change_id === updated.data?.change_id), 'list-changes shows the update', changes);

	const undoPreview = await tool('tetherpress-undo', { change_id: updated.data?.change_id, dry_run: true });
	check(undoPreview.data?.dry_run === true && undoPreview.data?.will_undo?.length === 1, 'undo dry_run lists what it will revert', undoPreview);

	const undone = await tool('tetherpress-undo', { change_id: updated.data?.change_id });
	check(undone.data?.dry_run === false, 'undo update', undone);
	const afterUndo = await tool('tetherpress-get-post', { id });
	check(afterUndo.data?.title === 'Smoke test original' && /Hello/.test(afterUndo.data?.content || ''), 'title and content restored', afterUndo);

	const again = await tool('tetherpress-undo', { change_id: updated.data?.change_id });
	check(!!again.error, 'second undo of same change is refused', again);

	check(typeof undone.data?.redo_id === 'string', 'undo returns a redo_id', undone);
	const redo = await tool('tetherpress-undo', { change_id: undone.data?.redo_id });
	check(redo.data?.redone === updated.data?.change_id, 'undoing the redo_id redoes the change', redo);
	const afterRedo = await tool('tetherpress-get-post', { id });
	check(afterRedo.data?.title === 'Smoke test edited', 'redo put the edit back', afterRedo);
	const undoAgain = await tool('tetherpress-undo', { change_id: updated.data?.change_id });
	check(undoAgain.data?.dry_run === false, 'the change can be undone again after a redo', undoAgain);

	const first = await tool('tetherpress-update-post', { id, title: 'Smoke first edit' });
	const second = await tool('tetherpress-update-post', { id, title: 'Smoke second edit' });
	check(first.data?.change_id && second.data?.change_id, 'two more edits', [first, second]);
	const conflict = await tool('tetherpress-undo', { change_id: first.data?.change_id });
	check(!!conflict.error && /Changed since/.test(conflict.error), 'undo refuses when the post changed since', conflict);
	const forced = await tool('tetherpress-undo', { change_id: first.data?.change_id, force: true });
	check(forced.data?.forced === true, 'force undoes anyway and says so', forced);

	const undoCreate = await tool('tetherpress-undo', { change_id: created.data?.change_id, force: true });
	check(undoCreate.data?.dry_run === false, 'undo create', undoCreate);
	const afterTrash = await tool('tetherpress-get-post', { id });
	check(afterTrash.data?.status === 'trash', 'created post moved to trash', afterTrash);

	const discover = await tool('mcp-adapter-discover-abilities');
	check(!discover.error, 'discover-abilities works', discover);
}

main()
	.catch((e) => { console.error(e); failures++; })
	.finally(() => {
		console.log(failures ? `\n${failures} check(s) failed` : '\nAll checks passed');
		process.exit(failures ? 1 : 0);
	});
