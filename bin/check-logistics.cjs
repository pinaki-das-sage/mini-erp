// Run from any directory: node bin/check-logistics.cjs [--browser]. No database or credentials needed.
const fs = require('node:fs');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const root = path.resolve(__dirname, '..');
const php = process.env.PHP_BINARY || (process.platform === 'win32' && fs.existsSync('C:/xampp/php/php.exe') ? 'C:/xampp/php/php.exe' : 'php');
function run(command, args) {
  const result = spawnSync(command, args, { cwd: root, stdio: 'inherit' });
  if (result.error) { console.error(result.error.message); process.exit(1); }
  if (result.status !== 0) process.exit(result.status || 1);
}
for (const file of ['vehicle/VehicleValidator.php', 'vehicle/VehicleRepository.php', 'vehicle/VehicleService.php', 'driver/DriverValidator.php', 'driver/DriverRepository.php', 'trip/TripRepository.php']) run(php, ['-l', 'src/logistics/' + file]);
for (const file of ['app.js', 'list-search.js']) run(process.execPath, ['--check', 'public/assets/logistics/' + file]);
run(php, ['tests/unit/logistics/validation-check.php']);
run(process.execPath, ['--test', 'tests/unit/logistics/list-search.test.cjs']);
if (process.argv.includes('--browser')) run(process.execPath, ['tests/browser/logistics-search-check.cjs']);
console.log('Logistics checks passed.');
