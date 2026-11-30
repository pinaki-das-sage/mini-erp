<?php
declare(strict_types=1);
namespace SalesOeQa;

use MiniErp\shared\AppError;
use MiniErp\shared\database\Connection;
use MiniErp\shared\database\OciConnection;
use MiniErp\shared\database\TransactionContext;
use MiniErp\shared\database\TransactionManager;
use MiniErp\shared\security\Actor;
use MiniErp\inventory\QuoteInventoryValidator;
use MiniErp\inventory\ReservationService;
use MiniErp\sales\customers\CustomerService;
use MiniErp\sales\quotes\QuoteService;
use MiniErp\sales\orders\OrderService;
use MiniErp\sales\orders\InventoryOrderAdapter;
use MiniErp\sales\orders\SalesTripAssignmentGuard;
use MiniErp\sales\orders\OrderLogistics;
use MiniErp\sales\invoices\InvoiceService;
use MiniErp\sales\payments\PaymentService;

final class Context
{
    public readonly ObservedConnection $db;
    public readonly Clock $clock;
    public readonly Actor $actor;
    public array $evidence = [];
    public array $recordIds = [];
    public array $orderIds = [];
    public array $setup = [];
    public array $lastActionInput = [];
    public readonly mixed $appConfig;
    public function __construct(public readonly array $config, public readonly array $request) {
        if (($config['enabled'] ?? false) !== true || !preg_match('/\A[A-Z][A-Z0-9_]*_TEST\z/D', $config['expectedSchema'] ?? '')) throw new FixtureError(503, 'QA_DISABLED', 'A dedicated enabled _TEST configuration is required.');
        if (!extension_loaded('oci8')) throw new FixtureError(503, 'OCI8_REQUIRED', 'Install OCI8 and Oracle Client before running Oracle fixtures. No database writes were attempted.');
        $this->appConfig = require rtrim($config['erpRoot'], '/\\') . '/bootstrap.php';
        $raw = OciConnection::connect($this->appConfig);
        self::guardSchema($raw, $config['expectedSchema']);
        $this->db = new ObservedConnection($raw);
        $this->clock = new Clock($request['business_date'], $config['businessTimezone']);
        $users = $this->db->query('SELECT USER_ID, USERNAME, IS_ADMIN, ACTIVE, SECURITY_VERSION, MUST_CHANGE_PASSWORD FROM ME_USERS WHERE COMPANY_ID = :company_id AND USER_ID = :user_id',
            ['company_id' => $config['companyId'], 'user_id' => $config['actorId']]);
        if (count($users) !== 1 || (int) $users[0]['IS_ADMIN'] !== 1 || (int) $users[0]['ACTIVE'] !== 1 || (int)$users[0]['MUST_CHANGE_PASSWORD'] === 1) throw new FixtureError(503, 'QA_ACTOR_REQUIRED', 'actorId must identify an active dedicated administrator with no pending password change in the configured test company.');
        $this->actor = new Actor((string) $users[0]['USER_ID'], (string) $users[0]['USERNAME'], [], $config['companyId'], true,(int)$users[0]['SECURITY_VERSION']);
        $products = $this->db->query('SELECT PRODUCT_ID, IS_ACTIVE, WAREHOUSE_ID FROM ME_INV_PRODUCTS WHERE COMPANY_ID = :company_id AND PRODUCT_ID = :product_id',
            ['company_id' => $config['companyId'], 'product_id' => $config['productId']]);
        if (count($products) !== 1 || (string) $products[0]['IS_ACTIVE'] !== 'Y' || (string) $products[0]['WAREHOUSE_ID'] !== $config['warehouseId']) throw new FixtureError(503, 'QA_PRODUCT_REQUIRED', 'Configure an active Product in the test company and Warehouse.');
    }
    public static function guardSchema(Connection $db, string $expected): void {
        $actual = $db->query('SELECT USER AS SCHEMA_NAME FROM DUAL')[0]['SCHEMA_NAME'] ?? '';
        if ($actual !== $expected || !str_ends_with($actual, '_TEST')) throw new FixtureError(403, 'SCHEMA_MISMATCH', 'Actual Oracle schema does not match the dedicated expected _TEST schema. No fixture writes are allowed.');
    }
    public function transaction(callable $fn): mixed { return (new TransactionManager($this->db))->run($fn); }
    public function orders(bool $historyUnavailable = false): OrderService {
        $guard = new SalesTripAssignmentGuard();
        $logistics = $historyUnavailable ? new class implements OrderLogistics {
            public function assertUnassigned(TransactionContext $tx, Actor $actor, string $orderId): void { throw new \MiniErp\shared\database\DatabaseError(3113); }
        } : $guard;
        return new OrderService($this->db, new InventoryOrderAdapter(new ReservationService($this->db, $guard->getPlannedQuantity(...)), new QuoteInventoryValidator()), $logistics, $this->clock->today(...));
    }
    public function quotes(): QuoteService { return new QuoteService($this->db, new QuoteInventoryValidator(), $this->clock->today(...)); }
    public function invoices(): InvoiceService { return new InvoiceService($this->db, $this->clock->today(...)); }
    public function payments(): PaymentService { return new PaymentService($this->db, $this->clock->today(...)); }
    public function call(string $operation, callable $fn): array {
        $start = microtime(true);
        try { $result = $fn(); $status = str_ends_with($operation, '.create') ? 201 : 200; $body = ['success' => true, 'result' => $result, 'error' => null]; }
        catch (AppError $error) { $status = $error->status; $body = ['success' => false, 'result' => null, 'error' => ['code' => $error->errorCode, 'message' => $error->getMessage()]]; }
        $entry = ['method' => 'CALL', 'path' => $operation, 'status' => $status, 'transport' => 'php-service-call',
            'elapsed_ms' => (int) round((microtime(true) - $start) * 1000), 'request_id' => bin2hex(random_bytes(8))];
        $this->evidence[] = $entry;
        return ['status' => $status, 'body' => $body];
    }
    public function requireResult(array $response, string $stage): array {
        if (!$response['body']['success']) throw new FixtureError(422, 'FIXTURE_PRECONDITION_FAILED', $stage . ' was rejected by the application: ' . $response['body']['error']['message']);
        return $response['body']['result'];
    }
    public function customer(string $terms = 'NET_30'): array {
        $r = $this->call('customer.create', fn () => (new CustomerService($this->db))->create($this->actor, [
            'customer_name' => $this->request['run_marker'], 'billing_address_line_1' => 'QA fixture street', 'city' => 'QA City', 'country' => 'India',
            'payment_terms' => $terms, 'notes' => $this->request['run_marker']]));
        $c = $this->requireResult($r, 'Create fixture Customer'); $this->recordIds[] = 'customer:' . $c['id']; return $c;
    }
    public function quote(array $customer, array $quantities = ['25']): array {
        $input = ['customer_code' => $customer['customer_code'], 'warehouse_id' => $this->config['warehouseId'], 'quote_date' => $this->clock->today(),
            'notes' => $this->request['run_marker'], 'lines' => array_map(fn ($q) => ['product_id' => $this->config['productId'], 'quantity' => $q, 'unit_price' => '1.00', 'description' => 'QA fixture product'], $quantities)];
        $q = $this->requireResult($this->call('quote.create', fn () => $this->quotes()->create($this->actor, $input)), 'Create fixture Quote');
        $this->recordIds[] = $q['quote_number']; return $q;
    }
    public function draftOrder(array $quantities = ['25']): array {
        $c = $this->customer(); $q = $this->quote($c, $quantities);
        $q = $this->requireResult($this->call('quote.submit', fn () => $this->quotes()->action($this->actor, $q['quote_number'], 'submit', ['expected_version' => $q['current_version']])), 'Submit source Quote');
        $o = $this->requireResult($this->call('order.create', fn () => $this->orders()->create($this->actor, ['source_quote_number' => $q['quote_number'], 'notes' => $this->request['run_marker']])), 'Create fixture Order');
        $id = $this->documentId($o['order_number']); $this->orderIds[] = $id; $this->recordIds[] = $o['order_number'];
        $this->db->observeOrder($this->actor->companyId, $id);
        $this->setup = ['customer' => $c, 'quote' => $q]; return $o;
    }
    public function documentId(string $number): string {
        $rows = $this->db->query('SELECT RECORD# FROM ME_OE_DOCUMENTS WHERE CNY# = :company_id AND DOCUMENT_NUMBER = :number', ['company_id' => $this->actor->companyId, 'number' => $number]);
        if (count($rows) !== 1) throw new FixtureError(422, 'FIXTURE_RECORD_MISSING', 'Fixture document was not found.');
        return (string) $rows[0]['RECORD#'];
    }
    public function action(array $order, string $action = 'submit', ?Actor $actor = null, bool $historyUnavailable = false): array {
        $this->lastActionInput = ['expected_version' => $order['current_version'], 'action_reference' => 'qa-' . bin2hex(random_bytes(12))];
        return $this->call('order.' . $action, fn () => $this->orders($historyUnavailable)->action($actor ?? $this->actor, $order['order_number'], $action, $this->lastActionInput));
    }
    public function stock(int $available): void {
        $this->transaction(function (TransactionContext $tx) use ($available): void {
            $b = ['company_id' => $this->actor->companyId, 'product_id' => $this->config['productId']];
            $rows = $tx->query('SELECT ON_HAND, RESERVED FROM ME_INV_STOCK_BALANCE WHERE COMPANY_ID = :company_id AND PRODUCT_ID = :product_id FOR UPDATE', $b);
            if (count($rows) !== 1) throw new FixtureError(503, 'STOCK_FIXTURE_REQUIRED', 'Apply Inventory migrations and provision the configured Product stock balance first.');
            $tx->execute('UPDATE ME_INV_STOCK_BALANCE SET ON_HAND = RESERVED + :available WHERE COMPANY_ID = :company_id AND PRODUCT_ID = :product_id', [...$b, 'available' => $available]);
        });
    }
    public function reservations(string $id): array {
        $rows = $this->db->query("SELECT RESERVATION_ID, SALES_LINE_ID, PRODUCT_ID, RESERVED_QUANTITY, RESERVATION_STATUS FROM ME_INV_RESERVATION WHERE COMPANY_ID = :company_id AND SALES_ORDER_ID = :order_id AND RESERVATION_STATUS = 'ACTIVE' ORDER BY RESERVATION_ID", ['company_id' => $this->actor->companyId, 'order_id' => $id]);
        return array_map(fn ($r) => ['reservation_id' => (string) $r['RESERVATION_ID'], 'line_id' => (string) $r['SALES_LINE_ID'], 'quantity' => self::decimal3((string) $r['RESERVED_QUANTITY']), 'status' => $r['RESERVATION_STATUS']], $rows);
    }
    public static function decimal3(string $s): string { [$w, $f] = array_pad(explode('.', $s, 2), 2, ''); return $w . '.' . str_pad($f, 3, '0'); }
    public function balance(): string {
        return (string) $this->db->query("SELECT TO_CHAR(AMOUNT_CUSTOMER_OWES_US, 'FM9999999999999990D00', 'NLS_NUMERIC_CHARACTERS=''.,''') AS BALANCE FROM ME_OE_CUSTOMERS WHERE CNY# = :company_id AND RECORD# = :id", ['company_id' => $this->actor->companyId, 'id' => $this->setup['customer']['id']])[0]['BALANCE'];
    }
    public function state(array $order): array {
        $raw = $this->db->query('SELECT STATUS, VERSION FROM ME_OE_DOCUMENTS WHERE CNY# = :company_id AND DOCUMENT_NUMBER = :number', ['company_id' => $this->actor->companyId, 'number' => $order['order_number']]);
        $doc = $raw === [] ? null : $this->orders()->get($this->actor, $order['order_number']);
        return ['order' => $doc, 'customer_balance' => $this->balance()];
    }
    public function recovery(array $order, float $start): array {
        $state = $this->state($order); $holds = $this->reservations($this->documentId($order['order_number']));
        $status = $state['order']['status'] ?? null;
        $quantities = array_column($holds, 'quantity', 'line_id');
        $consistent = $status === 'Draft' && $holds === [];
        if ($status === 'Submitted') {
            $consistent = count($holds) === count($state['order']['lines']);
            foreach ($state['order']['lines'] as $line) $consistent = $consistent && ($quantities[$line['line_id']] ?? null) === self::decimal3($line['quantity']);
        }
        return ['completed' => $consistent, 'elapsed_ms' => (int) round((microtime(true) - $start) * 1000), 'method' => 'authoritative-state-readback', 'automatic_application_recovery_verified' => false];
    }
    public function inventoryEvidence(string $id, int $traceStart = 0): array {
        $trace = array_slice($this->db->trace, $traceStart);
        $duplicates = $this->db->query("SELECT SALES_LINE_ID, COUNT(*) AS N FROM ME_INV_RESERVATION WHERE COMPANY_ID = :company_id AND SALES_ORDER_ID = :order_id AND RESERVATION_STATUS = 'ACTIVE' GROUP BY SALES_LINE_ID", ['company_id' => $this->actor->companyId, 'order_id' => $id]);
        return ['reservations' => $this->reservations($id), 'max_duplicate_reservations' => max([$this->db->maxActiveDuplicates, ...array_map(fn ($r) => (int) $r['N'], $duplicates)]),
            'observation_scope' => 'Same-transaction counts after each reservation mutation plus final committed readback for this fixture Order.',
            'availability_calls' => array_values(array_filter($trace, fn ($e) => $e['kind'] === 'query' && $e['stock'])),
            'reservation_calls' => array_values(array_filter($trace, fn ($e) => $e['kind'] === 'execute' && $e['reservation']))];
    }
    /** Deliberately controlled integrity/source fixture, modelled on the repository's Oracle fixture. */
    public function sourceOrder(array $customer, string $date, string $terms = 'NET_30', string $price = '10.00'): array {
        $number = $this->transaction(function (TransactionContext $tx) use ($customer, $date, $terms, $price): string {
            $n = $tx->query('SELECT ME_OE_ORDER_NO_SEQ.NEXTVAL AS N FROM DUAL')[0]['N'];
            $number = 'SO-' . str_pad((string) $n, 15, '0', STR_PAD_LEFT);
            $tx->execute("INSERT INTO ME_OE_DOCUMENTS (CNY#, DOCUMENT_TYPE, DOCUMENT_NUMBER, CUSTOMER_RECORD#, WAREHOUSE_ID, DOCUMENT_DATE, STATUS, PAYMENT_TERMS, SHIPPING_ADDRESS, NOTES)
                VALUES (:company_id, 'SALES_ORDER', :number, :customer_id, :warehouse, TO_DATE(:doc_date, 'YYYY-MM-DD'), 'SUBMITTED', :terms, 'QA fixture street', :notes)",
                ['company_id' => $this->actor->companyId, 'number' => $number, 'customer_id' => $customer['id'], 'warehouse' => $this->config['warehouseId'], 'doc_date' => $date, 'terms' => $terms, 'notes' => $this->request['run_marker']]);
            $id = $this->documentId($number);
            $tx->execute("INSERT INTO ME_OE_DOCUMENT_LINES (CNY#, DOCUMENT_RECORD#, LINE_NUMBER, PRODUCT_ID, DESCRIPTION, QUANTITY, UNIT_PRICE)
                VALUES (:company_id, :id, 1, :product_id, 'QA source fixture', 1, TO_NUMBER(:price, '9999999990D00', 'NLS_NUMERIC_CHARACTERS=''.,'''))",
                ['company_id' => $this->actor->companyId, 'id' => $id, 'product_id' => $this->config['productId'], 'price' => $price]);
            return $number;
        });
        $this->recordIds[] = $number; return ['order_number' => $number, 'id' => $this->documentId($number)];
    }
    public function draftInvoice(string $date, string $terms = 'NET_30'): array {
        $customer = $this->customer($terms); $this->setup['customer'] = $customer;
        $source = $this->sourceOrder($customer, $date, $terms);
        $i = $this->requireResult($this->call('invoice.create', fn () => $this->invoices()->create($this->actor, ['source_order_number' => $source['order_number']])), 'Create date fixture Invoice');
        $this->recordIds[] = $i['invoice_number']; return $i;
    }
    public function invoiceSnapshot(array $invoice): array {
        $record = $this->invoices()->get($this->actor, $invoice['invoice_number']);
        $history = $this->payments()->list($this->actor, $invoice['invoice_number'], ['page' => 1, 'page_size' => 100]);
        return ['invoice' => $record, 'customer_balance' => $this->balance(), 'payments' => $history['items']];
    }
    public function claims(string $id): array {
        return $this->db->query('SELECT SOURCE_DOCUMENT_RECORD#, TARGET_DOCUMENT_RECORD# FROM ME_OE_SOURCE_LINKS WHERE CNY# = :company_id AND (SOURCE_DOCUMENT_RECORD# = :source_id OR TARGET_DOCUMENT_RECORD# = :target_id) ORDER BY RECORD#',
            ['company_id' => $this->actor->companyId, 'source_id' => $id, 'target_id' => $id]);
    }
    public function parallelSubmit(array $orders): array {
        $base = realpath($this->config['stateDirectory']);
        if ($base === false) throw new FixtureError(503, 'STATE_DIRECTORY_REQUIRED', 'State directory is not ready.');
        $directory = $base . '/barrier-' . bin2hex(random_bytes(12));
        if (!mkdir($directory, 0700)) throw new FixtureError(503, 'BARRIER_UNAVAILABLE', 'Cannot create the stock barrier.');
        $workers = [];
        try {
            foreach ($orders as $slot => $order) {
                $pipes = [];
                $process = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'display_startup_errors=0', '-d', 'log_errors=1', __DIR__ . '/worker.php', 'submit-worker'], [0 => ['pipe','r'],1 => ['pipe','w'],2 => ['pipe','w']], $pipes);
                if (!is_resource($process)) throw new FixtureError(503, 'WORKER_UNAVAILABLE', 'Cannot start a concurrent database worker.');
                fwrite($pipes[0], json_encode(['request' => $this->request, 'order' => $order, 'barrier' => $directory, 'slot' => (string) $slot], JSON_THROW_ON_ERROR)); fclose($pipes[0]);
                stream_set_blocking($pipes[1], false); stream_set_blocking($pipes[2], false);
                $workers[] = ['process' => $process, 'pipes' => $pipes, 'out' => '', 'err' => ''];
            }
            $start = microtime(true);
            do {
                $running = false;
                foreach ($workers as &$worker) {
                    $worker['out'] .= stream_get_contents($worker['pipes'][1]); $worker['err'] .= stream_get_contents($worker['pipes'][2]);
                    if (strlen($worker['out']) + strlen($worker['err']) > 2 * 1024 * 1024) throw new FixtureError(502, 'WORKER_OUTPUT_TOO_LARGE', 'Database worker exceeded its evidence limit.');
                    $running = proc_get_status($worker['process'])['running'] || $running;
                } unset($worker);
                if ((microtime(true) - $start) > 25) throw new FixtureError(504, 'CONCURRENCY_TIMEOUT', 'Concurrent database workers did not complete; inspect the test schema.');
                if ($running) usleep(10000);
            } while ($running);
            $responses = [];
            foreach ($workers as &$worker) {
                $worker['out'] .= stream_get_contents($worker['pipes'][1]);
                $decoded = json_decode($worker['out'], true, 512, JSON_THROW_ON_ERROR);
                if (!isset($decoded['response'])) throw new FixtureError(502, 'CONCURRENCY_WORKER_FAILED', 'A database worker failed before returning operation evidence.');
                $responses[] = $decoded['response']; $this->evidence = [...$this->evidence, ...$decoded['request_evidence']];
                $this->db->maxActiveDuplicates = max($this->db->maxActiveDuplicates, $decoded['max_active_duplicates'] ?? 0);
            } unset($worker);
            return ['responses' => $responses, 'barrier_reached_by_both' => is_file($directory . '/arrived-0') && is_file($directory . '/arrived-1')];
        } finally {
            foreach ($workers as $worker) { if (proc_get_status($worker['process'])['running']) proc_terminate($worker['process']); foreach ([1,2] as $n) fclose($worker['pipes'][$n]); proc_close($worker['process']); }
            foreach (['arrived-0','arrived-1'] as $name) if (is_file($directory . '/' . $name)) unlink($directory . '/' . $name);
            if (is_dir($directory)) rmdir($directory);
        }
    }
}
