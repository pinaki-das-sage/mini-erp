# Expanded Sales and OE test definitions — 118 workbook cases

This collection adds scenario implementations for the workbook's missing cases.
All 118 Case IDs and all 105 Validation Data rows have authored entries. This is
NOT a claim of complete executable or verified coverage of all 118 cases.

## Current limit

You confirmed that no QA fixture service is available. 28 cases need
controlled Inventory faults, Logistics writes, fixed server clocks, or private
state/evidence that the documented public API cannot provide. Their definitions
and independent assertions are included, but they remain blocked. No success
result or static evidence has been substituted for real execution.

The other 90 case IDs have API scenario/validation implementations.
Some still require dedicated role accounts, lifecycle records, approved route
contracts, or the backend to implement the reviewed requirement. See
CASE-SUMMARY.csv and COVERAGE.csv before assessing acceptance.

## Open and run

1. Extract the ZIP and open this folder in Bruno using Open Collection.
2. Choose **Mohan - API fixtures** to obtain Invoice fixtures through the supported
   Quote -> Order -> Submit -> Invoice chain, or **Mohan - Requirements** to test
   the reviewed standalone Invoice behavior. Confirm business_date, company,
   product_id and warehouse_id; set username and password in Secrets.
3. Start with case_filter=6,7,37,38. Run Login, the Cases folder, then Coverage gate
   in order with one iteration and parallel execution OFF. Set case_filter=all
   to attempt every defined case. Selected missing prerequisites are reported as
   blocked and make the final coverage gate fail; they are never counted passed.
4. Real case requests are sent with bru.sendRequest inside the Tests script.
   The outer GET /auth/me checks authentication only; inspect Tests and Timeline.
   No outer green GET alone establishes a passing business scenario.

## Added coverage and safeguards

- Previously missing API scenarios include permissions, balance and due-date
  checks, source-linked line guards, inactive Customer payments, concurrency
  attempts, Customer/company isolation, lineage, collection replacement,
  lifecycle/version checks, and pagination.
- Missing Inventory/Logistics/recovery/clock cases have named scenario variants,
  fixture requirements and independent expected-outcome assertions. Their H01
  interface is a proposed test-only contract, not an existing Mini ERP endpoint.
- Restricted users, foreign-company data and approved unsupported-route probes
  must be supplied as dedicated test fixtures. No role grant or callback API is
  guessed. Client variables do not alter the server clock or simulate stock.
- Updates/transitions always use the returned record's latest current_version.
  Delete checks acknowledgement, target identity, and a subsequent GET 404.
- Validation keeps error-code and rule checks. Set strict_validation_messages=true
  to require exact workbook wording. Requirements such as fractional quantity,
  supplied Customer Code and standalone source behavior can fail on this API.
- The original 101-line overflow requirement remains represented and fails on a
  size rejection. Three supplemental compact two-line entries independently test
  arithmetic capacity. A transport error is never credited as numeric validation.

## Dependencies and results

CASE-SUMMARY.csv is one row per workbook case. COVERAGE.csv is one row per
scenario/document/validation entry. Every delivered row starts NOT_RUN and
requirements_fully_verified=false. Partial API evidence is labelled partial.
QA-ADAPTER-CONTRACT.md documents the unavailable integration interface.
Original workbook content is preserved under reference/source-workbook.json.

No live API requests were made for this delivery. Some scenarios submit Orders,
reserve stock, create Invoices, and record immutable test payments when you run
them. Use isolated test data and sufficient stock. No passwords or live tokens
are included. See VALIDATION.md for offline verification results.
