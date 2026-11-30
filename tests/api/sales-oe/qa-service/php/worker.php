<?php
declare(strict_types=1);

use SalesOeQa\Barrier;
use SalesOeQa\Context;
use SalesOeQa\FixtureError;
use SalesOeQa\Scenarios;

require __DIR__ . '/Errors.php';

$context = null;
$lock = null;
$input = [];
try {
    $configFile = getenv('QA_FIXTURE_CONFIG');
    if (!$configFile || !is_file($configFile)) throw new FixtureError(503, 'CONFIG_REQUIRED', 'Set QA_FIXTURE_CONFIG to a private service configuration.');
    $config = json_decode(file_get_contents($configFile), true, 512, JSON_THROW_ON_ERROR);
    if (($config['enabled'] ?? false) !== true) throw new FixtureError(503, 'QA_DISABLED', 'Fixture service is disabled.');
    if (!preg_match('/\A[A-Z][A-Z0-9_]*_TEST\z/D', $config['expectedSchema'] ?? '')) throw new FixtureError(403, 'TEST_SCHEMA_REQUIRED', 'A dedicated expected schema ending in _TEST is required.');
    if (PHP_VERSION_ID < 80400) throw new FixtureError(503, 'PHP_VERSION_REQUIRED', 'Mini ERP requires PHP 8.4 or newer.');
    $root = realpath($config['erpRoot'] ?? '');
    if ($root === false || !is_file($root . '/vendor/autoload.php') || !is_file($root . '/src/sales/api.php')) throw new FixtureError(503, 'ERP_ROOT_REQUIRED', 'erpRoot must identify the real Mini ERP source with installed Composer dependencies.');
    require $root . '/vendor/autoload.php';
    require __DIR__ . '/Support.php';
    require __DIR__ . '/Context.php';
    require __DIR__ . '/Scenarios.php';
    $mode = $argv[1] ?? 'run';
    $catalog = json_decode(file_get_contents(dirname(__DIR__) . '/catalog.json'), true, 512, JSON_THROW_ON_ERROR);
    if ($mode === 'doctor') {
        $ready = extension_loaded('oci8');
        echo json_encode(['http_status' => $ready ? 200 : 503, 'body' => [
            'service' => 'sales-oe-qa-fixtures', 'php_version' => PHP_VERSION, 'oci8_loaded' => $ready,
            'oracle_verified' => false, 'execution_scope' => 'application-services-oracle-test',
            'runner_case_ids' => Scenarios::IMPLEMENTED, 'full_28_ready' => false,
            'message' => $ready ? 'Runtime is present. The actual _TEST schema, actor, Product and operation-specific dependencies are verified before a run; Logistics owner integration is still required.' : 'OCI8 is missing. No Oracle connection or fixture writes were attempted.'
        ]], JSON_THROW_ON_ERROR); exit;
    }
    $raw = stream_get_contents(STDIN, 16385);
    if (strlen($raw) > 16384) throw new FixtureError(413, 'REQUEST_TOO_LARGE', 'Fixture input exceeds 16 KiB.');
    $input = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    $request = $mode === 'submit-worker' ? ($input['request'] ?? []) : $input;
    if (($request['protocol'] ?? null) !== 'sales-oe-qa-v1' || !preg_match('/\A[A-Za-z0-9_-]{1,100}\z/D', $request['run_marker'] ?? '')) throw new FixtureError(400, 'INVALID_REQUEST', 'Invalid fixture protocol or marker.');
    if (rtrim($request['target_base_url'] ?? '', '/') !== rtrim($config['targetBaseUrl'], '/')) throw new FixtureError(403, 'TARGET_MISMATCH', 'Target does not match the fixed service configuration.');
    $entry = null;
    foreach ($catalog as $candidate) if ($candidate['case_id'] === ($request['case_id'] ?? null)) $entry = $candidate;
    if ($entry === null || !in_array($request['variant'] ?? '', $entry['variants'], true)) throw new FixtureError(400, 'UNKNOWN_SCENARIO', 'Unknown fixture case/variant.');
    if ($mode !== 'submit-worker' && !in_array($entry['case_id'], Scenarios::IMPLEMENTED, true)) throw new FixtureError(424, 'LOGISTICS_OWNER_REQUIRED', 'This fixture runner is not yet integrated with the Logistics lifecycle writers. Connect and Oracle-validate those hooks before running this case.');
    $state = $config['stateDirectory'] ?? 'state';
    if (!str_starts_with($state, '/') && !preg_match('/\A[A-Za-z]:[\\\\\/]/', $state)) $state = dirname(__DIR__) . '/' . $state;
    if (!is_dir($state) && !mkdir($state, 0700, true)) throw new FixtureError(503, 'STATE_DIRECTORY_REQUIRED', 'Cannot create the private state directory.');
    $state = realpath($state); $config['stateDirectory'] = $state;
    if ($mode !== 'submit-worker') {
        // An OS lock also serializes multiple Node instances configured for the same schema.
        $lock = fopen($state . '/schema-' . hash('sha256', $config['expectedSchema']) . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) throw new FixtureError(409, 'FIXTURE_BUSY', 'This dedicated test schema is already in use by another fixture worker.');
    }
    $context = new Context($config, $request);
    if ($mode === 'submit-worker') {
        $barrier = realpath($input['barrier'] ?? '');
        if ($barrier === false || !str_starts_with($barrier, $state . DIRECTORY_SEPARATOR) || !preg_match('/\Abarrier-[a-f0-9]{24}\z/', basename($barrier))) throw new FixtureError(403, 'INVALID_BARRIER', 'Barrier must be a parent-created directory inside the private state directory.');
        $order = $input['order'] ?? [];
        $owned = $context->db->query('SELECT NOTES FROM ME_OE_DOCUMENTS WHERE CNY# = :company_id AND DOCUMENT_NUMBER = :number', ['company_id' => $context->actor->companyId, 'number' => $order['order_number'] ?? '']);
        if (count($owned) !== 1 || $owned[0]['NOTES'] !== $request['run_marker']) throw new FixtureError(403, 'FOREIGN_FIXTURE', 'Concurrent worker can operate only on its parent run’s fixture Order.');
        $context->db->observeOrder($context->actor->companyId,$context->documentId($order['order_number']));
        $context->db->beforeBalanceLock = (new Barrier($barrier, $input['slot'] ?? ''))->arrive(...);
        $response = $context->action($order);
        echo json_encode(['response' => $response, 'request_evidence' => $context->evidence,'max_active_duplicates'=>$context->db->maxActiveDuplicates], JSON_THROW_ON_ERROR); exit;
    }
    $data = (new Scenarios($context))->run($request['case_id'], $request['variant']);
    if ($context->evidence === [] || $context->recordIds === []) throw new FixtureError(500, 'EVIDENCE_MISSING', 'Scenario did not execute an application operation on identified fixtures.');
    $body = ['protocol' => 'sales-oe-qa-v1', 'case_id' => $request['case_id'], 'variant' => $request['variant'],
        'run_marker' => $request['run_marker'], 'observed_at' => gmdate(DATE_ATOM),
        'execution_scope' => 'application-services-oracle-test', 'http_transport_acceptance' => false,
        'source_manifest' => array_combine(
            ['OrderService','QuoteService','SalesFulfillment','ReservationService','InvoiceWorkflow','PaymentService'],
            array_map(static fn(string $file):string=>hash_file('sha256',$root.'/src/'.$file),[
                'sales/orders/OrderService.php','sales/quotes/QuoteService.php','sales/orders/SalesFulfillment.php',
                'inventory/ReservationService.php','sales/invoices/InvoiceWorkflow.php','sales/payments/PaymentService.php'])),
        'record_ids' => array_values(array_unique($context->recordIds)), 'request_evidence' => $context->evidence, ...$data];
    $output = ['http_status' => 200, 'body' => $body];
    $file = $state . '/result-' . bin2hex(random_bytes(16)) . '.json';
    file_put_contents($file, json_encode($output, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), LOCK_EX);
    @chmod($file, 0600);
    echo json_encode($output, JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    $known = $error instanceof FixtureError;
    $response = ['http_status' => $known ? $error->status : 503, 'body' => ['success' => false, 'error' => [
        'code' => $known ? $error->errorCode : 'FIXTURE_EXECUTION_FAILED',
        'message' => $known ? $error->getMessage() : 'Fixture execution failed. Inspect the private PHP log and dedicated test schema; no successful evidence was produced.'
    ], 'execution_scope' => 'application-services-oracle-test', 'http_transport_acceptance' => false,
        'request_evidence' => $context?->evidence ?? [], 'record_ids' => $context?->recordIds ?? []]];
    if (!$known) error_log('QA fixture error: ' . get_class($error) . ': ' . $error->getMessage());
    echo json_encode($response, JSON_THROW_ON_ERROR);
} finally {
    if (is_resource($lock)) { flock($lock, LOCK_UN); fclose($lock); }
}
