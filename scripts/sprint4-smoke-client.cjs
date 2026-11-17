const fs = require('node:fs');
const assert = require('node:assert/strict');
const f = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
const base = process.argv[3];
const origin = 'http://localhost:5173';
const results = [];
function check(name, fn) {
  return Promise.resolve().then(fn).then(() => { results.push([name, 'PASS']); console.log(`PASS ${name}`); }, e => { results.push([name, 'FAIL']); console.log(`FAIL ${name}: ${e.message}`); throw e; });
}
class Client {
  cookies = new Map();
  async request(method, path, body, csrf = true) {
    const headers = { Origin: origin, Accept: 'application/json' };
    if (body !== undefined) headers['Content-Type'] = 'application/json';
    if (this.cookies.size) headers.Cookie = [...this.cookies].map(([k,v]) => `${k}=${v}`).join('; ');
    if (csrf && !['GET', 'HEAD'].includes(method) && this.cookies.has('XSRF-TOKEN')) headers['X-XSRF-TOKEN'] = decodeURIComponent(this.cookies.get('XSRF-TOKEN'));
    const res = await fetch(base + path, { method, headers, body: body === undefined ? undefined : JSON.stringify(body), redirect: 'manual' });
    for (const raw of res.headers.getSetCookie()) {
      const pair = raw.split(';', 1)[0]; const i = pair.indexOf('=');
      if (i > 0) this.cookies.set(pair.slice(0, i), pair.slice(i + 1));
    }
    let json; try { json = await res.json(); } catch { json = null; }
    return { status: res.status, json, headers: res.headers };
  }
}
const manager = new Client(), tech = new Client(), guest = new Client();
const expect = (r, status) => assert.equal(r.status, status, `expected HTTP ${status}, got ${r.status}`);
async function login(client, user) {
  expect(await client.request('GET', '/sanctum/csrf-cookie'), 204);
  assert.ok(client.cookies.has('XSRF-TOKEN'));
  assert.ok([...client.cookies.keys()].some(x => x.includes('session')));
  expect(await client.request('POST', '/login', { email: user.email, password: f.password }), 200);
}
(async () => {
  await check('401 unauthenticated /api/me', async () => expect(await guest.request('GET', '/api/me'), 401));
  await check('Sanctum CSRF rejection and manager session login', async () => {
    expect(await manager.request('GET', '/sanctum/csrf-cookie'), 204);
    expect(await manager.request('POST', '/login', {email:f.manager.email,password:f.password}, false), 419);
    expect(await manager.request('POST', '/login', {email:f.manager.email,password:f.password}), 200);
  });
  await check('authenticated /api/me', async () => {
    const r = await manager.request('GET', '/api/me'); expect(r, 200);
    assert.equal(r.json.id, f.manager.id); assert.equal(r.json.role, 'maintenance_manager'); assert.equal(r.json.organization_id, f.orgId);
  });
  await check('403 technician cannot create', async () => {
    await login(tech, f.tech);
    expect(await tech.request('POST', '/api/work-orders', {issue_id:f.issueId}), 403);
  });
  await check('422 invalid work order payload', async () => {
    const r = await manager.request('POST', '/api/work-orders', {}); expect(r, 422); assert.ok(r.json.errors.issue_id);
  });
  await check('404 missing issue', async () => expect(await manager.request('POST', '/api/work-orders', {issue_id:999999999}), 404));
  await check('manager creates open work order', async () => {
    const r = await manager.request('POST', '/api/work-orders', {issue_id:f.issueId}); expect(r, 201);
    assert.equal(r.json.data.status, 'open'); assert.equal(r.json.data.issue_id, f.issueId);
    assert.equal(r.json.data.assigned_to, null); assert.equal(r.json.data.started_at, null);
    f.orderId = r.json.data.id;
  });
  await check('409 duplicate work order', async () => expect(await manager.request('POST', '/api/work-orders', {issue_id:f.issueId}), 409));
  await check('manager assigns active technician', async () => {
    const r = await manager.request('PATCH', `/api/work-orders/${f.orderId}/assign`, {technician_id:f.tech.id}); expect(r, 200);
    assert.equal(r.json.data.assigned_to, f.tech.id);
  });
  await check('technician lists assigned orders', async () => {
    const r = await tech.request('GET', '/api/my-work-orders?per_page=20'); expect(r, 200);
    assert.ok(r.json.data.some(x => x.id === f.orderId));
  });
  await check('technician views order details', async () => {
    const r = await tech.request('GET', `/api/work-orders/${f.orderId}`); expect(r, 200);
    assert.equal(r.json.data.issue_id, f.issueId); assert.equal(r.json.data.asset.id, f.assetId);
  });
  await check('technician starts work', async () => {
    const r = await tech.request('PATCH', `/api/work-orders/${f.orderId}/status`, {status:'in_progress'}); expect(r, 200);
    assert.equal(r.json.data.status, 'in_progress'); assert.ok(Date.parse(r.json.data.started_at)); assert.equal(r.json.data.completed_at, null);
  });
  await check('422 completion without notes', async () => {
    const r = await tech.request('PATCH', `/api/work-orders/${f.orderId}/status`, {status:'completed'}); expect(r, 422); assert.ok(r.json.errors.status);
  });
  await check('technician saves notes', async () => {
    const r = await tech.request('PATCH', `/api/work-orders/${f.orderId}/notes`, {diagnosis:'Broken seal',repair_notes:'Seal replaced'}); expect(r, 200);
    assert.equal(r.json.data.diagnosis, 'Broken seal'); assert.equal(r.json.data.repair_notes, 'Seal replaced');
  });
  await check('technician completes work', async () => {
    const r = await tech.request('PATCH', `/api/work-orders/${f.orderId}/status`, {status:'completed'}); expect(r, 200);
    assert.equal(r.json.data.status, 'completed'); assert.ok(Date.parse(r.json.data.completed_at));
    assert.ok(Date.parse(r.json.data.completed_at) >= Date.parse(r.json.data.started_at));
  });
  await check('manager views completed order', async () => {
    const r = await manager.request('GET', `/api/work-orders/${f.orderId}`); expect(r, 200);
    assert.equal(r.json.data.status, 'completed'); assert.equal(r.json.data.diagnosis, 'Broken seal');
  });
  await check('409 repeat completion', async () => expect(await tech.request('PATCH', `/api/work-orders/${f.orderId}/status`, {status:'completed'}), 409));
  fs.writeFileSync(process.argv[2], JSON.stringify(f));
})().catch(() => { process.exitCode = 1; });
