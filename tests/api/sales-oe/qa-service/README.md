# Mini ERP QA fixture service — partial implementation

This package creates a real, test-only fixture service and a compatible Bruno
collection. It does **not** yet make all 28 integration cases runnable.

- The catalog maps all **28 case IDs and 76 named variants**.
- **17 case IDs** have Oracle-backed runner paths. TC048/049 still have Trip/history
  variants that require the Logistics owner. TC110 probes fractional setup and
  reports the existing integer-only Inventory boundary rather than bypassing it.
- **11 case IDs** still need the missing Logistics writer/history module:
  **74, 75, 76, 79, 80, 81, 84, 98, 112, 113, 114**.
- Local validation checked the service and fault controls. **No Oracle scenario
  or deployed ERP was exercised**; local PHP does not have OCI8.

The supplied repository contains SalesFulfillment callbacks and a Logistics
read/validation provider, but no Logistics API registration or migrations. The
owner's Trip writers/schema and concurrency protocol are needed to finish those
11 runners and the affected TC048/049 variants. See LOGISTICS-INTEGRATION-NEEDED.md.

## Local prerequisite check

Run `node preflight.mjs --erp <ERP-directory> --php <PHP-executable>` before deployment.
This checks runtime availability and the presence of the local environment and
Logistics source. It does not connect to Oracle, provision accounts, or certify
that the full test suite is ready. An exit status of 1 lists missing prerequisites.
The checker does not read database credentials or Bruno Secrets.

If no dedicated environment is available, give `ENVIRONMENT-REQUEST.txt` to the
ERP/database/Logistics administrators. The checked local installation has PHP 8.4
and Node, but lacks OCI8, private environment configuration, and the Logistics
API/migrations. No deployment or account/fixture creation has been performed.

## What executes

The Node server accepts authenticated requests at `POST /fixtures` and starts a
short-lived PHP worker. The worker loads your actual Mini ERP source, connects to
a dedicated Oracle schema, checks its name against `expectedSchema`, and calls
the actual application services. Fixtures, reservations, transactions, errors,
and state readbacks use that real Oracle connection. No scenario returns a canned
pass result or edits expected assertions to match an observed error.

The worker reports `execution_scope=application-services-oracle-test` and
`http_transport_acceptance=false`. Its operation records say `CALL` and
`php-service-call`. This exercises application services and Oracle behavior,
**not** the deployed API's HTTP authentication, router, or reverse proxy. The
regular Bruno API cases continue to exercise those HTTP endpoints separately.

Implemented controls include:

- Exact and insufficient stock; repeated Product lines; two real Oracle workers
  meeting a barrier immediately before the stock balance lock.
- Availability/reservation/release rejection, failure before OE persistence or
  commit, and a lost response after an actual database commit. Exact retries use
  the original action reference and version.
- Observation of duplicate active holds inside the mutating transaction and
  final committed snapshots. A rollback does not erase an observed transient
  duplicate from the evidence.
- Controlled source/integrity fixtures and the real authorization guard for
  denied Logistics callers. Unsupported source/standalone requirements remain
  application rejections; they are not rewritten into passing tests.
- An independently committed Inventory reservation followed by OE failure.
  Recovery is measured from actual state. The fixture service does not compensate
  the failure just to report `recovery.completed=true`.
- Per-worker injected business clocks, midnight in the configured timezone,
  leap/year-end due dates, invalid leap days and future Payment Dates. The
  operating-system clock and production application's clock are never changed.

## Prepare an isolated environment

Use Node 20+ and PHP 8.4 with OCI8, a compatible Oracle Client, and the Mini ERP
Composer dependencies. The configured schema must end in `_TEST` and contain
the reviewed application migrations, an active dedicated test administrator,
an active Inventory Product (`IS_ACTIVE=Y`), and its stock-balance row.

Point the ERP bootstrap at that schema, for example with its supported
`ORACLE_CONFIG_FILE` environment variable. This service deliberately refuses the
normal training/production schema. It neither creates a schema nor applies DDL.
Provision those through your existing database deployment process.

The associated HTTP test ERP must also use the dedicated schema. `targetBaseUrl`
is fixed configuration and must match Bruno's `baseUrl`; it is never fetched as
an arbitrary client-supplied URL. Confirm this database/URL association when
deploying; a matching URL string alone does not prove it.

## Configure and start

1. Copy `config.example.json` to private `config.local.json`.
2. Set `enabled=true`; configure `phpBinary`, `erpRoot`, the exact uppercase
   `expectedSchema`, `companyId`, active administrator `actorId`, `productId`,
   `warehouseId`, and dedicated `targetBaseUrl`.
3. Set `QA_FIXTURE_CONFIG` to the absolute config-file path and
   `QA_FIXTURE_TOKEN` to a new secret of at least 32 bytes. Do not put that token
   in source control or an exported report. No secret is shipped in this package.
4. From this folder run `npm start`. No npm packages need to be installed.
5. With the bearer token, GET `http://127.0.0.1:8787/capabilities`. This checks
   runtime availability and reports unresolved dependencies. `/health` only
   means the HTTP broker is running, not that Oracle fixtures are ready.

The service binds to loopback only. If it runs on a test server, use an
authenticated SSH tunnel to reach it from the machine running Bruno.

## Connect Bruno

The bundle's `Bruno-118` directory is a separate collection. Open it in Bruno and
select **Mohan - QA fixture service**. Configure your normal ERP test credentials
and dedicated `baseUrl`, then set:

```text
harness_url = http://127.0.0.1:8787/fixtures
harness_token = your QA_FIXTURE_TOKEN (Secrets)
```

Choose an agreed `recovery_sla_ms` and the unresolved TC048/049 HTTP policies
before those cases. These decisions are not inferred from the current backend
merely to make tests green. Start with one case such as `case_filter=10`.
Run Login, Cases, then Coverage gate; one iteration, parallel OFF.

Stock availability is deliberately set for each inventory fixture while retaining
existing reservation accounting. Records and immutable payment/lifecycle effects
are retained in the disposable schema. Rebuild that schema through your normal
test-data process when needed. There is no unrestricted SQL/cleanup endpoint.

Missing OCI8 or configuration returns 503; absent Logistics ownership returns
424; an application rejection during necessary setup returns 422 with its
observed operation evidence. An unreached fault is reported explicitly. None
of these is successful fixture evidence. The collection's final coverage gate
continues to reject blocked, partial, failed, stale, and unrun entries.

## Operational limits

One fixture run per service/schema at a time is enforced by the broker and an OS
lock in `stateDirectory`. Instances sharing a schema must share that state/lock
directory; separate hosts require deployment-level serialization as well. Only
the internal stock-race case runs concurrent workers. Place the state directory
and PHP error log under an account-restricted directory outside any web root.

If a worker times out or is interrupted, inspect the schema before retrying.
Already committed operations remain committed. Timeout is never interpreted as
proof of rollback. Faults and clocks are local to the short-lived worker and
cannot remain enabled globally after its exit.

## Verification

Run `npm test` for the HTTP broker tests. Run:

```text
php -n test/support.test.php /absolute/path/to/mini-erp
```

for schema-guard, fault/rollback, commit-response-loss, clock, and duplicate
observation checks using an explicitly in-memory test connection. These unit
checks do not establish live Oracle acceptance. See VALIDATION.md for the checks
actually performed for this delivery.
