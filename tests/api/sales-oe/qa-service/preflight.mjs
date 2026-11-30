import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

export function assess({ nodeVersion, php, erpPresent, composerPresent, configured, logisticsApi, logisticsMigrations }) {
  const checks = [
    { name: 'node_20_or_newer', ready: Number(nodeVersion.split('.')[0]) >= 20 },
    { name: 'php_84_or_newer', ready: Number(php?.version_id || 0) >= 80400 },
    { name: 'php_oci8', ready: php?.oci8 === true },
    { name: 'erp_source', ready: erpPresent === true },
    { name: 'composer_dependencies', ready: composerPresent === true },
    { name: 'private_environment_configuration', ready: configured === true },
    { name: 'logistics_api_source', ready: logisticsApi === true },
    { name: 'logistics_migrations', ready: logisticsMigrations === true }
  ];
  return {
    checks,
    missing: checks.filter(c => !c.ready).map(c => c.name),
    local_prerequisites_present: checks.every(c => c.ready),
    oracle_connection_verified: false,
    accounts_created: false,
    fixtures_created: false,
    deployed: false,
    full_suite_ready: false,
    note: 'Local prerequisite checks only. Actual schema, grants, Inventory data and Logistics lifecycle writers must be verified in the dedicated environment.'
  };
}

const here = path.dirname(fileURLToPath(import.meta.url));
if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  const args = process.argv.slice(2);
  const option = name => { const i = args.indexOf(name); return i < 0 ? undefined : args[i + 1]; };
  const erp = option('--erp');
  if (!erp) { console.error('Usage: node preflight.mjs --erp <ERP-directory> [--php <PHP-executable>] [--config <private-config>]'); process.exitCode = 2; }
  else {
    const probe = spawnSync(option('--php') || 'php', ['-d', 'display_startup_errors=0', '-d', 'display_errors=0', '-d', 'log_errors=0', '-r', 'echo json_encode(["version_id"=>PHP_VERSION_ID,"oci8"=>extension_loaded("oci8")]);'], { encoding: 'utf8', timeout: 10000, windowsHide: true, shell: false });
    let php = null;
    if (probe.error?.code === 'EPERM' || probe.error?.code === 'EACCES') throw probe.error;
    try { if (probe.status === 0) php = JSON.parse(probe.stdout); } catch {}
    const config = option('--config') || process.env.QA_FIXTURE_CONFIG || path.join(here, 'config.local.json');
    const result = assess({
      nodeVersion: process.versions.node, php,
      erpPresent: fs.existsSync(path.join(erp, 'src/sales/api.php')),
      composerPresent: fs.existsSync(path.join(erp, 'vendor/autoload.php')),
      configured: fs.existsSync(config),
      logisticsApi: fs.existsSync(path.join(erp, 'src/logistics/api.php')),
      logisticsMigrations: fs.existsSync(path.join(erp, 'database/migrations/002-logistics')) && fs.readdirSync(path.join(erp, 'database/migrations/002-logistics')).some(n => n.endsWith('.php'))
    });
    console.log(JSON.stringify(result, null, 2));
    process.exitCode = result.local_prerequisites_present ? 0 : 1;
  }
}
