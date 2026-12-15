# Numeric purchasing IDs

Stop purchasing writes, back up the database, then run:

    php bin/console.php migrate purchasing

Deploy the matching purchasing PHP, JavaScript and OpenAPI changes together.
Do not edit migrations 001-008 or reset their migration records.

Migration 009 changes vendor/document/entry ID, document VENDOR_ID and
SOURCE_DOC_ID, and entry DOC_ID to NUMBER(15). CNYID was already NUMBER(10).
Sequences generate increasing IDs independently for vendors, documents and
entries; gaps after failed transactions or sequence caching are normal.

Existing rows are remapped, with links preserved within each company. Migration
009 retains the original keys in LEGACY_* columns. Migration 011 removes those
columns without adding any table; deploy its matching PurchasingDocumentModel
update at the same time. Numeric IDs, composite primary keys, foreign keys,
sequences, and existing Inventory movement rows remain unchanged.

After migration 011, receiving passes the numeric entry ID to Inventory's text
source_id parameter. Already Received documents return without posting stock
again. Do not reset historical Received documents to Draft: their earlier stock
movements may use the old random or PUR_ENTRY_<id> source keys.

Vendor business codes, document numbers, ORDER_ID/RECEIVER_ID/INVOICE_ID string
type keys, product IDs, and shared user audit IDs are unchanged.

API clients must refetch IDs after migration: old URLs and saved internal IDs
are replaced. JSON ID, document vendor_id, source_document_id, entry doc_id,
entry update id and remove_entry_ids values are now numbers. Vendor vendor_id
is still a business code string. URL/query IDs are decimal digits.

Oracle DDL commits implicitly. If migration 009 fails partway, stop and inspect
the database against the ordered statements in 009_numeric_ids.php before
following the project's DDL recovery procedure. Do not retry by clearing the
migration record without reconciling partially applied changes.
