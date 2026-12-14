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

// Runs a non-direct ability through mcp-adapter's execute tool. Returns { error, data } like tool().
async function exec(ability, parameters = {}) {
	const r = await tool('mcp-adapter-execute-ability', { ability_name: ability, parameters });
	if (r.error) return r;
	if (r.data && r.data.success === false) return { error: r.data.error || 'failed', data: r.data };
	return { data: r.data?.data ?? r.data };
}

async function undo(changeId, extra = {}) {
	return tool('tetherpress-undo', { change_id: changeId, ...extra });
}

// One end-to-end round per ability group: a read, a write, and its undo.
async function groups(names) {
	for (const direct of ['tetherpress-get-blocks', 'tetherpress-update-block', 'tetherpress-upload-media']) {
		check(names.includes(direct), `tools/list has direct tool ${direct}`, names);
	}
	check(!names.includes('tetherpress-list-menus'), 'menus stay behind discovery (not a direct tool)', names);

	// Blocks
	const content = '<!-- wp:heading -->\n<h2 class="wp-block-heading">Smoke</h2>\n<!-- /wp:heading -->\n\n<!-- wp:paragraph   {"className":"keep"} -->\n<p class="keep">One</p>\n<!-- /wp:paragraph -->';
	const page = await tool('tetherpress-create-post', { post_type: 'page', title: 'Smoke blocks', content });
	const pid = page.data?.id;
	const blocks = await tool('tetherpress-get-blocks', { id: pid });
	check(blocks.data?.blocks?.length === 2 && blocks.data.blocks[1].path === '1', 'blocks: get-blocks returns the tree', blocks);
	const edit = await tool('tetherpress-update-block', { id: pid, block_id: blocks.data?.blocks?.[0]?.block_id, attrs: { level: 3 } });
	const afterEdit = await tool('tetherpress-get-post', { id: pid });
	check(edit.data?.change_id && afterEdit.data?.content === content.replace('<!-- wp:heading -->', '<!-- wp:heading {"level":3} -->'), 'blocks: update-block changed only the opening comment', [edit, afterEdit.data?.content]);
	const blockUndo = await undo(edit.data?.change_id);
	const afterBlockUndo = await tool('tetherpress-get-post', { id: pid });
	check(!blockUndo.error && afterBlockUndo.data?.content === content, 'blocks: undo restores the exact content', afterBlockUndo);
	const types = await exec('tetherpress/list-block-types', { name: 'core/paragraph' });
	check(types.data?.total === 1, 'blocks: list-block-types', types);

	// Posts: delete-post
	const del = await exec('tetherpress/delete-post', { id: pid });
	const afterDel = await tool('tetherpress-get-post', { id: pid });
	check(del.data?.change_id && afterDel.data?.status === 'trash', 'posts: delete-post moves to trash', [del, afterDel]);
	const delUndo = await undo(del.data?.change_id);
	const afterDelUndo = await tool('tetherpress-get-post', { id: pid });
	check(!delUndo.error && afterDelUndo.data?.status === 'draft', 'posts: undo delete-post restores the status', afterDelUndo);

	// Media
	const mediaUrl = process.env.TP_MEDIA_URL || 'https://s.w.org/style/images/about/WordPress-logotype-wmark.png';
	const upload = await tool('tetherpress-upload-media', { url: mediaUrl, title: 'Smoke logo', alt: 'WordPress logo' });
	if (upload.error && /resolve|connect|timed out|Could not download/i.test(upload.error)) {
		console.log(`SKIP  media: upload-media needs internet access from the site (${upload.error.slice(0, 120)})`);
	} else {
		check(upload.data?.id && upload.data?.alt === 'WordPress logo', 'media: upload-media sets alt text', upload);
		const media = await exec('tetherpress/get-media', { id: upload.data?.id });
		check(media.data?.mime_type === 'image/png', 'media: get-media', media);
		const alt = await exec('tetherpress/update-media', { id: upload.data?.id, alt: 'Changed alt' });
		const altUndo = await undo(alt.data?.change_id);
		const altBack = await exec('tetherpress/get-media', { id: upload.data?.id });
		check(!altUndo.error && altBack.data?.alt === 'WordPress logo', 'media: undo update-media restores alt text', [alt, altUndo, altBack]);
		const uploadUndo = await undo(upload.data?.change_id);
		const gone = await exec('tetherpress/get-media', { id: upload.data?.id });
		check(!uploadUndo.error && gone.data?.status === 'trash', 'media: undo upload moves the file to the trash', [uploadUndo, gone]);
	}
	const privateUrl = await tool('tetherpress-upload-media', { url: 'http://127.0.0.1/x.png' });
	check(!!privateUrl.error, 'media: private addresses are refused', privateUrl);

	// Terms
	const term = await exec('tetherpress/create-term', { taxonomy: 'post_tag', name: `smoke-${Date.now()}` });
	check(term.data?.id && term.data?.change_id, 'terms: create-term', term);
	const tagged = await tool('tetherpress-create-post', { title: 'Smoke terms' });
	const assign = await exec('tetherpress/assign-terms', { post_id: tagged.data?.id, taxonomy: 'post_tag', terms: [term.data?.id, 'smoke-new-tag'] });
	check(assign.data?.terms?.length === 2 && assign.data?.created?.length === 1, 'terms: assign-terms (creates a missing tag)', assign);
	const assignUndo = await undo(assign.data?.change_id);
	check(!assignUndo.error, 'terms: undo assign-terms', assignUndo);
	await undo(tagged.data?.change_id, { force: true });
	const termUndo = await undo(term.data?.change_id);
	const terms = await exec('tetherpress/list-terms', { taxonomy: 'post_tag', search: 'smoke-' });
	check(!termUndo.error && !(terms.data?.items || []).some((t) => t.id === term.data?.id), 'terms: undo create-term deletes it', [termUndo, terms]);

	// Menus
	const menus = await exec('tetherpress/list-menus');
	check(Array.isArray(menus.data?.menus), 'menus: list-menus', menus);
	const menuId = menus.data?.menus?.[0]?.id;
	if (menuId) {
		const add = await exec('tetherpress/add-menu-item', { menu: menuId, url: 'https://example.com/', title: 'Smoke link' });
		const undoAdd = await undo(add.data?.change_id);
		check(add.data?.id && !undoAdd.error, 'menus: add-menu-item and undo', [add, undoAdd]);
	} else {
		console.log('SKIP  menus: no classic menu on this site (smoke.sh creates one)');
	}

	// Options
	const opts = await exec('tetherpress/get-options', { names: ['blogdescription'] });
	const tagline = opts.data?.options?.[0]?.value;
	const setOpt = await exec('tetherpress/update-options', { options: { blogdescription: 'Smoke tagline' } });
	const optUndo = await undo(setOpt.data?.change_id);
	const optBack = await exec('tetherpress/get-options', { names: ['blogdescription'] });
	check(setOpt.data?.change_id && !optUndo.error && optBack.data?.options?.[0]?.value === tagline, 'options: update-options and undo', [setOpt, optUndo, optBack]);
	const denied = await exec('tetherpress/update-options', { options: { siteurl: 'https://evil.example' } });
	check(!!denied.error && /protected/.test(denied.error), 'options: protected settings are refused', denied);

	// Comments
	const comments = await exec('tetherpress/list-comments', { status: 'all' });
	check(Array.isArray(comments.data?.items), 'comments: list-comments', comments);
	const firstComment = comments.data?.items?.[0]?.id;
	if (firstComment) {
		const reply = await exec('tetherpress/reply-to-comment', { id: firstComment, content: 'Smoke reply' });
		const replyUndo = await undo(reply.data?.change_id);
		check(reply.data?.id && !replyUndo.error, 'comments: reply-to-comment and undo', [reply, replyUndo]);
		const mod = await exec('tetherpress/moderate-comments', { ids: [firstComment], action: 'unapprove' });
		const modUndo = await undo(mod.data?.change_id);
		check(mod.data?.comments?.[0]?.status === 'pending' && !modUndo.error, 'comments: moderate-comments and undo', [mod, modUndo]);
	} else {
		console.log('SKIP  comments: no comments on this site');
	}

	// Users
	const users = await exec('tetherpress/list-users');
	check((users.data?.items || []).some((u) => u.username === process.env.TP_USER) && !JSON.stringify(users.data).includes('user_pass'), 'users: list-users without secrets', users);

	// Plugins and themes
	const plugins = await exec('tetherpress/list-plugins');
	check(Array.isArray(plugins.data?.plugins), 'plugins: list-plugins', plugins);
	const self = (plugins.data?.plugins || []).find((p) => /tetherpress\.php$/.test(p.plugin));
	const selfOff = self ? await exec('tetherpress/deactivate-plugin', { plugin: self.plugin }) : { error: 'not found' };
	check(!!selfOff.error, 'plugins: TetherPress cannot turn itself off', selfOff);
	const hello = (plugins.data?.plugins || []).find((p) => p.plugin === 'hello.php' && !p.active);
	if (hello) {
		const on = await exec('tetherpress/activate-plugin', { plugin: 'hello.php' });
		const offAgain = await undo(on.data?.change_id);
		check(on.data?.active === true && !offAgain.error, 'plugins: activate-plugin and undo', [on, offAgain]);
	}
	const themes = await exec('tetherpress/list-themes');
	const active = (themes.data?.themes || []).find((t) => t.active);
	const other = (themes.data?.themes || []).find((t) => !t.active && t.allowed);
	check(!!active, 'themes: list-themes', themes);
	if (active && other) {
		const sw = await exec('tetherpress/switch-theme', { theme: other.theme });
		const swUndo = await undo(sw.data?.change_id);
		const again = await exec('tetherpress/list-themes');
		check(sw.data?.change_id && !swUndo.error && (again.data?.themes || []).find((t) => t.active)?.theme === active.theme, 'themes: switch-theme and undo', [sw, swUndo]);
	}

	await tool('tetherpress-undo', { change_id: page.data?.change_id, force: true });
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

	await groups(names);
}

main()
	.catch((e) => { console.error(e); failures++; })
	.finally(() => {
		console.log(failures ? `\n${failures} check(s) failed` : '\nAll checks passed');
		process.exit(failures ? 1 : 0);
	});
