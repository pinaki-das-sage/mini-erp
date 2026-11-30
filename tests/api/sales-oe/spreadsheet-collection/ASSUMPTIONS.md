# Assumptions and missing API details

## Delivery scope

All 118 global workbook Case IDs are represented. Each validation row and shared-document variation has its own executable entry. This is not a claim that all 118 are fully automatable against today's API, or that any live case passed. COVERAGE.csv separates API automation, partial automation, and adapter/fixture requirements. All entries retain original preconditions, steps, expected outcomes and dependencies in Docs.

## Explicit implementation assumptions

- **A01 identifiers:** Customer path uses numeric result.id; transaction paths use generated document numbers. Lines use product_id and saved line_id. Never substitute Customer code for numeric Customer path ID.
- **A02 fixture Customer:** automatic setup omits customer_code because the inspected backend generates it. TC001/002 and Customer-code boundary variants intentionally retain the workbook's supplied-code expectation and can expose that mismatch. Other Customer field variants omit the code so an unrelated code rejection cannot make a negative test appear to pass.
- **A03 exact values:** money responses are decimal strings with two places; quantities/prices in requests are strings; expected_version is a JSON integer. Arithmetic uses BigInt scaled decimals, never floating-point financial calculations.
- **A04 status mapping:** known success statuses are GET/update/action=200, create/payment=201. Negative tests use workbook status classes. Missing or ambiguous codes are not fabricated. Broader allowed sets appear only for explicitly unresolved disclosure/unsupported-route policies and are marked in coverage.
- **A05 dates:** business_date starts at 2026-11-26 and must be set to the target's actual business date before ordinary payment/default-date cases. Frozen historical-clock tests require H01; a client variable cannot change the server clock.
- **A06 Inventory fixtures:** product_id=163 and Warehouse W01 are examples from this project, not discovered live. Confirm valid active, company-scoped Product data. Inventory stock changes require controlled fixtures. Backend-fixture mode submits Orders and reserves stock.
- **A07 Invoice setup:** Requirements environment uses v8 standalone Invoice setup. Backend-fixtures environment uses Quote -> Order -> Submit -> automatically created or source-linked Invoice solely to obtain fixtures for payment/lifecycle tests. It does not waive standalone/source-eligibility requirements or change their expected results.
- **A08 replay:** action_reference is sent for Payment tests only unless the workbook explicitly supports another action. Exact replay HTTP/status policy is configurable and initially unset; blocked tests cannot be marked passed until decided.
- **A09 concurrency:** Promise.all attempts overlap in TC043/060/102/103/104/115, but cannot force server lock ordering. Force-each-winner, crash recovery and authoritative reservation evidence need H01. Do not interpret a lucky sequential result as proof of a coordinated race.
- **A10 no invented maintenance APIs:** unsupported Payment probes, Logistics callbacks, fault injection, private SQL and fixed-clock endpoints are not guessed. The optional adapter interface H01 is documented separately and disabled by blank configuration.
- **A11 persistence:** GET/list snapshots check visible records and version stability. Hidden orphan headers/lines and external stock effects require authorized evidence. API-only checks cannot certify database absence or Inventory rollback.
- **A12 completeness:** schema checks assert envelope, IDs, exact amounts and saved fields. They are not exhaustive OpenAPI JSON-Schema validation while reviewed contract decisions remain unresolved. Validation field/line pointers are checked only when returned; exact missing optional fields are not invented.

## Source review decisions (preserved)

### C01: openapi.yaml contains unresolved <<<<<<< / ======= / >>>>>>> merge markers.

Status in source: Needs confirmation.

Required decision: Use agreed method/path/schema details only. Resolve branch choices before automated schema validation. Project file remains unchanged.

### C02: v8 permits 9 whole + 3 decimal Quantity; SalesQuantity in OpenAPI accepts whole-number strings only.

Status in source: Needs confirmation.

Required decision: Keep the v8 decimal scenarios and QA-requested rounding/aggregation assertions as requirement tests; do not substitute integers to make them pass.

### C03: Invoice contract branches disagree: optional Source and standalone lines versus required immutable Submitted-Order Source. EligibleOrderSummary also permits Submitted only.

Status in source: Needs confirmation.

Required decision: Retain reviewed standalone/linked scenarios. Confirm source eligibility, replacement, Invoice payload shape and InvoiceActionRequest definition.

### C04: v8 permits eligible Submitted Order deletion; OpenAPI delete description says Draft only. Permanent history / admin-only requirements are not consistently specified.

Status in source: Needs confirmation.

Required decision: Test current assignment, Invoice reference, and prior-history/no-current-assignment as separate fixtures; do not invent the prior-history outcome.

### C05: v8 has per-line assignments and mixed statuses; OpenAPI OrderTripFields says all lines share one current Trip. No Logistics callback operation is documented.

Status in source: Needs confirmation.

Required decision: Keep integration scenarios as planned; confirm callback URL/body/auth, event identity and line-versus-whole-Order assignment contract.

### C06: Original case 81 asserts Closed is terminal; v8 describes recalculation after cancellation without an explicit terminal exception.

Status in source: Needs confirmation.

Required decision: Approve Closed callback transition policy. Stale replaced-Trip events must not overwrite current state; genuine authoritative correction is a separate variant.

### C07: Inventory timeout/recovery deadlines and externally observable pending actions are not fully specified.

Status in source: Needs confirmation.

Required decision: Distinguish confirmed rejection from timeout after commit; confirm reconciliation SLA, allowed retry identity and reservation-release recovery before execution.

### C08: action_reference is defined for payments and one Invoice branch, but scope, replay status, concurrency and version precedence are not fully specified. Quote/Order action schemas disallow it.

Status in source: Needs confirmation.

Required decision: Use expected_version in JSON and current_version in reads. Confirm replay identity scope and exact replay response. Never send unsupported action_reference to Quote/Order actions.

### C09: PaymentHistory documents page/page_size and created_at/payment_number, but no sort direction or tie-break comparator.

Status in source: Needs confirmation.

Required decision: Confirm created_at ascending/descending and numeric versus lexical Payment Number comparator before ordering assertions are executable.

### C10: Configured business timezone and calendar-day versus business-day addition are not explicit. Invoice due_date says +0/15/30 days.

Status in source: Needs confirmation.

Required decision: Confirm timezone and day-count convention; freeze the business clock for boundary tests.

### C11: QuoteUpdateRequest allows omitted lines to retain saved lines; OrderUpdateRequest requires lines; Invoice branches disagree. v8 says intended line collection is explicit.

Status in source: Needs confirmation.

Required decision: Case 108 tests each type separately; null/empty must never delete saved lines. Confirm Quote omission behavior against v8 and Invoice branch.

### C12: ErrorResponse defines error.code as an unrestricted string; no complete business-code enumeration exists. Stale errors declare current_version null.

Status in source: Needs confirmation.

Required decision: Assert documented HTTP class, exact business message, error.field/error.line_number when returned, and no side effects. Confirm exact codes and version-on-conflict placement; GET authoritative current_version instead of inventing an error field.

### C13: Only some workflow permission keys are explicit; full Create/Read/Update/Delete/Payment key registration is not in OpenAPI.

Status in source: Needs confirmation.

Required decision: Use action-based matrix and /auth/me permissions to obtain registered keys. Confirm admin-only Return to Draft policy separately.


## Current-source observations

The inspected current local openapi.yaml had no merge markers, so C01's marker warning is historical. That does not resolve the other schema disagreements. Source workbook version is unchanged. The supplied test plan's 99-case count predates this 118-case workbook; update that plan separately if it remains the governing baseline.
