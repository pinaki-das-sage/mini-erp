const { test, expect } = require('@playwright/test');
const { execFileSync } = require('node:child_process');
const path = require('node:path');

const render = () => execFileSync(process.env.PHP_BINARY || 'php', [
  path.resolve('tests/browser/render.php'), 'purchasing', '',
], { encoding: 'utf8' });
const permissions = ['purchasing.document:read', 'purchasing.document:create', 'purchasing.document:update',
  'purchasing.document:submit', 'purchasing.document:create_receiver', 'purchasing.document:create_invoice',
  'purchasing.vendor:read', 'purchasing.vendor:create', 'purchasing.vendor:update', 'inventory.stock:receive'];
const documentRecord = {
  id: 101, docno: 'PO-001', recordtype: 'order', vendor_id: 1,
  doc_date: '2026-11-26', status: 'draft', payment_terms: 'net_30', total: 12,
  entries: [{ id: 201, lineno: 1, product_id: 1, description: '<img src=x onerror=alert(1)>', quantity: 2, unitcost: 6, lineamount: 12, notes: null }],
};
async function api(page, { documents = [], grants = permissions, receivingAvailable = true, post } = {}) {
  await page.route('**/modules/purchasing', route => route.fulfill({ contentType: 'text/html', body: render() }));
  await page.route('**/api/purchasing/**', async route => {
    const request = route.request();
    const resource = new URL(request.url()).pathname.split('/api/purchasing/')[1];
    if (request.method() === 'POST') return post(route, resource, request.postDataJSON());
    let result;
    if (resource === 'context') result = { permissions: grants, receiving_available: receivingAvailable };
    else if (resource === 'references/vendors') result = [{ id: 1, name: 'Supplier', code: 'V-001', status: 'active', payment_terms: 'net_30' }];
    else if (resource === 'references/products') result = [{ product_id: 1, name: 'Product A', sku: 'A', active: true }];
    else if (resource === 'documents') result = documents;
    else if (resource.startsWith('documents/')) result = documents.find(doc => doc.id === Number(resource.split('/')[1]));
    else if (resource === 'vendors') result = [];
    else throw new Error('Unexpected purchasing request: ' + resource);
    return route.fulfill({ json: { success: true, result } });
  });
}

test('draft creation sends numeric lines and CSRF and preserves input after rejection', async ({ page }) => {
  let payload, csrf;
  await api(page, { post: async (route, resource, body) => {
    expect(resource).toBe('documents'); payload = body; csrf = route.request().headers()['x-csrf-token'];
    await route.fulfill({ status: 409, json: { success: false, error: { message: 'Product is no longer available.' } } });
  } });
  await page.goto('/modules/purchasing');
  await page.getByRole('button', { name: 'New purchase order', exact: true }).click();
  await expect(page.getByLabel('Document number')).toHaveAttribute('readonly', '');
  await page.getByRole('combobox', { name: 'Vendor *', exact: true }).selectOption('1');
  await page.getByLabel('Order date *', { exact: true }).fill('2026-11-26');
  await page.getByRole('combobox', { name: 'Inventory product *', exact: true }).selectOption('1');
  await page.getByLabel('Quantity (whole units) *', { exact: true }).fill('2');
  await page.getByLabel('Unit cost *', { exact: true }).fill('6');
  await expect(page.locator('#purchasing-total')).toHaveText('12.00');
  await page.getByRole('button', { name: 'Add line', exact: true }).click();
  await expect(page.locator('.purchasing-line')).toHaveCount(2);
  await page.getByRole('button', { name: 'Remove line', exact: true }).last().click();
  await page.getByRole('button', { name: 'Create draft', exact: true }).click();
  await expect(page.locator('#purchasing-status')).toHaveText('Product is no longer available.');
  expect(payload).toEqual({ recordtype: 'order', vendor_id: 1, doc_date: '2026-11-26', payment_terms: 'net_30',
    vendor_ref: '', delivery_addr: '', notes: '',
    entries: [{ lineno: 1, product_id: 1, description: 'Product A', quantity: 2, unitcost: 6, notes: '' }],
  });
  expect(csrf).toBe('browser-fixture-token');
  await expect(page.getByLabel('Description *', { exact: true })).toHaveValue('Product A');
  await expect(page.getByRole('button', { name: 'Create draft', exact: true })).toBeEnabled();
});

test('details escape saved text and submission preserves the server error', async ({ page }) => {
  let payload;
  await api(page, { documents: [documentRecord], post: async (route, resource, body) => {
    expect(resource).toBe('documents/101'); payload = body;
    await route.fulfill({ status: 403, json: { success: false, error: { message: 'You do not have permission for this operation.' } } });
  } });
  await page.goto('/modules/purchasing');
  await page.getByRole('button', { name: 'View', exact: true }).click();
  await expect(page.locator('#purchasing-detail-lines')).toContainText('<img src=x onerror=alert(1)>');
  await expect(page.locator('#purchasing-detail-lines img')).toHaveCount(0);
  page.once('dialog', dialog => dialog.accept());
  await page.getByRole('button', { name: 'Submit order', exact: true }).click();
  await expect(page.locator('#purchasing-status')).toContainText('You do not have permission');
  expect(payload).toEqual({ status: 'submitted' });
});

test('vendor creation omits generated code and blank contacts', async ({ page }) => {
  let payload;
  await api(page, { post: async (route, resource, body) => {
    expect(resource).toBe('vendors'); payload = body;
    await route.fulfill({ json: { success: true, result: { id: 1 } } });
  } });
  await page.goto('/modules/purchasing');
  await page.getByRole('button', { name: 'Vendors', exact: true }).click();
  await page.getByRole('button', { name: 'New vendor', exact: true }).click();
  for (const [label, value] of [['Vendor name', 'Supplier'], ['Address line 1', '1 Main St'], ['City', 'Chennai'], ['Country', 'India']]) {
    await page.getByLabel(label, { exact: true }).fill(value);
  }
  await page.getByRole('button', { name: 'Create vendor', exact: true }).click();
  await expect(page.locator('#purchasing-status')).toHaveText('Vendor created.');
  expect(payload).toEqual({ name: 'Supplier', addr_1: '1 Main St', city: 'Chennai', country: 'India', status: 'active', payment_terms: 'net_30' });
  await expect(page.locator('#purchasing-list')).toBeVisible();
});

for (const [record, button, status] of [
  [{ ...documentRecord }, 'Submit order', 'submitted'],
  [{ ...documentRecord, id: 102, docno: 'RCV-001', recordtype: 'receiver', source_document_id: 101 }, 'Receive all items into W01', 'received'],
  [{ ...documentRecord, id: 103, docno: 'INV-001', recordtype: 'invoice', source_document_id: 102 }, 'Submit invoice', 'submitted'],
]) {
  test(button + ' refreshes the saved state and locks further edits', async ({ page }) => {
    const saved = structuredClone(record);
    await api(page, { documents: [saved], post: async (route, resource, body) => {
      expect(resource).toBe('documents/' + saved.id); expect(body).toEqual({ status });
      saved.status = status;
      await route.fulfill({ json: { success: true, result: { id: saved.id, status } } });
    } });
    await page.goto('/modules/purchasing');
    await page.getByRole('button', { name: 'View', exact: true }).click();
    if (button === 'Submit order') page.once('dialog', dialog => dialog.accept());
    await page.getByRole('button', { name: button, exact: true }).click();
    await expect(page.locator('#purchasing-detail-state')).toContainText(status === 'received' ? 'Received' : 'Submitted');
    await expect(page.getByRole('button', { name: 'Edit draft', exact: true })).toHaveCount(0);
    await expect(page.getByRole('button', { name: button, exact: true })).toHaveCount(0);
  });
}

test('read-only users cannot create or submit orders', async ({ page }) => {
  await api(page, { documents: [documentRecord], grants: ['purchasing.document:read'] });
  await page.goto('/modules/purchasing');
  await expect(page.getByRole('button', { name: 'New purchase order', exact: true })).toBeDisabled();
  await page.getByRole('button', { name: 'View', exact: true }).click();
  await expect(page.getByRole('button', { name: 'Submit order', exact: true })).toBeDisabled();
  await expect(page.getByRole('button', { name: 'Edit draft', exact: true })).toHaveCount(0);
});


test('receiving stays disabled when the Inventory integration is unavailable', async ({ page }) => {
  await api(page, { documents: [{ ...documentRecord, id: 102, recordtype: 'receiver', source_document_id: 101 }], receivingAvailable: false });
  await page.goto('/modules/purchasing');
  await page.getByRole('button', { name: 'View', exact: true }).click();
  await expect(page.getByRole('button', { name: 'Receive all items into W01', exact: true })).toBeDisabled();
  await expect(page.locator('#purchasing-integration-note')).toContainText('StockReceiptService');
});
