'use strict';

const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { test, expect } = require('@playwright/test');

for (const mode of ['new', 'edit']) {
  test(`Customer ${mode} form rejects invalid names and phones before submission`, async ({ page }) => {
    // Use the actual Sales page renderer, including its generated field attributes.
    const html = process.env.CUSTOMER_FORM_FIXTURE
      ? JSON.parse(fs.readFileSync(process.env.CUSTOMER_FORM_FIXTURE, 'utf8'))[mode]
      : execFileSync(process.env.PHP_BINARY || 'php', [path.join(__dirname, 'customer-form.php'), mode], { encoding: 'utf8' });
    const errors = [];
    page.on('console', message => { if (message.type() === 'error') errors.push(message.text()); });
    await page.route('**/*', route => route.fulfill({ body: '', contentType: 'text/plain' }));
    await page.setContent(html);
    for (const [name, value] of Object.entries({ customer_name: 'Example Traders', contact_name: "José O’Connor",
      email_address: 'accounts@example.com', phone_number: '0123456789',
      billing_address_line_1: '12 Market Road', city: 'Bengaluru', country: 'India' })) {
      await page.locator(`[name="${name}"]`).fill(value);
    }
    await page.evaluate(() => {
      window.submitted = false;
      document.querySelector('form[action^="/modules/sales/customers/"]').addEventListener('submit', event => {
        event.preventDefault(); window.submitted = true;
      });
    });
    for (const [name, invalidValues] of Object.entries({
      customer_name: ['0105', '123-456', '3M', '7 Eleven', 'Customer@Home', '---'], contact_name: ['Alex2', 'Alex@Home', '---'],
      phone_number: ['848474', '123456789', '12345678901', '+9876543210', '98765 43210',
        '98765-43210', '(9876543210)', ' 9876543210', '9876543210 ', '１２３４５６７８９０'],
    })) {
      const input = page.locator(`[name="${name}"]`);
      const saved = await input.inputValue();
      for (const value of invalidValues) {
        // Assign directly so maxlength cannot truncate an invalid 11-digit value into a valid one.
        await input.evaluate((element, text) => { element.value = text; }, value);
        expect(await input.evaluate(element => element.checkValidity()), `${name}: ${value}`).toBe(false);
        await page.getByRole('button', { name: 'Save customer', exact: true }).click();
        expect(await page.evaluate(() => window.submitted)).toBe(false);
      }
      await input.fill(saved);
    }
    for (const contact of ['', 'Anne-Marie', "Alex O'Connor", 'अनिता राव']) {
      await page.locator('[name="contact_name"]').fill(contact);
      await page.locator('[name="customer_name"]').fill(contact || 'Example Traders');
      expect(await page.locator('form[action^="/modules/sales/customers/"]').evaluate(form => form.checkValidity())).toBe(true);
    }
    await expect(page.locator('[name="phone_number"]')).toHaveAttribute('inputmode', 'numeric');
    await expect(page.locator('[name="phone_number"]')).toHaveAttribute('maxlength', '10');
    await page.getByRole('button', { name: 'Save customer', exact: true }).click();
    expect(await page.evaluate(() => window.submitted)).toBe(true);
    expect(errors.filter(error => /pattern|regular expression/i.test(error))).toEqual([]);
  });
}
