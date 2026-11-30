# Sales and Order Entry API automation

The reviewed workbook contains 118 case IDs. This package keeps automation definitions and actual execution evidence separate. It does not certify that all 118 cases have passed.

## Execution evidence selected by the requester

`results/latest/` uses the replacement **Sales OE - Native automated batch** report completed on **30 November 2026 at 13:35 IST (08:05 UTC)**. It has **432 requests: 368 passed, 1 failed, 63 skipped**. Grouping explicit case tags gives **52 cases with passing authored checks, 1 failed, 63 skipped, and 2 without tagged execution evidence (TC065 and TC070)**. Multiple requests belong to one case. Passing authored checks do not establish full workbook scope.

TC048 failed during deletion of a returned Draft Order with HTTP 503 `DATABASE_ERROR`, request ID `f4e88469676dbeb7`. Its other successful steps do not override this failure. Skips in this selected report are the older collection's 63 unavailable-case placeholders. Results from later runs of the updated collection are not substituted into this report.

The result workbook, CSV and JSON give a row for each spreadsheet case. Original expectations are in `requirements/cases.json`, extracted from `All Test Cases` with a SHA-256 fingerprint of the supplied workbook. `run.json` is a sanitized execution snapshot. Raw Login tokens, passwords, request headers and raw HTML reports are excluded.

## Collections

* `executed-native-collection/`: the 432-request source collection corresponding to the selected report, with a credential-free environment template. Its bundled N0119 (TC118 aggregate overflow) request is a skipped placeholder, whereas the selected run recorded HTTP 400 with two passing checks for it, so the bundle is not an exact snapshot of the requests executed; `results/latest/run.json` is the authoritative record for N0119. Its whole-number substitutions and blocked cases are recorded by its coverage metadata.
* `collection/`: the updated **Mini ERP API UPDATE** collection, 116 requests, including the tested current-API fixture fixes and intentional-skip policy. Its results are not the selected execution evidence.
* `spreadsheet-collection/`: expanded definitions covering every reviewed case ID, 333 scenario entries plus Login and a strict coverage gate. The 84 scenarios ported to the active collection carry the latest fixes. Remaining definitions have not all been executed. Fractional quantities, standalone documents, contract differences and controlled integration tests can fail or remain blocked. This is not an all-green collection.
* `qa-service/`: partial Oracle-backed fixture orchestration. Local service tests do not replace real Oracle or HTTP integration runs. The newer GitHub main source contains Logistics code absent from the older development copy; its writers still need integration with the fixture service and Oracle validation. No test environment, accounts or fixtures have been provisioned by this package.

## Local validation

From this directory run:

```sh
npm ci --ignore-scripts
npm run validate
npm test
```

These commands parse collections, compile scripts, verify all 118 IDs and test reporting/service controls. They do not call the ERP or certify live business behavior. GitHub Actions runs these checks and publishes the supplied execution evidence as an artifact.

## Run against an ERP and refresh evidence

Open the chosen collection in Bruno, configure its environment with a real API URL, company, credentials, business date, Product and Warehouse, then run Login first with one iteration and parallel execution off. Enter passwords and harness tokens through Bruno Secrets; never commit them. The full spreadsheet collection additionally needs the role, company, Inventory, clock and Logistics prerequisites documented by each case. Initial setup templates contain placeholders.

After exporting the Bruno HTML/JSON report, regenerate the traceable JSON and CSV (this also removes any previous `Sales-OE-118-Execution-Results.xlsx` from the output directory because it would describe a different run; supply a matching workbook separately). Native-collection runs (detected from `N0000-` request names) use the native coverage limitations, other runs use the updated collection's metadata:

```sh
npm run report -- /private/path/report.html results/latest
```

Missing case tags yield `NOT_RUN`; skipped requests yield `SKIPPED`; failed business assertions yield `FAILED` even when the outer authentication probe returned 200. `CHECKS_PASSED` describes the authored checks, not complete workbook certification. Keep full coverage review and remaining requirements visible before declaring all 118 cases complete.
