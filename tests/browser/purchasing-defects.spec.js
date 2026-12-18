import { test, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import path from 'node:path';

const render = () => execFileSync(process.env.PHP_BINARY || 'php', [path.resolve('tests/browser/render.php'), 'purchasing'], { encoding: 'utf8' });
const line = { id: 11, lineno: 1, product_id: 31, product_name: 'Unicode Widget 名', description: 'Custom description', quantity: 2, unitcost: 0, lineamount: 0 };
const order = { id: 1, recordtype: 'order', docno: 'PO-001', vendor_id: 1, status: 'draft', current_version: '2026-12-14T10:00:00.000003', doc_date: '2026-12-10', delivery_addr: 'Warehouse road', payment_terms: 'net_30', entries: [line], total: 0 };
const vendor = id => ({ id, vendor_id: 'V-' + id, name: 'Vendor ' + id, contact: "O'Connor-José", city: 'Hyderabad', country: 'भारत', addr_1: 'Road', status: 'active', payment_terms: 'net_30', current_version: '2026-12-14T10:00:00.000002' });
const permissions = ['purchasing.document:read', 'purchasing.document:create', 'purchasing.document:update', 'purchasing.document:submit', 'purchasing.document:create_receiver', 'purchasing.document:create_invoice', 'inventory.stock:receive', 'purchasing.vendor:read', 'purchasing.vendor:create', 'purchasing.vendor:update'];

async function setup(page, { docs = [order], onRequest } = {}) {
  const calls = [];
  await page.route('http://purchasing.test/**', async route => {
    const req = route.request();
    const url = new URL(req.url());
    if (url.pathname.startsWith('/assets/')) {
      return route.fulfill({ contentType: url.pathname.endsWith('.js') ? 'text/javascript' : 'text/css', body: readFileSync(path.resolve('public' + url.pathname), 'utf8') });
    }
    if (!url.pathname.startsWith('/api/')) return route.fulfill({ contentType: 'text/html', body: render() });
    const resource = url.pathname.replace('/api/purchasing/', '');
    calls.push({ resource, url, payload: req.method() === 'POST' ? req.postDataJSON() : undefined });
    const custom = onRequest ? await onRequest(calls.at(-1)) : undefined;
    let result;
    if (custom !== undefined) {
      if (custom.error) return route.fulfill({ status: custom.status || 409, json: { success: false, error: { message: custom.error } } });
      result = custom;
    } else if (resource === 'context') result = { permissions, receiving_available: true };
    else if (resource === 'documents') result = docs;
    else if (resource.startsWith('documents/')) result = docs.find(d => d.id === Number(resource.split('/')[1]));
    else if (resource === 'references/vendors') result = [{ id: 1, name: 'Vendor', code: 'V-1', status: 'active', payment_terms: 'net_30' }];
    else if (resource === 'references/products') result = [{ product_id: 31, name: 'Widget', active: true }, { product_id: 32, name: 'Inactive item', active: false }];
    else if (resource === 'vendors') result = [vendor(1)];
    else if (resource.startsWith('vendors/')) result = vendor(Number(resource.split('/')[1]));
    else throw new Error('Unhandled fixture API: ' + resource);
    return route.fulfill({ json: { success: true, result } });
  });
  await page.goto('http://purchasing.test/modules/purchasing');
  await expect(page.locator('#purchasing-rows')).toContainText('PO-');
  return calls;
}

test('vendor names and locations validate Unicode and labels match create and view', async ({ page }) => {
  const calls = await setup(page);
  await page.getByRole('button', { name: 'Vendors', exact: true }).click();
  await page.getByRole('button', { name: 'New vendor', exact: true }).click();
  const form = page.locator('#purchasing-vendor');
  for (const text of ['Vendor name *', 'Address line 1 *', 'City *', 'Country *', 'Contact Person', 'Address line 2']) await expect(form.getByText(text, { exact: true })).toBeVisible();
  for (const name of ['contact', 'city', 'state', 'country']) {
    const input = form.locator('[name=' + name + ']');
    await input.evaluate(el => { el.value = '１２３٤٥'; el.dispatchEvent(new Event('input', { bubbles: true })); });
    expect(await input.evaluate(el => el.validity.customError)).toBe(true);
    await input.fill(name === 'contact' ? "O'Connor-José 李" : 'भारत');
    expect(await input.evaluate(el => el.validity.customError)).toBe(false);
  }
  expect(calls.filter(c => c.payload)).toHaveLength(0);
  page.on('dialog', dialog => dialog.accept());
  await form.getByRole('button', { name: 'Cancel' }).click();
  await page.getByRole('button', { name: 'View', exact: true }).click();
  const labels = page.locator('#purchasing-detail-fields dt');
  for (const label of ['Vendor name *', 'Address line 1 *', 'Address line 2', 'Contact Person']) await expect(labels.filter({ hasText: label })).toHaveCount(1);
});

test('vendor search covers all records and resets and preserves filtered pagination', async ({ page }) => {
  const calls = await setup(page, { onRequest: ({ resource, url }) => {
    if (resource !== 'vendors') return;
    const search = url.searchParams.get('search');
    const pageNumber = Number(url.searchParams.get('page'));
    const all = Array.from({ length: 60 }, (_, i) => vendor(i + 1));
    const matches = search ? all.filter(v => (v.name + ' ' + v.vendor_id).includes(search)) : all;
    return matches.slice((pageNumber - 1) * 25, pageNumber * 25);
  } });
  await page.getByRole('button', { name: 'Vendors', exact: true }).click();
  await expect(page.locator('#purchasing-rows tr')).toHaveCount(25);
  await page.getByRole('button', { name: 'Next', exact: true }).click();
  await expect(page.locator('#vendors-page')).toContainText('Page 2');
  await page.locator('#purchasing-search').fill('V-60');
  await expect(page.locator('#purchasing-rows')).toContainText('Vendor 60');
  await expect(page.locator('#vendors-page')).toContainText('Page 1');
  expect(calls.filter(c => c.resource === 'vendors').at(-1).url.searchParams.get('search')).toBe('V-60');
  await page.locator('#purchasing-search').fill('Vendor');
  await expect(page.locator('#purchasing-rows tr')).toHaveCount(25);
  await page.getByRole('button', { name: 'Next', exact: true }).click();
  await expect(page.locator('#vendors-page')).toContainText('Page 2');
  expect(calls.filter(c => c.resource === 'vendors').at(-1).url.searchParams.get('search')).toBe('Vendor');
  await page.locator('#purchasing-search').fill('missing');
  await expect(page.locator('#purchasing-rows')).toContainText('No matching vendors.');
  await expect(page.locator('#vendors-next')).toBeDisabled();
  await page.locator('#purchasing-search').fill('');
  await expect(page.locator('#purchasing-rows tr')).toHaveCount(25);
});

test('fractional quantities are preserved and rejected, inactive products cannot be selected', async ({ page }) => {
  const calls = await setup(page);
  await page.getByRole('button', { name: 'New purchase order', exact: true }).click();
  const form = page.locator('#purchasing-document');
  await expect(form.locator('[name=product_id] option[value="32"]')).toBeDisabled();
  const quantity = form.locator('[name=quantity]');
  for (const value of ['2.4', '0.5', '0', '-1']) {
    await quantity.fill(value);
    await quantity.press('Tab');
    await expect(quantity).toHaveValue(value);
    expect(await quantity.evaluate(el => el.checkValidity())).toBe(false);
  }
  await quantity.fill('2'); await quantity.press('Tab');
  expect(await quantity.evaluate(el => el.checkValidity())).toBe(true);
  expect(calls.filter(c => c.payload)).toHaveLength(0);
});

for (const recordtype of ['order', 'receiver', 'invoice']) {
  test(recordtype + ' details show product names on fresh load', async ({ page }) => {
    await setup(page, { docs: [{ ...order, recordtype }] });
    await page.getByRole('button', { name: 'View', exact: true }).click();
    await expect(page.locator('#purchasing-detail-lines')).toContainText('Unicode Widget 名');
    await expect(page.locator('#purchasing-detail-lines td').nth(1)).toHaveText('Unicode Widget 名');
  });
}

for (const recordtype of ['receiver', 'invoice']) {
  test(recordtype + ' edit loads source date and blocks earlier selection', async ({ page }) => {
    const source = { ...order, id: 2, status: recordtype === 'receiver' ? 'submitted' : 'received', recordtype: recordtype === 'receiver' ? 'order' : 'receiver', doc_date: '2026-12-12' };
    await setup(page, { docs: [{ ...order, recordtype, source_document_id: 2, doc_date: '2026-12-13' }, source] });
    await page.getByRole('button', { name: 'View', exact: true }).first().click();
    await page.getByRole('button', { name: 'Edit draft', exact: true }).click();
    const date = page.locator('#purchasing-document [name=doc_date]');
    await expect(date).toHaveAttribute('min', '2026-12-12');
    await date.fill('2026-12-11');
    expect(await date.evaluate(el => el.validity.rangeUnderflow)).toBe(true);
    await date.fill('2026-12-12');
    expect(await date.evaluate(el => el.checkValidity())).toBe(true);
  });
}

test('blank addresses block submission and both downstream creation actions', async ({ page }) => {
  for (const [recordtype, status, button] of [['order', 'draft', 'Submit order'], ['order', 'submitted', 'Create draft receiver'], ['receiver', 'received', 'Create draft invoice']]) {
    const calls = await setup(page, { docs: [{ ...order, recordtype, status, delivery_addr: ' ' }] });
    await page.getByRole('button', { name: 'View', exact: true }).click();
    await page.getByRole('button', { name: button, exact: true }).click();
    await expect(page.locator('#purchasing-status')).toContainText(/delivery address/i);
    expect(calls.filter(c => c.payload)).toHaveLength(0);
  }
});

test('protected updates preserve retry reference after conflict and display errors', async ({ page }) => {
  const calls = await setup(page, { onRequest: ({ payload }) => payload ? { error: 'This record has changed. Refresh before saving again.' } : undefined });
  await page.getByRole('button', { name: 'View', exact: true }).click();
  await page.getByRole('button', { name: 'Edit draft', exact: true }).click();
  const save = page.getByRole('button', { name: 'Save draft changes', exact: true });
  await save.click();
  await expect(page.locator('#purchasing-status')).toContainText('This record has changed');
  await save.click();
  await expect.poll(() => calls.filter(c => c.payload).length).toBe(2);
  const [first, second] = calls.filter(c => c.payload).map(c => c.payload);
  expect(first.expected_version).toBe('2026-12-14T10:00:00.000003');
  expect(first.action_reference).toMatch(/^[a-zA-Z0-9_-]{1,100}$/);
  expect(second).toEqual(first);
});


test('vendor update sends saved version and a retry reference', async ({ page }) => {
  const calls = await setup(page, { onRequest: ({ payload }) => payload ? { error: 'Vendor changed. Refresh before saving.' } : undefined });
  await page.getByRole('button', { name: 'Vendors', exact: true }).click();
  await page.getByRole('button', { name: 'View', exact: true }).click();
  await page.locator('#purchasing-update [name=status]').selectOption('inactive');
  await page.getByRole('button', { name: 'Save vendor settings', exact: true }).click();
  await expect(page.locator('#purchasing-status')).toContainText('Vendor changed.');
  const payload = calls.find(c => c.payload).payload;
  expect(payload.expected_version).toBe('2026-12-14T10:00:00.000002');
  expect(payload.action_reference).toMatch(/^[a-zA-Z0-9_-]{1,100}$/);
  expect(payload.status).toBe('inactive');
});


test('document filters only appear in Documents and return after switching back', async ({ page }) => {
  await setup(page);
  const type = page.locator('#purchasing-type');
  const state = page.locator('#purchasing-state');
  await expect(type).toBeVisible();
  await expect(state).toBeVisible();
  await type.selectOption('order');
  await state.selectOption('draft');
  await page.getByRole('button', { name: 'Vendors', exact: true }).click();
  await expect(page.locator('#purchasing-heading')).toHaveText('Vendors');
  await expect(type).toBeHidden();
  await expect(state).toBeHidden();
  await expect(page.getByLabel('Search', { exact: true })).toBeVisible();
  await page.getByRole('button', { name: 'Documents', exact: true }).click();
  await expect(type).toBeVisible();
  await expect(state).toBeVisible();
  await expect(type).toHaveValue('order');
  await expect(state).toHaveValue('draft');
});


test('location fields reject letters mixed with numbers and accept alphabetic Unicode names', async ({ page }) => {
  const calls = await setup(page);
  await page.getByRole('button', { name: 'Vendors', exact: true }).click();
  await page.getByRole('button', { name: 'New vendor', exact: true }).click();
  const form = page.locator('#purchasing-vendor');
  await form.locator('[name=name]').fill('Vendor');
  await form.locator('[name=addr_1]').fill('Road');
  await form.locator('[name=city]').fill('Hyderabad');
  await form.locator('[name=country]').fill('India');
  for (const name of ['city', 'state', 'country']) {
    const input = form.locator('[name=' + name + ']');
    for (const value of ['Hyderabad123', 'New York 2', 'भारत१', 'Paris１２', 'Texas@', 'France_']) {
      await input.evaluate((el, text) => { el.value = text; el.dispatchEvent(new Event('input', { bubbles: true })); }, value);
      expect(await input.evaluate(el => el.validity.customError), name + ': ' + value).toBe(true);
      await form.getByRole('button', { name: 'Create vendor', exact: true }).click();
      expect(calls.filter(c => c.payload)).toHaveLength(0);
    }
    for (const value of ['New Delhi', 'Île-de-France', "L’Haÿ-les-Roses", 'भारत', 'தமிழ்நாடு', 'St. John']) {
      await input.fill(value);
      expect(await input.evaluate(el => el.checkValidity()), name + ': ' + value).toBe(true);
    }
  }
});


test('native location validation rejects numbers even without JavaScript input events', async ({ page }) => {
  await setup(page);
  await page.getByRole('button', { name: 'Vendors', exact: true }).click();
  await page.getByRole('button', { name: 'New vendor', exact: true }).click();
  for (const name of ['city', 'state', 'country']) {
    const input = page.locator('#purchasing-vendor [name=' + name + ']');
    for (const value of ['Hyderabad123', 'New York 2', 'भारत१', 'Paris１２', '123']) {
      const invalid = await input.evaluate((element, text) => {
        element.setCustomValidity('');
        element.value = text;
        return element.validity.patternMismatch;
      }, value);
      expect(invalid, name + ': ' + value).toBe(true);
    }
    for (const value of ['New Delhi', 'Île-de-France', 'L’Haÿ-les-Roses', 'भारत', 'தமிழ்நாடு']) {
      expect(await input.evaluate((element, text) => { element.value = text; return element.checkValidity(); }, value), name + ': ' + value).toBe(true);
    }
  }
});


test('location fields block number keystrokes and reject invalid pasted text', async ({ page }) => {
  await setup(page);
  await page.getByRole('button', { name: 'Vendors', exact: true }).click();
  await page.getByRole('button', { name: 'New vendor', exact: true }).click();
  for (const name of ['city', 'state', 'country']) {
    const input = page.locator('#purchasing-vendor [name=' + name + ']');
    await input.fill('New Delhi');
    await input.press('End');
    await input.pressSequentially('123');
    await expect(input).toHaveValue('New Delhi');
    await expect(page.locator('#purchasing-status')).toContainText('accepts letters');
    await input.selectText();
    await input.pressSequentially('Paris１２३');
    await expect(input).toHaveValue('Paris');
    for (const value of ['London123', 'भारत१', 'Texas@']) {
      const prevented = await input.evaluate((element, text) => {
        const data = new DataTransfer(); data.setData('text/plain', text);
        const event = new ClipboardEvent('paste', { clipboardData: data, bubbles: true, cancelable: true });
        element.dispatchEvent(event);
        return event.defaultPrevented;
      }, value);
      expect(prevented).toBe(true);
      await expect(input).toHaveValue('Paris');
    }
    const accepted = await input.evaluate(element => {
      const data = new DataTransfer(); data.setData('text/plain', 'தமிழ்நாடு');
      const event = new ClipboardEvent('paste', { clipboardData: data, bubbles: true, cancelable: true });
      element.dispatchEvent(event); return !event.defaultPrevented;
    });
    expect(accepted).toBe(true);
    await input.press('Backspace');
    await input.fill('Île-de-France');
    await expect(input).toHaveValue('Île-de-France');
  }
});
