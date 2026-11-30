import test from 'node:test';
import assert from 'node:assert/strict';
import { once } from 'node:events';
import { validateConfig, validateRequest, authorize, createFixtureServer, catalog } from '../server.mjs';

const token = 'offline-unit-test-token-01234567890123456789';
const settings = () => ({ enabled: true, host: '127.0.0.1', port: 8787, phpBinary: 'php', erpRoot: '.', expectedSchema: 'QA_TEST', companyId: 7, actorId: 'qa-admin', productId: '163', targetBaseUrl: 'https://qa.invalid/api/v1' });
const request = () => ({ protocol: 'sales-oe-qa-v1', case_id: 10, variant: 'availability-equals-request', run_marker: 'TC010-offline-unit', target_base_url: 'https://qa.invalid/api/v1', business_date: '2026-11-26' });

test('requires enabled local service, a secret, and an explicitly isolated schema', () => {
  validateConfig(settings(), token);
  for (const patch of [{ enabled: false }, { host: '0.0.0.0' }, { expectedSchema: 'PRODUCTION' }, { actorId: 'SET_ADMIN' }, { targetBaseUrl: 'file:///etc/passwd' }]) assert.throws(() => validateConfig({ ...settings(), ...patch }, token));
  assert.throws(() => validateConfig(settings(), 'short'));
});
test('token authorization is exact', () => {
  assert(authorize('Bearer ' + token, token));
  for (const value of ['', undefined, 'Bearer wrong', 'Basic ' + token, 'Bearer ' + token + 'x']) assert.equal(authorize(value, token), false);
});
test('catalog includes all 28 cases and validates exact variants', () => {
  assert.equal(catalog.length, 28); assert.equal(new Set(catalog.map(c => c.case_id)).size, 28);
  for (const c of catalog) for (const variant of c.variants) validateRequest({ ...request(), case_id: c.case_id, variant }, settings());
  assert.throws(() => validateRequest({ ...request(), variant: 'execute-arbitrary-sql' }, settings()));
});
test('rejects target overrides, path markers, unknown fields, invalid dates and non-object bodies', () => {
  for (const patch of [{ target_base_url: 'http://169.254.169.254' }, { run_marker: '../../state' }, { business_date: '2027-02-29' }, { business_date: '9999-99-99' }, { sql: 'DELETE anything' }]) assert.throws(() => validateRequest({ ...request(), ...patch }, settings()));
  for (const value of [null, [], 'bad']) assert.throws(() => validateRequest(value, settings()));
});
async function withServer(worker, run) {
  const server = createFixtureServer(settings(), token, '/offline/config.json', worker);
  server.listen(0, '127.0.0.1'); await once(server, 'listening');
  try { await run('http://127.0.0.1:' + server.address().port); }
  finally { server.closeAllConnections(); await new Promise(resolve => server.close(resolve)); }
}
const post = (base, data, extra = {}) => fetch(base + '/fixtures', { method: 'POST', headers: { Authorization: 'Bearer ' + token, 'Content-Type': 'application/json', ...extra }, body: JSON.stringify(data) });
test('HTTP layer rejects unauthorized, browser-origin, unknown, oversized and wrong-type requests', async () => {
  let calls = 0;
  await withServer(async () => { calls++; throw Error('Should not run'); }, async base => {
    assert.equal((await fetch(base + '/health')).status, 200);
    assert.equal((await fetch(base + '/capabilities')).status, 401);
    assert.equal((await post(base, request(), { Origin: 'https://evil.invalid' })).status, 403);
    assert.equal((await post(base, request(), { 'Content-Type': 'text/plain' })).status, 415);
    assert.equal((await post(base, { ...request(), run_marker: 'x'.repeat(17000) })).status, 413);
    assert.equal((await post(base, { ...request(), case_id: 999 })).status, 400);
    assert.equal(calls, 0);
  });
});
test('serializes concurrent fixture requests even when both bodies arrive together', async () => {
  let release, entered; const started = new Promise(resolve => { entered = resolve; });
  const gate = new Promise(resolve => { release = resolve; }); let calls = 0;
  await withServer(async () => { calls++; entered(); await gate; return { http_status: 200, body: { fixture_unit_test: true } }; }, async base => {
    const first = post(base, request()); await started;
    const second = await post(base, { ...request(), run_marker: 'TC010-second' }); assert.equal(second.status, 409);
    release(); assert.equal((await first).status, 200); assert.equal(calls, 1);
  });
});
test('forwards dependency failures without converting them into successful evidence', async () => {
  await withServer(async () => ({ http_status: 424, body: { success: false, error: { code: 'LOGISTICS_OWNER_REQUIRED' } } }), async base => {
    const response = await post(base, request()); assert.equal(response.status, 424);
    assert.equal((await response.json()).success, false);
  });
});
