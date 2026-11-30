'use strict';

const fs = require('node:fs');
const path = require('node:path');
const { test, expect } = require('@playwright/test');

async function openQuote(page, customerCode = 'CUST-001') {
  const row = `<tr data-document-line>
    <td><span data-line-number>1</span><input type="hidden" name="lines[0][line_id]" value=""></td>
    <td><select aria-label="Product ID" name="lines[0][product_id]" required>
      <option value="">Select a product</option>
      <option value="163">SKU-A — 163</option><option value="164">SKU-B — 164</option>
    </select></td>
    <td><input name="lines[0][description]" value="Item"></td>
    <td><input name="lines[0][quantity]" value="1" data-quantity></td>
    <td><input name="lines[0][unit_price]" value="2.50" data-price></td>
    <td><output data-line-amount></output></td>
    <td><button type="button" data-move="up">Up</button><button type="button" data-move="down">Down</button>
      <button type="button" data-remove-line>Remove</button></td>
  </tr>`;
  await page.setContent(`<form id="document-form">
    <label>Customer<select name="customer_code" required>
      <option value="">Select a customer</option>
      <option value="CUST-001">Example Traders — CUST-001</option>
      <option value="CUST-002">Example Traders — CUST-002</option>
    </select></label>
    <table><tbody data-document-lines>${row}</tbody></table>
    <button type="button" data-add-line>Add item</button><output data-document-total></output>
    <p data-items-error hidden>Add at least one item line.</p><button type="submit">Save Draft</button></form>
    <template id="document-line-template">${row}</template>`);
  await page.addScriptTag({ content: fs.readFileSync(path.resolve(__dirname, '../../public/assets/sales/documents.js'), 'utf8') });
  await page.evaluate(customerCode => {
    document.querySelector('[name="customer_code"]').value = customerCode;
    window.savedLines = null;
    document.querySelector('form').addEventListener('submit', event => {
      if (!event.defaultPrevented) window.savedLines = Object.fromEntries(new FormData(event.target));
      event.preventDefault();
    });
  }, customerCode);
}

test('a product selection is required and submits its numeric ID', async ({ page }) => {
  await openQuote(page);
  await page.getByRole('button', { name: 'Save Draft' }).click();
  expect(await page.evaluate(() => window.savedLines)).toBeNull();
  await page.getByLabel('Product ID', { exact: true }).selectOption({ label: 'SKU-A — 163' });
  await page.getByRole('button', { name: 'Save Draft' }).click();
  expect(await page.evaluate(() => window.savedLines['lines[0][product_id]'])).toBe('163');
});

test('the customer dropdown requires a choice and distinguishes duplicate names by code', async ({ page }) => {
  await openQuote(page, '');
  await page.getByLabel('Product ID', { exact: true }).selectOption('163');
  await page.getByRole('button', { name: 'Save Draft' }).click();
  expect(await page.evaluate(() => window.savedLines)).toBeNull();
  await page.getByRole('combobox', { name: 'Customer', exact: true })
    .selectOption({ label: 'Example Traders — CUST-002' });
  await page.getByRole('button', { name: 'Save Draft' }).click();
  expect(await page.evaluate(() => window.savedLines.customer_code)).toBe('CUST-002');
});

test('added dropdowns focus correctly and keep their selections when lines move or are removed', async ({ page }) => {
  await openQuote(page);
  await page.getByLabel('Product ID', { exact: true }).selectOption('163');
  await page.getByRole('button', { name: 'Add item' }).click();
  const rows = page.locator('[data-document-line]');
  await expect(rows).toHaveCount(2);
  await expect(rows.nth(1).getByLabel('Product ID', { exact: true })).toBeFocused();
  await expect(rows.nth(1).getByLabel('Product ID', { exact: true })).toHaveValue('');
  await expect(rows.first().getByLabel('Product ID', { exact: true })).toHaveValue('163');
  await rows.nth(1).getByLabel('Product ID', { exact: true }).selectOption('164');
  await rows.nth(1).getByRole('button', { name: 'Up', exact: true }).click();
  await expect(rows.first().getByLabel('Product ID', { exact: true })).toHaveValue('164');
  await expect(rows.first().getByLabel('Product ID', { exact: true })).toHaveAttribute('name', 'lines[0][product_id]');
  await rows.nth(1).getByRole('button', { name: 'Remove', exact: true }).click();
  await page.getByRole('button', { name: 'Save Draft' }).click();
  const saved = await page.evaluate(() => window.savedLines);
  expect(saved['lines[0][product_id]']).toBe('164');
  expect(saved['lines[1][product_id]']).toBeUndefined();
});
