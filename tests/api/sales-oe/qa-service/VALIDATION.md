# Validation performed

- Eight Node tests passed: authorization, exact request/catalog validation,
  loopback HTTP controls, concurrent-run serialization, dependency errors, and
  rejection of stale or misleading Bruno evidence.
- Thirty-five PHP unit checks passed: isolated-schema guard, business clock
  boundaries, transactional fault rollback, actual-commit/response-loss
  distinction, and retention of observed duplicate-hold evidence after rollback.
  These checks use an explicitly in-memory test connection.
- All five PHP service files passed PHP 8.4 syntax checks; Node server syntax passed.
- Actual PHP worker readiness returned 503/OCI8_REQUIRED, and a missing-owner
  case returned 424/LOGISTICS_OWNER_REQUIRED. Neither returned successful evidence.
- The matching Bruno collection was parsed and its scripts compiled/tokenized
  after applying the service bridge. The root bruno-validation.json records it.

No Oracle scenario, target HTTP ERP, automatic application recovery, or Logistics
owner integration was verified. Local PHP lacks OCI8. No production application
files, credentials, or databases were modified for this delivery.

The catalog covers 28 case IDs and 76 variants. Runner paths exist for 17 case IDs,
including partial/probe cases; 11 require the absent Logistics owner.
VARIANT-SUPPORT.csv identifies exact variant boundaries.
