# H01: optional QA adapter (assumed interface, not an existing API)

The project does not expose documented public Logistics callback, Inventory fault injection, integrity-fixture, reconciliation/SLA, or frozen-clock APIs. This ZIP does not implement a server or invent production routes. The listed scenarios are BLOCKED until your test/integration team supplies an adapter and agrees C04-C13 as applicable.

Configure harness_url as the FULL URL of your controlled QA adapter, and harness_token as a secret. Bruno sends POST:

~~~json
{"protocol":"sales-oe-qa-v1","case_id":10,"variant":"availability-equals-request","run_marker":"TC010-unique","target_base_url":"https://your-test-server/public/api/v1","business_date":"2026-11-26"}
~~~

The adapter must prepare isolated fixtures, send the actual operation(s) using its dedicated test accounts, apply controlled events/faults only in its test environment, capture authoritative before/after evidence, and restore fault switches/clocks in a finally block. It must not return a generic pass=true. Bruno contains independent expected-result assertions.

Every 200 JSON response requires protocol, case_id, variant, run_marker echoed EXACTLY; observed_at as ISO timestamp; record_ids (nonempty list); request_evidence (nonempty list of actual method/path/status/request_id and redacted body references); and scenario-specific observations. These are assumptions about a new test adapter's response, not claims about your application responses.

## Exact observation fields

Open the applicable TC request -> Tests and search for runHarness. Its independent assertions define each required observation path. Original setup, expected results and contract dependencies are in that request's Docs. All case/variant pairs are listed in reference/harness-variants.json. Missing fields fail assertions. No static sample evidence is provided as a substitute for executing the system.

- Common snapshots: before/after.order, invoice, customer_balance, source_claims, lines, history as used by each scenario.
- HTTP: response.status and response.body; batch cases use responses[].
- Inventory: available/requested and reservations[].quantity, stock/reservation call traces; quantity strings use three decimals. available_after must be a nonnegative decimal quantity.
- Recovery: completed boolean, elapsed_ms number from actual timestamps; approved recovery_sla_ms must be configured.
- Logistics: stable Trip/line identifiers, authoritative current assignments, processing timestamp/history, callback responses and approved complete-Order state. Closed corrections require closed_correction_status.
- Date variants TC053: fixed historical dates from Validation Data, exact original expected status; before/after.record for valid saved fields; rejected variants leave full before/after evidence equal.
- Payment maxima TC118: a dedicated Invoice whose Amount Due is exactly the maximum under test, with Customer balance and history evidence. Do not reuse a shared Invoice.

Evidence fields ending expected_* are fixture descriptions only; the reviewed state/amount expectations remain in Bruno. Never fabricate recorded observations or mark skipped fixtures passed.
