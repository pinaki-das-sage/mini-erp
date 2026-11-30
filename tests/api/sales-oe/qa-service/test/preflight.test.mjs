import test from 'node:test';
import assert from 'node:assert/strict';
import { assess } from '../preflight.mjs';

test('local runtimes alone cannot certify deployment or full coverage', () => {
  const result = assess({ nodeVersion: '26.0.0', php: { version_id: 80400, oci8: true }, erpPresent: true, composerPresent: true, configured: true, logisticsApi: true, logisticsMigrations: true });
  assert.equal(result.local_prerequisites_present, true);
  for (const key of ['oracle_connection_verified','accounts_created','fixtures_created','deployed','full_suite_ready']) assert.equal(result[key], false);
});

test('missing environment and Logistics implementation remain explicit blockers', () => {
  const result = assess({ nodeVersion: '26.0.0', php: { version_id: 80400, oci8: false }, erpPresent: true, composerPresent: true, configured: false, logisticsApi: false, logisticsMigrations: false });
  assert.deepEqual(result.missing, ['php_oci8', 'private_environment_configuration', 'logistics_api_source', 'logistics_migrations']);
  assert.equal(result.local_prerequisites_present, false);
});

test('unavailable PHP and missing dependencies cannot pass readiness', () => {
  const result = assess({ nodeVersion: '18.0.0', php: null, erpPresent: false, composerPresent: false, configured: false });
  assert(result.missing.includes('node_20_or_newer'));
  assert(result.missing.includes('php_84_or_newer'));
  assert(result.missing.includes('composer_dependencies'));
  assert.equal(result.full_suite_ready, false);
});
