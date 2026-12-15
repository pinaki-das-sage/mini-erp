const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const source = fs.readFileSync(path.join(__dirname, '../../../public/assets/logistics/list-search.js'), 'utf8');
const modulePromise = import('data:text/javascript;base64,' + Buffer.from(source).toString('base64'));
test('search matches vehicle registration independent of spaces, hyphens and case', async () => {
  const { matchesListSearch: match } = await modulePromise;
  assert(match('vehicles', { registration_number: 'KA01AB1234' }, 'ka-01-ab-1234'));
  assert(match('vehicles', { REGISTRATION_NUMBER: 'KA-01-AB-1234' }, 'ka01ab1234'));
  assert(!match('vehicles', { registration_number: 'KA01AB1234' }, 'KA01ZZ'));
});
test('search supports names, formatted phones, licence and trip status', async () => {
  const { matchesListSearch: match } = await modulePromise;
  const driver = { first_name: 'Ravi', last_name: 'Kumar', phone: '+91 98765 43210', licence_number: 'LIC-001' };
  assert(match('drivers', driver, 'ravi kumar'));
  assert(match('drivers', driver, '9876543210'));
  assert(match('drivers', driver, 'lic001'));
  assert(match('trips', { trip_code: 101, sales_order_id: 500, status: 'CANCELLED' }, '101 cancelled'));
  assert(!match('trips', { trip_code: 101, status: 'DRAFT' }, 'cancelled'));
});
test('active and inactive are distinct, and punctuation-only searches do not match everything', async () => {
  const { matchesListSearch: match } = await modulePromise;
  assert(!match('vehicles', { is_active: 'F' }, 'active'));
  assert(match('drivers', { isactive: 'F' }, 'inactive'));
  assert(!match('vehicles', { registration_number: 'KA01' }, '---'));
});
test('search reads beyond the first source page and keeps the API query supported', async () => {
  const { searchListPage } = await modulePromise;
  const records = Array.from({ length: 130 }, (_, i) => ({ id: i + 1, vehicle_code: i + 1, description: i === 127 ? 'Needle' : 'Fleet' }));
  const calls = [];
  const result = await searchListPage({ resource: 'vehicles', term: 'needle', page: 1, pageSize: 25, request: async (url) => {
    calls.push(url); const page = Number(new URL(url, 'http://local').searchParams.get('page'));
    return { items: records.slice((page - 1) * 100, page * 100), page, page_size: 100 };
  } });
  assert.deepEqual(result.items.map(r => r.id), [128]);
  assert.equal(result.total, 1); assert.equal(result.hasMore, false); assert.equal(calls.length, 2);
  assert(calls.every(url => !url.includes('search=')));
});
test('filtered pagination reuses loaded data and disables Next on an exact final page', async () => {
  const { searchListPage } = await modulePromise;
  const cachedItems = Array.from({ length: 50 }, (_, i) => ({ id: i + 1, status: 'DRAFT' }));
  const result = await searchListPage({ resource: 'trips', term: 'draft', page: 2, pageSize: 25, cachedItems, request: () => { throw Error('Cache should be reused'); } });
  assert.equal(result.items[0].id, 26); assert.equal(result.items.length, 25); assert.equal(result.hasMore, false);
});
test('empty search results are explicit', async () => {
  const { searchListPage } = await modulePromise;
  const result = await searchListPage({ resource: 'drivers', term: 'absent', page: 1, pageSize: 25, cachedItems: [{ first_name: 'Ravi' }] });
  assert.equal(result.total, 0); assert.deepEqual(result.items, []); assert.equal(result.hasMore, false);
});
test('obsolete searches stop fetching and return no stale result', async () => {
  const { searchListPage } = await modulePromise; let current = true, calls = 0;
  const result = await searchListPage({ resource: 'trips', term: 'draft', page: 1, pageSize: 25, isCurrent: () => current, request: async () => {
    calls++; current = false; return { items: Array(100).fill({ status: 'DRAFT' }), page: 1, page_size: 100 };
  } });
  assert.equal(result, null); assert.equal(calls, 1);
});
test('invalid or repeated API pages fail instead of silently returning partial results', async () => {
  const { searchListPage } = await modulePromise;
  for (const result of [{ items: [], page: 1, page_size: 25 }, { items: 'bad', page: 1, page_size: 100 }, { items: [], page: 2, page_size: 100 }]) {
    await assert.rejects(searchListPage({ resource: 'vehicles', term: 'x', page: 1, pageSize: 25, request: async () => result }), /unexpected search response/);
  }
});
