const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { yaml } = require('../../../node_modules/playwright-core/lib/utilsBundle.js');
const spec = yaml.parse(fs.readFileSync(path.resolve(__dirname, '../../../public/openapi.yaml'), 'utf8'), { uniqueKeys: true });
const schemas = spec.components.schemas;

test('purchase order create and update omit invoice-only fields', () => {
  for (const schema of [schemas.OrderCreate, schemas.PurchaseDocumentUpdate]) {
    assert.equal(schema.additionalProperties, false);
    for (const field of ['duedate', 'amountdue', 'invoice_id', 'receiver_id']) assert.equal(schema.properties[field], undefined);
  }
  for (const field of ['vendor_id', 'doc_date', 'vendor_ref', 'delivery_addr', 'notes', 'entries', 'remove_entry_ids']) assert(schemas.PurchaseDocumentUpdate.properties[field]);
});
test('quantity and price contracts match whole units and nonnegative costs', () => {
  for (const schema of [schemas.DocumentEntryCreate, schemas.DocumentEntryUpdate]) {
    assert.equal(schema.properties.quantity.type, 'integer');
    assert.equal(schema.properties.quantity.minimum, 1);
    assert.equal(schema.properties.quantity.maximum, 9999999999);
    assert.equal(schema.properties.unitcost.minimum, 0);
    assert.equal(schema.properties.unitcost.multipleOf, 0.01);
  }
});
test('protected updates expose paired metadata and read versions', () => {
  for (const schema of [schemas.VendorUpdate, schemas.PurchaseDocumentUpdate]) {
    assert.deepEqual(schema.required, ['expected_version', 'action_reference']);
    assert.equal(schema.properties.expected_version.type, 'string');
    assert.equal(schema.properties.action_reference.maxLength, 100);
    assert.deepEqual(schema.dependentRequired.expected_version, ['action_reference']);
    assert.deepEqual(schema.dependentRequired.action_reference, ['expected_version']);
  }
  assert.equal(schemas.Vendor.allOf[1].properties.current_version.readOnly, true);
  for (const schema of schemas.PurchaseDocument.oneOf) assert.equal(schema.properties.current_version.readOnly, true);
  assert.equal(schemas.PurchaseDocumentEntry.properties.product_name.readOnly, true);
});


test('vendor location contracts accept alphabetic names and reject alphanumeric input', () => {
  for (const schema of [schemas.VendorFields, schemas.VendorCreate]) {
    for (const field of ['city', 'state', 'country']) {
      const pattern = new RegExp(schema.properties[field].pattern, 'u');
      for (const value of ['Hyderabad123', 'New York 2', 'भारत१', 'Paris１２', 'Texas@', 'France_']) assert.equal(pattern.test(value), false, field + ': ' + value);
      for (const value of ['New Delhi', 'Île-de-France', 'L’Haÿ-les-Roses', 'भारत', 'தமிழ்நாடு']) assert.equal(pattern.test(value), true, field + ': ' + value);
    }
    assert.equal(new RegExp(schema.properties.state.pattern, 'u').test(''), true);
  }
});
