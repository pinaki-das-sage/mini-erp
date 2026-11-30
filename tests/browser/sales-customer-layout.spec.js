'use strict';

const fs = require('node:fs');
const path = require('node:path');
const { test, expect } = require('@playwright/test');

const root = path.resolve(__dirname, '../..');
const template = fs.readFileSync(path.join(root, 'views/sales/customers/list.tpl'), 'utf8');
const tableHeader = template.match(/<table\b[\s\S]*?<tbody>/)[0];

async function openCustomers(page) {
  await page.setContent(`<div class="app-layout"><aside class="sidebar">Sales</aside><main>
    <h1>Customers</h1><div class="sales-customer-list">
      <div class="sales-customer-toolbar"><a href="#">Back to Sales</a><a class="button" href="#">New customer</a></div>
      <div class="panel"><form><div class="sales-customer-filters">
        <label>Search customers<input placeholder="Customer code or name"></label>
        <label>Status<select name="is_active"><option value="">All</option><option value="T">Active</option><option value="F">Inactive</option></select></label>
      </div><button type="button">Search</button></form></div>
      <div class="table-scroll">${tableHeader}</tbody></table></div>
    </div></main></div>`);
  await page.addStyleTag({ content: fs.readFileSync(path.join(root, 'public/assets/app.css'), 'utf8') });
  await page.evaluate(() => {
    const customers = [
      { code: 'CUST-001', name: 'Mohan', city: 'Bengaluru', active: false, balance: '5.25' },
      { code: 'CUST-0023', name: 'Example Traders', city: 'Bengaluru', active: true, balance: '1520.00' },
      { code: 'CUST-999999999999999', name: 'LongCustomerNameWithoutAnySpaces'.repeat(8),
        city: 'LongCityNameWithoutSpaces'.repeat(4), active: true, balance: '9999999999999999.99' },
    ];
    const select = document.querySelector('[name="is_active"]');
    function update() {
      const rows = customers.filter(customer => !select.value || customer.active === (select.value === 'T'));
      document.querySelector('tbody').innerHTML = rows.map(customer => `<tr>
        <td><a href="#">${customer.code}</a></td><td>${customer.name}</td><td>${customer.city}</td>
        <td><span class="sales-status sales-status--${customer.active ? 'success' : 'neutral'}">${customer.active ? 'Active' : 'Inactive'}</span></td>
        <td>${customer.balance}</td></tr>`).join('');
    }
    select.addEventListener('change', update);
    update();
  });
}

for (const width of [1440, 390]) {
  test(`customer columns stay consistent for All, Active and Inactive at ${width}px`, async ({ page }) => {
    await page.setViewportSize({ width, height: 1000 });
    await openCustomers(page);
    let originalWidths;
    for (const status of ['', 'T', 'F']) {
      await page.getByRole('combobox', { name: 'Status', exact: true }).selectOption(status);
      await expect(page.locator('thead th')).toHaveText(['Customer code', 'Customer name', 'City', 'Status', 'Amount owed']);
      const columns = await page.locator('thead th').evaluateAll(headers => headers.map(header => header.getBoundingClientRect().width));
      originalWidths ??= columns;
      columns.forEach((size, index) => expect(Math.abs(size - originalWidths[index])).toBeLessThan(1));
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
      const table = page.locator('.sales-customer-table');
      const scroll = page.locator('.table-scroll');
      if (width === 1440) {
        expect((await table.boundingBox()).width).toBeLessThanOrEqual((await scroll.boundingBox()).width + 1);
      } else {
        expect(await scroll.evaluate(element => element.scrollWidth > element.clientWidth)).toBe(true);
        await scroll.evaluate(element => { element.scrollLeft = element.scrollWidth; });
        const lastHeader = await page.getByRole('columnheader', { name: 'Amount owed' }).boundingBox();
        const container = await scroll.boundingBox();
        expect(lastHeader.x + lastHeader.width).toBeLessThanOrEqual(container.x + container.width + 1);
      }
      for (const code of await page.locator('tbody td:first-child a').all()) {
        expect(await code.evaluate(element => element.getClientRects().length)).toBe(1);
      }
    }
  });
}
