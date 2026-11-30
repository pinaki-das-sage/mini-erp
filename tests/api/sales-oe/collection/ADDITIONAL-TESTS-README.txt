Additional spreadsheet scenarios — added to Mini ERP API UPDATE

63 formerly missing case IDs now have their expanded definitions here:
- Additional API test cases: 36 case IDs, 57 request variants.
- QA-dependent test definitions: 27 case IDs, 27 request entries.
Some API variants (notably TC053 dates) also require the QA service.

Run Authentication / Login to Mini ERP first. The added tests reuse that token;
their token, run ID, status and results variables have an additional_ prefix.
Existing 31 endpoint requests and all existing environment values are preserved,
apart from appended Login bookkeeping. No live API calls were made while porting.

In the selected environment configure additional_case_filter (all or comma-separated
spreadsheet case IDs) and additional_business_date (confirm the target business date).
For a small API-only start use additional_case_filter=16,17,41,57,68 and run the
Additional API test cases folder followed by Additional test execution summary.
Run in order, one iteration, parallel OFF. Tests perform actual scenario HTTP calls;
the outer GET /auth/me validates authentication only. Inspect Tests and Timeline.

Only missing configuration fields were appended to environments. Restricted-user
accounts, cross-company accounts, lifecycle records, inactive Product fixtures,
approved reference/probe paths, and policy decisions must be supplied where required.
Secret values remain blank until configured in Bruno. Nothing grants permissions.
An empty/SET_ setting blocks its dependent tests with a named reason, rather than
returning a passing placeholder. Integration definitions additionally require a
deployed QA service and supported Inventory/Logistics/clock hooks. The bundled
service authored previously is still partial and has not been Oracle-verified.

Source requirements remain intact: fractions, standalone Orders/Invoices, source
mutability and other workbook/API disagreements may produce real failures. The
Whole-Quantity collection's integer substitutions are not silently applied to these
requirement scenarios. No backend errors or expected HTTP results are waived.

Additional scenario execution summary fails for selected failed/blocked/unrun entries.
PARTIAL is reported separately for source cases whose complete requirements are not
covered by the authored checks. A passing summary does not certify all 118 cases.
ADDITIONAL-TEST-CASES.json maps every new request, original Docs and prerequisites.

Current API corrections (2026-11-30)
Linked fixtures now follow Quote -> Order -> Invoice. TC061 uses POST update/delete negative probes when custom probes are absent. TC062 and TC116 use the documented individual Quote/Order/Invoice list routes, scoped to new Customers.
TC067, TC069, TC077 and TC087 create their own API-reachable records; submitted_order_number and submitted_invoice_number are optional overrides for the revised cases. In Progress/Closed states still require Logistics support.
TC025 now checks locked source/header fields, independent Order line editing and immutable Invoice lines per the current API. It remains PARTIAL: the original blanket source-line immutability requirement has not been satisfied.
TC108 Order permits omitted lines to preserve saved lines, as documented. Invoice line replacement and standalone creation requirements remain unsupported and are not waived.
TC019 fractional quantities, TC039 standalone shipping behavior, TC057 Invoice capacity setup and TC108 Invoice line replacement can still fail against this API. The original Draft Order delete DATABASE_ERROR also needs server investigation.
Run Login first, all collection folders in sequence, one iteration, parallel off. Secrets and environment values were not changed. See REMAINING-SETUP.txt.

User-requested skip policy (2026-11-30)
Six unsupported API scenarios are skipped before any scenario fixture calls. Missing prerequisites also produce SKIPPED with reasons. The execution summary accepts intentional skips and reports PARTIAL separately; it still fails for FAIL, BLOCKED runtime errors or NOT_RUN. A successful runnable-suite summary does not certify all 118 spreadsheet cases. See SKIPPED-CASES.txt. Set additional_include_unsupported_cases=true to retry unsupported scenarios.
