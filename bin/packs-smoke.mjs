#!/usr/bin/env node
// End-to-end check of the plugin packs over MCP. Each pack is tested only when its
// plugin is active on the site (site-info lists active packs); others print SKIP.
// Usage: TP_URL=... TP_USER=admin TP_PASS="..." TP_PACKS_FIXTURES='{"order_id":1}' node bin/packs-smoke.mjs [--off <pack>]

const base = (process.env.TP_URL || 'http://localhost:8888').replace(/\/$/, '');
const auth = 'Basic ' + Buffer.from(`${process.env.TP_USER || 'admin'}:${process.env.TP_PASS || ''}`).toString('base64');
const endpoint = `${base}/wp-json/mcp/tetherpress`;
const fixtures = JSON.parse(process.env.TP_PACKS_FIXTURES || '{}');

let session = null;
let nextId = 1;
let failures = 0;
let passes = 0;
let skips = 0;

function check(cond, label, extra) {
	console.log(`${cond ? 'PASS' : 'FAIL'}  ${label}`);
	if (cond) {
		passes++;
	} else {
		failures++;
		if (extra !== undefined) console.log('      ', JSON.stringify(extra).slice(0, 600));
	}
}

function skip(label) {
	skips++;
	console.log(`SKIP  ${label}`);
}

async function rpc(method, params = {}) {
	const headers = { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream', Authorization: auth };
	if (session) headers['Mcp-Session-Id'] = session;
	const res = await fetch(endpoint, { method: 'POST', headers, body: JSON.stringify({ jsonrpc: '2.0', id: nextId++, method, params }) });
	session = res.headers.get('mcp-session-id') || session;
	const text = await res.text();
	if ((res.headers.get('content-type') || '').includes('text/event-stream')) {
		const data = text.split('\n').filter((l) => l.startsWith('data:')).map((l) => l.slice(5).trim()).pop();
		return JSON.parse(data);
	}
	return text ? JSON.parse(text) : {};
}

// Calls a direct MCP tool; returns { error, data }.
async function tool(name, args = {}) {
	const body = await rpc('tools/call', { name, arguments: args });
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

// Runs a pack ability through mcp-adapter-execute-ability, the way agents reach non-core tools.
async function run(ability, parameters = {}) {
	const res = await tool('mcp-adapter-execute-ability', { ability_name: ability, parameters });
	if (res.error) return res;
	if (res.data && res.data.success === false) return { error: res.data.error || 'failed' };
	return { data: res.data?.data ?? res.data };
}

async function undo(changeId) {
	return tool('tetherpress-undo', { change_id: changeId });
}

async function newPost(title, content = '<!-- wp:paragraph --><p>Smoke</p><!-- /wp:paragraph -->') {
	const created = await tool('tetherpress-create-post', { title, content });
	return created.data?.id;
}

const tests = {
	async yoast() {
		const id = await newPost('Yoast smoke');
		const preview = await run('tetherpress/yoast-update-seo', { id, title: 'Smoke SEO title', dry_run: true });
		check(preview.data?.dry_run === true && preview.data?.changed?.title?.after === 'Smoke SEO title', 'yoast: dry run shows the diff', preview);
		const upd = await run('tetherpress/yoast-update-seo', { id, title: 'Smoke SEO title', description: 'Smoke description', noindex: true });
		check(upd.data?.change_id, 'yoast: update returns change_id', upd);
		const got = await run('tetherpress/yoast-get-seo', { id });
		check(got.data?.seo?.description === 'Smoke description' && got.data?.seo?.noindex === true, 'yoast: get shows saved fields', got);
		const u = await undo(upd.data?.change_id);
		check(u.data?.dry_run === false, 'yoast: undo', u);
		const after = await run('tetherpress/yoast-get-seo', { id });
		check(after.data?.seo?.title === '' && after.data?.seo?.noindex === null, 'yoast: undo cleared the fields', after);
		const site = await run('tetherpress/yoast-get-site-settings');
		check(!!site.data?.choices?.['sc-pipe'], 'yoast: site settings list separators', site);
	},

	async rankmath() {
		const id = await newPost('Rank Math smoke');
		const upd = await run('tetherpress/rankmath-update-seo', { id, focus_keyword: 'smoke test', robots: ['noindex'] });
		check(upd.data?.change_id, 'rankmath: update returns change_id', upd);
		const got = await run('tetherpress/rankmath-get-seo', { id });
		check(got.data?.seo?.focus_keyword === 'smoke test' && got.data?.seo?.robots?.[0] === 'noindex', 'rankmath: get shows saved fields', got);
		const bad = await run('tetherpress/rankmath-update-seo', { id, robots: ['index', 'noindex'] });
		check(!!bad.error, 'rankmath: index + noindex refused', bad);
		await undo(upd.data?.change_id);
		const after = await run('tetherpress/rankmath-get-seo', { id });
		check(after.data?.seo?.focus_keyword === '' && after.data?.seo?.robots?.length === 0, 'rankmath: undo cleared the fields', after);
	},

	async slimseo() {
		const id = await newPost('Slim SEO smoke');
		const upd = await run('tetherpress/slimseo-update-seo', { id, description: 'Slim smoke', noindex: true });
		check(upd.data?.change_id, 'slimseo: update returns change_id', upd);
		const got = await run('tetherpress/slimseo-get-seo', { id });
		check(got.data?.seo?.description === 'Slim smoke' && got.data?.seo?.noindex === true, 'slimseo: get shows saved fields', got);
		await undo(upd.data?.change_id);
		const after = await run('tetherpress/slimseo-get-seo', { id });
		check(after.data?.seo?.description === '' && after.data?.seo?.noindex === false, 'slimseo: undo cleared the fields', after);
	},

	async polylang() {
		const langs = await run('tetherpress/polylang-list-languages');
		const slugs = (langs.data?.languages || []).map((l) => l.slug);
		check(slugs.includes('en') && slugs.includes('fr'), 'polylang: list languages', langs);
		const id = await newPost('Polylang smoke');
		const set = await run('tetherpress/polylang-set-language', { id, language: 'en' });
		check(set.data?.language === 'en' || set.data?.message, 'polylang: set language', set);
		const tr = await run('tetherpress/polylang-create-translation', { id, language: 'fr' });
		check(tr.data?.id && tr.data?.language === 'fr' && tr.data?.change_id, 'polylang: create translation draft', tr);
		const got = await run('tetherpress/polylang-get-translations', { id });
		check(got.data?.translations?.fr?.id === tr.data?.id, 'polylang: translations are linked', got);
		const u = await undo(tr.data?.change_id);
		check(u.data?.dry_run === false, 'polylang: undo create translation', u);
		const after = await run('tetherpress/polylang-get-translations', { id });
		check(!after.data?.translations?.fr, 'polylang: undo unlinked the translation', after);
		const trashed = await tool('tetherpress-get-post', { id: tr.data?.id });
		check(trashed.data?.status === 'trash', 'polylang: the draft went to the trash', trashed);
	},

	async woocommerce() {
		const created = await run('tetherpress/woocommerce-create-product', { name: 'Smoke teapot', regular_price: '25', sku: `SMOKE-${Date.now()}` });
		check(created.data?.id && created.data?.change_id, 'woocommerce: create product', created);
		const id = created.data?.id;
		const upd = await run('tetherpress/woocommerce-update-product', { id, regular_price: '30', sale_price: '20' });
		check(upd.data?.changed?.regular_price?.after === '30', 'woocommerce: update product price', upd);
		const bad = await run('tetherpress/woocommerce-update-product', { id, sale_price: '99' });
		check(!!bad.error, 'woocommerce: sale price above regular refused', bad);
		await undo(upd.data?.change_id);
		const got = await run('tetherpress/woocommerce-get-product', { id });
		check(got.data?.regular_price === '25' && got.data?.sale_price === '', 'woocommerce: undo restored prices', got);
		await undo(created.data?.change_id);
		const gone = await run('tetherpress/woocommerce-get-product', { id });
		check(gone.data?.status === 'trash', 'woocommerce: undo create moved the product to the trash', gone);

		const orderId = fixtures.order_id;
		if (!orderId) return skip('woocommerce: no order fixture');
		const order = await run('tetherpress/woocommerce-get-order', { id: orderId });
		const json = JSON.stringify(order.data || {});
		check(order.data?.status === 'processing' && !json.includes('TX-SMOKE-SECRET') && !json.includes('bacs'), 'woocommerce: order without payment data', order);
		const st = await run('tetherpress/woocommerce-update-order-status', { id: orderId, status: 'completed' });
		check(st.data?.status === 'completed' && st.data?.change_id, 'woocommerce: update order status', st);
		await undo(st.data?.change_id);
		const back = await run('tetherpress/woocommerce-get-order', { id: orderId });
		check(back.data?.status === 'processing', 'woocommerce: undo restored the order status', back);
		const note = await run('tetherpress/woocommerce-add-order-note', { id: orderId, note: 'Smoke note' });
		check(note.data?.note_id && note.data?.change_id, 'woocommerce: add order note', note);
		const un = await undo(note.data?.change_id);
		check(un.data?.dry_run === false, 'woocommerce: undo removes the note', un);
	},

	async acf() {
		const id = await newPost('ACF smoke');
		const list = await run('tetherpress/acf-list-fields', { id });
		const names = (list.data?.groups || []).flatMap((g) => g.fields.map((f) => f.name));
		check(names.includes('tp_subtitle') && names.includes('tp_rating'), 'acf: list fields', list);
		const bad = await run('tetherpress/acf-update-fields', { id, values: { tp_rating: 'ten' } });
		check(!!bad.error, 'acf: a number field refuses text', bad);
		const upd = await run('tetherpress/acf-update-fields', { id, values: { tp_subtitle: 'Smoke subtitle', tp_rating: 8 } });
		check(upd.data?.change_id, 'acf: update fields', upd);
		const got = await run('tetherpress/acf-get-fields', { id });
		check(got.data?.values?.tp_subtitle?.value === 'Smoke subtitle' && got.data?.values?.tp_rating?.value === '8', 'acf: get shows saved values', got);
		await undo(upd.data?.change_id);
		const after = await run('tetherpress/acf-get-fields', { id });
		check(!after.data?.values?.tp_subtitle?.value, 'acf: undo cleared the values', after);
	},

	async kadence() {
		const content = '<!-- wp:kadence/rowlayout {"uniqueID":"_smk"} -->\n<div class="kb-row"><!-- wp:kadence/advancedheading {"uniqueID":"_smh","level":2} -->\n<h2>Smoke heading</h2>\n<!-- /wp:kadence/advancedheading --></div>\n<!-- /wp:kadence/rowlayout -->';
		const id = await newPost('Kadence smoke', content);
		const before = await tool('tetherpress-get-post', { id });
		const list = await run('tetherpress/kadence-list-blocks', { id });
		check(list.data?.kadence === 2 && list.data?.blocks?.[1]?.path === '0.0', 'kadence: list blocks with paths', list);
		const upd = await run('tetherpress/kadence-update-block', { id, path: '0.0', attributes: { level: 3 } });
		check(upd.data?.change_id && upd.data?.changed?.level?.after === 3, 'kadence: update block attributes', upd);
		const got = await run('tetherpress/kadence-get-block', { id, path: '0.0' });
		check(got.data?.attrs?.level === 3, 'kadence: get shows the new attributes', got);
		await undo(upd.data?.change_id);
		const after = await tool('tetherpress-get-post', { id });
		check(after.data?.content === before.data?.content, 'kadence: undo restored the content byte for byte', [before.data?.content, after.data?.content]);
	},
};

async function main() {
	const init = await rpc('initialize', { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'tetherpress-packs-smoke', version: '0' } });
	check(!!init.result, 'initialize', init);
	await fetch(endpoint, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream', Authorization: auth, 'Mcp-Session-Id': session }, body: JSON.stringify({ jsonrpc: '2.0', method: 'notifications/initialized' }) });

	const offIdx = process.argv.indexOf('--off');
	if (offIdx > -1) {
		const pack = process.argv[offIdx + 1];
		const site = await tool('tetherpress-site-info');
		check(!(site.data?.tetherpress?.packs || []).some((p) => p.id === pack), `off switch: ${pack} is not in site-info`, site.data?.tetherpress?.packs);
		const discover = await tool('mcp-adapter-discover-abilities');
		const names = (discover.data?.abilities || []).map((a) => a.name);
		check(names.length > 0 && !names.some((n) => n.startsWith(`tetherpress/${pack}-`)), `off switch: discover lists no ${pack} abilities`, names);
		const exec = await run(`tetherpress/${pack}-list-blocks`, { id: 1 });
		check(!!exec.error, `off switch: ${pack} abilities cannot run`, exec);
		return;
	}

	const site = await tool('tetherpress-site-info');
	const active = new Set((site.data?.tetherpress?.packs || []).map((p) => p.id));
	console.log(`active packs: ${[...active].join(', ') || 'none'}`);
	const discover = await tool('mcp-adapter-discover-abilities');
	const names = new Set((discover.data?.abilities || []).map((a) => a.name));

	for (const [pack, fn] of Object.entries(tests)) {
		if (!active.has(pack)) {
			skip(`${pack}: plugin not active on this site`);
			continue;
		}
		const listed = (site.data.tetherpress.packs.find((p) => p.id === pack)?.abilities || []).every((a) => names.has(a));
		check(listed, `${pack}: every ability is discoverable over MCP`);
		try {
			await fn();
		} catch (e) {
			check(false, `${pack}: threw ${e.message}`);
		}
	}
}

main()
	.catch((e) => { console.error(e); failures++; })
	.finally(() => {
		console.log(`\n${passes} passed, ${failures} failed, ${skips} skipped`);
		process.exit(failures ? 1 : 0);
	});
