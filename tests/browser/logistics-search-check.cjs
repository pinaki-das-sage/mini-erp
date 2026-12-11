// Browser integration check using the real Logistics template/modules and deterministic API responses.
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const { chromium, expect } = require('@playwright/test');
const root = path.resolve(__dirname, '../..');
(async () => {
  const browser = await chromium.launch({ headless: true });
  try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
    const errors = []; page.on('pageerror', e => errors.push(e.message));
    const records = Object.fromEntries(['vehicles', 'drivers', 'trips'].map(name => [name, Array.from({ length: 130 }, (_, i) => ({
      id: i + 1, vehicle_code: i + 1, registration_number: 'KA01AB' + String(i + 1).padStart(4, '0'), description: 'Fleet truck', capacity: 300, is_active: 'T', assignment_status: 'AVAILABLE',
      driver_code: 'DRV' + (i + 1), first_name: 'Driver' + (i + 1), last_name: 'Kumar', user_id: null, phone: '+91 9876543210', licence_number: 'LIC' + (i + 1), licence_expiry: '2099-01-01', isactive: 'T',
      trip_code: i + 1, sales_order_id: 500 + i, vehicle_id: i + 1, driver_id: i + 1, planned_departure_at: '2099-01-01T10:00:00+05:30', status: i === 127 ? 'CANCELLED' : 'DRAFT', planned_load_kg: 10, capacity_kg: 300, remaining_capacity_kg: 290,
    }))]));
    let delayVehicles = false, failVehicles = false;
    await page.route('http://mini-erp.test/**', async route => {
      const url = new URL(route.request().url());
      if (url.pathname === '/') {
        const template = fs.readFileSync(path.join(root, 'views/logistics/index.tpl'), 'utf8').replace('{$csrf}', 'test-csrf');
        return route.fulfill({ contentType: 'text/html', body: '<!doctype html><html><head><link rel="stylesheet" href="/assets/app.css"><link rel="stylesheet" href="/assets/logistics/app.css"></head><body data-base-path="">' + template + '<script type="module" src="/assets/logistics/app.js"></script></body></html>' });
      }
      if (url.pathname.startsWith('/assets/')) {
        const file = path.join(root, 'public', url.pathname);
        return route.fulfill({ contentType: file.endsWith('.js') ? 'text/javascript' : 'text/css', body: fs.readFileSync(file) });
      }
      if (url.pathname.startsWith('/ui-api/logistics/')) {
        const resource = url.pathname.split('/').pop();
        let result;
        if (resource === 'capabilities') result = { trips: { read: true, create: false, update: false }, drivers: { read: true, create: false, update: false, delete: false }, vehicles: { read: true, create: false, update: false, delete: false }, 'trip-lines': { read: true }, sales_orders_read: false };
        else {
          assert(records[resource], 'Unexpected resource ' + resource);
          if (resource === 'vehicles' && delayVehicles && url.searchParams.get('page_size') === '100') { delayVehicles = false; await new Promise(resolve => setTimeout(resolve, 150)); }
          if (resource === 'vehicles' && failVehicles) return route.fulfill({ status: 503, json: { success: false, error: { code: 'DEPENDENCY_UNAVAILABLE', message: 'Fixture unavailable' } } });
          const index = Number(url.searchParams.get('page')), size = Number(url.searchParams.get('page_size'));
          result = { items: records[resource].slice((index - 1) * size, index * size), page: index, page_size: size };
        }
        return route.fulfill({ json: { success: true, operation_id: null, current_version: null, error: null, result } });
      }
      return route.fulfill({ status: 404, body: 'Not found' });
    });
    const search = async (resource, value) => {
      await page.locator('#' + resource + '-search').fill(value);
      await page.locator('#' + resource + '-search-form button[type=submit]').click();
      await expect(page.locator('#' + resource + '-status')).toContainText('matching');
    };
    await page.goto('http://mini-erp.test/');
    await expect(page.locator('#trips-table-body tr')).toHaveCount(25);
    await search('trips', 'cancelled');
    await expect(page.locator('#trips-table-body tr')).toHaveCount(1);
    await expect(page.locator('#trips-table-body')).toContainText('128');
    await page.locator('#vehicles-tab').click();
    await expect(page.locator('#vehicles-table-body tr')).toHaveCount(25);
    await search('vehicles', 'ka-01-ab-0128');
    await expect(page.locator('#vehicles-table-body tr')).toHaveCount(1);
    await expect(page.locator('#vehicles-table-body')).toContainText('KA01AB0128');
    await search('vehicles', 'fleet');
    await page.locator('#vehicles-next').click();
    await expect(page.locator('#vehicles-page-label')).toHaveText('Page 2');
    await expect(page.locator('#vehicles-table-body tr').first()).toContainText('KA01AB0026');
    await search('vehicles', 'no-such-registration');
    await expect(page.locator('#vehicles-status')).toContainText('0 matching');
    await expect(page.locator('#vehicles-next')).toBeDisabled();
    await page.locator('#vehicles-search-clear').click();
    await expect(page.locator('#vehicles-status')).toContainText('Loaded 25');
    await expect(page.locator('#vehicles-page-label')).toHaveText('Page 1');
    delayVehicles = true;
    await page.locator('#vehicles-search').fill('fleet');
    await page.locator('#vehicles-search-form button[type=submit]').click();
    await page.locator('#vehicles-search').fill('KA01AB0129');
    await page.locator('#vehicles-search-form button[type=submit]').click();
    await expect(page.locator('#vehicles-status')).toContainText('1 matching');
    await expect(page.locator('#vehicles-table-body')).toContainText('KA01AB0129');
    failVehicles = true;
    await page.locator('#vehicles-refresh-button').click();
    await expect(page.locator('#vehicles-error')).toContainText('Fixture unavailable');
    await expect(page.locator('#vehicles-table-body tr')).toHaveCount(0);
    failVehicles = false;
    await page.locator('#vehicles-refresh-button').click();
    await expect(page.locator('#vehicles-status')).toContainText('1 matching');
    await page.locator('#drivers-tab').click();
    await expect(page.locator('#drivers-table-body tr')).toHaveCount(25);
    await search('drivers', 'driver128 kumar');
    await expect(page.locator('#drivers-table-body tr')).toHaveCount(1);
    await expect(page.locator('#drivers-table-body')).toContainText('DRV128');
    await page.setViewportSize({ width: 390, height: 844 });
    await expect(page.locator('#drivers-search')).toBeVisible();
    const box = await page.locator('#drivers-search-form').boundingBox();
    assert(box.width <= 390, 'Search controls fit mobile viewport');
    assert.deepEqual(errors, []);
    console.log('Browser checks passed: all three lists, cross-page matches, pagination, clear, stale response, failure/retry and mobile controls.');
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exit(1); });
