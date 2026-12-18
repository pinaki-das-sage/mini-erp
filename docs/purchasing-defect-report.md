# Purchasing defect investigation and verification

Source: `ui_defect_tracker_with_all_defects.xlsx`, all three sheets read (Overview, Defects, empty purchasing). Eighteen defects, six Critical. No production database changes authorized or executed.

## Architecture and rules

PHP controllers validate JSON and delegate to purchasing models over the shared Oracle Connection/TransactionManager. Smarty templates and `public/assets/purchasing/purchasing.js` implement the browser. Browser and bearer routes use the same controllers. Vendor -> Draft order -> Submitted order -> Draft receiver -> Received receiver -> Draft invoice -> Submitted invoice; downstream headers/lines are copied on the server. Inventory StockReceiptService joins the purchasing transaction. Existing source uniqueness and immutable receipt-line identities protect stock from duplicate posting.

`docs/coding-conventions.md` and `docs/team-2-purchasing.md` require positive integer quantities, unique product lines, active products, and **nonnegative** prices with two decimals. Zero unit costs are therefore intentional; invoice validation must accept a zero total consistently. Do not change historical quantities by rounding. Oracle row-lock/race verification requires an isolated Oracle environment.

## Defect-to-code mapping (recorded before implementation)

| ID | Component / relevant files | Root cause | Proposed solution |
| --- | --- | --- | --- |
| UI-001 | purchasing.js, vendor.tpl | Generic detail label derives Contact from key | Explicit matching Contact Person labels |
| UI-002 | VendorController.php, purchasing.js | Length-only contact validation | Unicode letter presence validation, preserve punctuation/spaces |
| UI-003 | VendorController.php, purchasing.js | Length-only location validation | Same validation for city/state/country on client/server |
| UI-006 | PurchasingDocumentModel.php, purchasing.js, document.tpl | Submission ignores blank address | Require nonblank address at submission; retain incomplete order drafts |
| UI-007 | PurchasingDocumentModel.php, purchasing.js | Source copy accepts blank address | Validate source address before downstream creation |
| UI-008 | same | Same source-copy gap for invoices | Same authoritative source-address check |
| UI-009 | purchasing.js, VendorModel.php | UI only filters loaded 25; API already supports dataset search | Debounced search parameter with page reset, paging and stale-response protection |
| UI-010 | vendor.tpl, purchasing.js | Generated labels and no required markers | Explicit matching labels and asterisks |
| UI-011 | purchasing.js, PurchasingDocumentModel.php | Product options and lookup omit active guard | Disable inactive/unverified choices, validate server lifecycle |
| UI-013 | Quantity.php, purchasing.js, document.tpl | Intentional rounding conflicts with whole-unit requirements | Reject decimals without changing input |
| UI-014 | PurchasingDocumentModel.php, purchasing.js | Detail depends on unpopulated product cache | Tenant-scoped join in existing document query, return product_name |
| UI-015 | PurchasingDocumentModel.php | Invoice alone requires positive total | Permit nonnegative total per documented nonnegative price rule |
| UI-016 | purchasing.js | Edit does not resolve saved source | Fetch saved source for edit and apply source date minimum |
| API-001 | PurchasingDocumentModel.php | requireProduct checks existence/warehouse only | Active checks at create/update/submit/receiver create and receive |
| API-002 | PurchasingDocumentController.php, PurchasingDocumentModel.php | Only line numbers checked | Create duplicate guard and final persisted product-set validation on update |
| API-003 | Quantity.php | Fractional input silently rounded | Shared strict integer validation on API and stored values |
| API-004 | VendorController/Model.php, PurchasingDocumentController/Model.php, shared ActionExecutor.php | No concurrency or retry envelope in purchasing | Use existing audit timestamps as opaque version tokens and the shared action executor in one transaction; opt-in metadata pair for legacy compatibility; UI sends both. No database changes. |
| API-005 | PurchasingDocumentController.php, public/openapi.yaml | Order create permits invoice due date | Reject invoice-only create/update fields and align OpenAPI |

## Execution results

The original quantity regression was reproduced before implementation: two failures showed fractional JSON and stored values being rounded. Those tests pass after the fix. Other defects were traced in the affected code and verified with the regression cases below. Tests use local fixtures and Connection doubles; no live database was modified.

Final validation completed under PHP 8.4.28 and Node 24.22.3. The earlier PHP 8.5 attempt failed the repository's explicit 8.4 guard; a temporary extracted PHP 8.4 runtime with native extensions resolved that environment issue without changing project requirements or the system installation.

| Check | Result |
| --- | --- |
| Full PHP unit suite | PASS: 808 tests, 5,141 assertions |
| Purchasing PHP regressions | 24 passed, 214 assertions |
| Purchasing Playwright browser regressions | PASS: 11 tests |
| Purchasing OpenAPI, browser configuration and Bruno contracts | PASS: 14 tests (including 3 purchasing schema tests) |
| Purchasing browser API route checks | PASS: 12 checks |
| PHP lint, purchasing JavaScript syntax, diff whitespace | PASS |
| Existing Sales OpenAPI suite | 20 passed, 1 pre-existing failure: schema traversal mistakes `StockMovement.properties.type` (a valid property definition) for a JSON Schema type keyword. Confirmed identical in HEAD and the modified document. |
| Oracle two-session race / migration / real stock integration | Not executed: no isolated Oracle test database was provided; no migration is required or present. |

## Final defect status

The root causes and affected source files are mapped above. Paths in that table are relative to `src/purchasing/` for controllers/models, `public/assets/purchasing/` for JavaScript, and `views/purchasing/` for templates.

`P` below means `tests/unit/purchasing/PurchasingDefectsTest.php`; `B` means `tests/browser/purchasing-defects.spec.js`; `M` means `tests/unit/purchasing/MutationTest.php`; `Q` means `tests/unit/purchasing/QuantityTest.php`; `O` means `tests/unit/purchasing/purchasing-openapi.test.cjs`.

| Defect | Implemented change | Regression evidence | Status |
| --- | --- | --- | --- |
| UI-001 | Explicit Contact Person label in create and view | B: matching labels | FIXED |
| UI-002 | Unicode letter-presence guard in vendor controller and browser; spaces, apostrophes, hyphens and Unicode preserved | P: numeric rejection and Unicode acceptance; B: form validity | FIXED |
| UI-003 | Same guard on city/state/country on both tiers | P: each field, valid alphabetic international locations; B: each input | FIXED |
| UI-006 | Nonblank delivery address required at order submission; incomplete Draft orders remain allowed | P: null/empty/whitespace rejection and valid submission; B: blocked submission | FIXED |
| UI-007 | Source address checked before creating a receiver | P: missing source address rejection; B: blocked receiver creation | FIXED |
| UI-008 | Source address checked before creating an invoice; submission also checks | P: missing source address rejection and valid invoice creation; B: blocked creation | FIXED |
| UI-009 | Browser sends debounced server-side name/code search, resets page, retains search while paging, and ignores old responses | P: bound company-scoped SQL and pagination; B: 60-vendor fixture, later-page code, paging, empty search/results | FIXED |
| UI-010 | Explicit matching vendor/address labels; mandatory fields display * | B: create/view labels and markers | FIXED |
| UI-011 | Inactive and unverified product options disabled; payload and server guards reject inactive choices | P: create/update/submit/receiver validation; B: inactive option disabled | FIXED |
| UI-013 | Removed input/payload rounding; native integer step and explicit validity errors | Q and P: fractions, zero, negatives, bounds, valid integers; B: input retains exact invalid value | FIXED |
| UI-014 | Existing document SELECT joins product name by company/product; UI reads returned name | P: one scoped query for each type; B: fresh-load names for order/receiver/invoice | FIXED |
| UI-015 | Zero-total invoice accepted under documented nonnegative-price rule; negative prices remain invalid | P: zero-cost order submission, receipt stock posting via real Inventory service with Connection double, invoice creation/submission | FIXED |
| UI-016 | Edit resolves persisted source and applies its date minimum; server checks retained | P: earlier date rejected and equal date accepted; B: receiver and invoice edit date limits | FIXED |
| API-001 | Product active flag enforced for order create/update/submit, receiver create and receiving; historical received products can still be invoiced | P: lifecycle rejections with rollback; valid receiving and invoice paths | FIXED |
| API-002 | Create rejects repeated product IDs; update validates final persisted set, including unchanged lines | P: different line numbers with same product, partial update rollback | FIXED |
| API-003 | Shared quantity helper rejects fractional input and stored fractions | Q and P: create/update invalid quantities return 400 VALIDATION_ERROR | FIXED |
| API-004 | Existing audit timestamp tokens checked under locks; guarded monotonically advancing timestamp updates; shared action executor saves result/audit atomically; UI supplies both metadata fields | M: original-result replay, payload/record conflicts, authorization, zero-row conflict/rollback, one transaction; P: stale vendor/document 409; B: both forms send tokens and retry preserves reference | PARTIALLY FIXED |
| API-005 | Purchase-order create/update reject invoice-only fields; OpenAPI updated to match editable header/line fields, quantities, prices and retry metadata | P: unsupported create/update fields return 400; O: contracts match | FIXED |

API-004 remains PARTIALLY FIXED until two actual Oracle sessions verify timestamp precision/monotonicity, locks, same-reference races, and shared Inventory rollback in an isolated test schema. Local tests verify orchestration, not Oracle execution. For compatibility, legacy API clients may omit both metadata fields and retain last-write-wins behavior; clients needing stale-write/retry protection must send both. The browser always does.

## Database impact

**No database changes and no migrations.** The task-created `011_record_versions.php` draft was removed without being applied. Existing migrations, including `010_automatic_numbering.php`, remain unchanged. Concurrency uses existing `WHENMODIFIED`/`WHENCREATED` timestamps and existing shared `ME_ACTIONS`/`ME_AUDIT` storage. All actual verification ran against local test doubles/fixtures; no production data was touched.

## Remaining risks and manual retest

- Deploy backend and purchasing JavaScript together so clients receive and return the opaque `current_version` string. Copy it unchanged to `expected_version`; also send an `action_reference`. A successful edit returns the new token. An unchanged retry returns the original saved result before current-version checks; a changed request using the same reference returns 409.
- Timestamp versions cover purchasing writes through these models. Out-of-band database writers must maintain the existing audit timestamp convention. Legacy metadata-free clients intentionally do not gain stale-client protection.
- Old fractional source quantities now produce validation errors instead of being silently changed. Old submitted/received documents with missing addresses cannot produce new downstream documents. Any historical-data correction needs a separately reviewed business process; this task performs none.
- Zero-value invoices are supported because the existing purchasing brief explicitly permits nonnegative prices. No ledger posting behavior was added or changed.
- Existing floating-point money calculations remain; exact-money refactoring is outside these defects.

Use a disposable test environment with active/inactive inventory products, an active vendor, and more than 25 vendors. Do not perform this workflow on production data.

1. Create a vendor with `O'Connor-José` or a Unicode name and international locations. Confirm matching labels and * markers in Create/View. Try numeric-only contact/city/state/country and confirm visible validation errors.
2. Search for a vendor name/code initially on page 2 or later. Verify page reset, matching results across pages, empty results, and clearing search.
3. Create a Draft order. Confirm inactive products are disabled; duplicate products, decimal/zero/negative quantities and negative costs fail. Confirm integer quantities and zero costs succeed.
4. Save an incomplete Draft order with a blank address, then submit: expect an address error. Add its address and submit successfully.
5. Create/receive the full order, create its invoice and submit it with zero costs. Confirm stock increases exactly once and invoice total/amount due are zero. Repeat with a nonzero price.
6. Reopen Draft receiver/invoice forms. Confirm dates before the source are unavailable and equal/later dates save. Attempt an earlier date through the API and expect 400.
7. Refresh the browser and view an order, receiver and invoice: product names should appear without previously opening an editor.
8. GET the same vendor/Draft document in two clients. Update A with its version/reference; update B with the stale token and a new reference: expect 409 STALE_VERSION and unchanged data. Retry A unchanged with its original reference: expect the original response; change its payload using the same reference: expect 409 DUPLICATE_ACTION_CONFLICT.
9. POST an order with `duedate` or invoice-only fields and expect 400 VALIDATION_ERROR. Repeat for update. Check the purchasing OpenAPI examples/contracts.
10. In an isolated Oracle environment, run two-session update/receive/retry races and a later-line Inventory failure. Verify a single stock effect and complete transactional rollback. This final integration gate is outstanding.


User constraint: no database/schema changes. The newly drafted migration was removed without being applied. Backend concurrency uses the existing WHENMODIFIED/WHENCREATED columns and existing ME_ACTIONS/ME_AUDIT tables.

## Follow-up: alphabetic City, State and Country

The location rule was tightened at the user's request. `VendorController.php` and `purchasing.js` now require alphabetic location names, allowing Unicode letters and combining marks plus spaces, apostrophes, periods and hyphens. Mixed letters/numbers and unsupported symbols are rejected on both tiers, with no silent input changes. Contact Person retains its existing name validation. The vendor OpenAPI schemas match the location rule.

Verified with 28 purchasing PHP unit tests (298 assertions), 13 Playwright purchasing browser tests and 4 purchasing OpenAPI tests. Coverage includes ASCII/Unicode mixed-number inputs, blocked form submissions, valid international names and optional blank State. PHP/JavaScript syntax checks passed. No database files or migrations changed.

## Follow-up: block numeric location entry

The user clarified that saving invalid locations was already blocked; the remaining request was to prevent entering numbers. City, State and Country now reject invalid `beforeinput`, paste and drop insertions without rewriting the existing value. IME composition is preserved for international names, with validation retained on input and save. Native HTML patterns also reject alphanumeric values independently of JavaScript input handlers.

Verification: 15 purchasing browser tests passed, including real number keystrokes, rejected paste events, retained alphabetic values, programmatic invalid input and native browser validation. The existing 28 purchasing PHP tests (298 assertions) and 4 OpenAPI contract tests also passed. No database changes.
