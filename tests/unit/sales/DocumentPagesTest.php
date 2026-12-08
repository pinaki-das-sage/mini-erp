<?php
declare(strict_types=1);

namespace MiniErp\Tests\unit\sales;

use MiniErp\sales\DocumentPages;
use MiniErp\sales\SalesPages;
use MiniErp\sales\orders\OrderService;
use MiniErp\sales\orders\OrderInventory;
use MiniErp\sales\orders\OrderLogistics;
use MiniErp\sales\quotes\QuoteService;
use MiniErp\shared\AppError;
use MiniErp\shared\WebPath;
use MiniErp\shared\database\Connection;
use MiniErp\shared\database\TransactionContext;
use MiniErp\shared\security\Actor;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/QuoteServiceTest.php';
require_once __DIR__ . '/OrderServiceTest.php';

final class DocumentPagesTest extends TestCase
{
    private function actor(bool $admin = true, int $company = 7): Actor { return new Actor('admin', 'admin', [], $company, $admin); }
    private function request(string $reference, array $data = []): array { return ['csrf_token' => 'csrf', 'action_reference' => $reference, ...$data]; }

    private function connection(QuoteMemoryConnection|OrderMemoryConnection $memory, ?array $customerSuggestions = null): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(static function (string $sql, array $binds = []) use ($memory, $customerSuggestions): array {
            if ($customerSuggestions !== null && str_contains($sql, 'SELECT CUSTOMER_CODE, CUSTOMER_NAME FROM ME_OE_CUSTOMERS') &&
                str_contains($sql, 'FETCH FIRST 100 ROWS ONLY')) {
                self::assertSame(['company_id' => 7], $binds);
                self::assertStringContainsString("IS_ACTIVE = 'T'", $sql);
                return $customerSuggestions;
            }
            if (str_contains($sql, 'SELECT PRODUCT_ID, SKU FROM ME_INV_PRODUCTS')) {
                TestCase::assertSame(['company_id' => 7], $binds);
                return [['PRODUCT_ID' => '163', 'SKU' => 'Test SKU']];
            }
            return $memory->query($sql, $binds);
        });
        foreach (['begin', 'commit', 'rollback'] as $method) { $db->method($method)->willReturnCallback($memory->$method(...)); }
        $db->method('execute')->willReturnCallback($memory->execute(...));
        return $db;
    }

    private function quoteInput(): array
    {
        return $this->request('quote-create', ['customer_code' => 'CUST-001', 'warehouse_id' => 'W01', 'quote_date' => '2026-11-23',
            'valid_until' => '', 'requested_delivery_date' => '', 'shipping_address' => '', 'payment_terms' => '', 'lines_present' => '1',
            'lines' => [['line_id' => '', 'product_id' => '163', 'description' => '<Item>', 'quantity' => '3', 'unit_price' => '12.50']]]);
    }

    public function testQuoteFormCreateEditConflictAndCompleteLifecycle(): void
    {
        $memory = new QuoteMemoryConnection();
        $db = $this->connection($memory);
        $pages = new DocumentPages($db, new WebPath('/training'), 'csrf', 'quote', new QuoteService($db));
        $base = '/modules/sales/quotes';
        $form = $pages->handle('GET', $base . '/new', $this->actor(), [], []);
        self::assertSame(200, $form['status']);
        self::assertStringContainsString('action="/training/modules/sales/quotes/new"', $form['body']);
        self::assertStringContainsString('data-add-line', $form['body']);
        self::assertMatchesRegularExpression('/<select\b[^>]*name="lines\[0\]\[product_id\]"[^>]*required/s', $form['body']);
        self::assertStringContainsString('Test SKU — 163', $form['body']);
        self::assertStringNotContainsString('id="document-products"', $form['body']);
        self::assertMatchesRegularExpression('/<input\b[^>]*name="customer_code"[^>]*required/s', $form['body']);
        self::assertStringContainsString('<option value="CUST-001">Example Traders</option>', $form['body']);
        self::assertStringContainsString('list="document-customers"', $form['body']);
        self::assertStringContainsString('<datalist id="document-customers">', $form['body']);
        $response = $pages->handle('POST', $base . '/new', $this->actor(), $this->quoteInput(), []);
        self::assertSame(303, $response['status']);
        $number = basename($response['headers']['Location']);
        $path = $base . '/' . $number;
        $edit = $pages->handle('GET', $path . '/edit', $this->actor(), [], []);
        self::assertStringContainsString('<option value="163" selected>Test SKU — 163</option>', $edit['body']);
        self::assertStringContainsString('value="CUST-001" placeholder=', $edit['body']);
        $html = $pages->handle('GET', $path, $this->actor(), [], [])['body'];
        self::assertStringContainsString('&lt;Item&gt;', $html);
        self::assertStringContainsString('data-document-back', $html);
        self::assertStringContainsString('src="/training/assets/sales/document-navigation.js"', $html);
        self::assertStringContainsString('<dt>Customer code</dt><dd>CUST-001</dd>', $html);
        self::assertStringContainsString('<dt>Customer name</dt><dd>Example Traders</dd>', $html);
        $form = $pages->handle('GET', $path . '/edit', $this->actor(), [], []);
        self::assertStringContainsString('name="expected_version" value="1"', $form['body']);
        $response = $pages->handle('POST', $path . '/edit', $this->actor(), $this->request('quote-edit', [
            'expected_version' => '1', 'quote_date' => '2026-11-24', 'notes' => 'Header-only update',
        ]), []);
        self::assertSame(303, $response['status']);
        $response = $pages->handle('POST', $path . '/edit', $this->actor(), $this->request('stale-edit', [
            'expected_version' => '1', 'notes' => '<Unsaved>',
        ]), []);
        self::assertSame(409, $response['status']);
        self::assertStringContainsString('&lt;Unsaved&gt;', $response['body']);
        self::assertStringContainsString('name="expected_version" value="1"', $response['body']);
        self::assertStringContainsString('value="stale-edit"', $response['body']);
        foreach (['submit', 'move-to-draft', 'delete'] as $index => $action) {
            self::assertSame(200, $pages->handle('GET', $path . '/' . $action, $this->actor(), [], [])['status']);
            $input = $this->request('quote-' . $action, ['expected_version' => (string) ($index + 2)]);
            self::assertSame(303, $pages->handle('POST', $path . '/' . $action, $this->actor(), $input, [])['status']);
            self::assertSame(303, $pages->handle('POST', $path . '/' . $action, $this->actor(), $input, [])['status']);
            if ($action === 'submit') {
                $html = $pages->handle('GET', $path, $this->actor(), [], [])['body'];
                self::assertStringNotContainsString('Edit Draft</a>', $html);
                self::assertStringContainsString('Create Order', $html);
            }
        }
        self::assertSame([], $memory->documents);
    }

    public function testRemovingEveryLineIsAnErrorAndCannotSilentlyPreserveSavedLines(): void
    {
        $memory = new QuoteMemoryConnection();
        $db = $this->connection($memory);
        $pages = new DocumentPages($db, new WebPath(), 'csrf', 'quote');
        $response = $pages->handle('POST', '/modules/sales/quotes/new', $this->actor(), $this->quoteInput(), []);
        $number = basename($response['headers']['Location']);
        $lines = $memory->lines;
        $response = $pages->handle('POST', '/modules/sales/quotes/' . $number . '/edit', $this->actor(),
            $this->request('empty-lines', ['expected_version' => '1', 'lines_present' => '1']), []);
        self::assertSame(400, $response['status']);
        self::assertStringContainsString('Add at least one item line.', $response['body']);
        self::assertSame($lines, $memory->lines);
    }

    public function testOrderCopiesQuoteEditsLinesAndHandlesReservationFailureAndReturn(): void
    {
        $memory = new OrderMemoryConnection();
        $db = $this->connection($memory);
        $inventory = new class($memory) implements OrderInventory {
            public function __construct(private OrderMemoryConnection $memory) {}
            public function reserve(TransactionContext $tx, Actor $actor, string $orderId, string $warehouseId, array $lines): void
            {
                if ($this->memory->failReserve) { throw new AppError('INSUFFICIENT_STOCK', 'Not enough available stock.', 409); }
                $this->memory->reservations[$orderId] = $lines;
            }
            public function release(TransactionContext $tx, Actor $actor, string $orderId): void { unset($this->memory->reservations[$orderId]); }
            public function assertDeletable(TransactionContext $tx, Actor $actor, string $orderId): void
            {
                if (isset($this->memory->reservations[$orderId])) { throw new AppError('INVALID_STATE', 'Reservations are not released.', 409); }
            }
        };
        $logistics = new class($memory) implements OrderLogistics {
            public function __construct(private OrderMemoryConnection $memory) {}
            public function assertUnassigned(TransactionContext $tx, Actor $actor, string $orderId): void
            {
                if ($this->memory->assigned) { throw new AppError('INVALID_STATE', 'Order has an assigned Trip.', 409); }
            }
        };
        $service = new OrderService($db, $inventory, $logistics, static fn (): string => '2026-11-25');
        $pages = new DocumentPages($db, new WebPath('/training'), 'csrf', 'order', orders: $service);
        $base = '/modules/sales/orders';
        $form = $pages->handle('GET', $base . '/new', $this->actor(), [], ['source_quote_number' => 'SQ-000000000000010']);
        self::assertSame(200, $form['status']);
        self::assertStringContainsString('value="SQ-000000000000010"', $form['body']);
        self::assertMatchesRegularExpression('/<input\b[^>]*name="source_quote_number"[^>]*required/s', $form['body']);
        self::assertStringContainsString('list="order-source-quotes"', $form['body']);
        self::assertStringContainsString('<datalist id="order-source-quotes">', $form['body']);
        self::assertStringContainsString('<option value="SQ-000000000000010">', $form['body']);
        self::assertStringNotContainsString('id="source-quotes"', $form['body']);
        self::assertStringNotContainsString('name="lines[', $form['body']);
        self::assertStringNotContainsString('customer_po_number', $form['body']);
        $response = $pages->handle('POST', $base . '/new', $this->actor(), $this->request('order-create', [
            'source_quote_number' => 'SQ-000000000000010', 'order_date' => '', 'requested_delivery_date' => '', 'notes' => '', 'customer_po_number' => '',
        ]), []);
        self::assertSame(303, $response['status']);
        $number = basename($response['headers']['Location']);
        $path = $base . '/' . $number;
        $saved = $service->get($this->actor(), $number);
        $line = $saved['lines'][0];
        $form = $pages->handle('GET', $path . '/edit', $this->actor(), [], []);
        self::assertStringContainsString('name="lines[0][line_id]" value="' . $line['line_id'] . '"', $form['body']);
        self::assertStringNotContainsString('name="customer_code"', $form['body']);
        self::assertStringNotContainsString('customer_po_number', $form['body']);
        $response = $pages->handle('POST', $path . '/edit', $this->actor(), $this->request('order-edit', [
            'expected_version' => '1', 'notes' => '<Saved notes>', 'lines_present' => '1', 'lines' => [
                2 => ['line_id' => $line['line_id'], 'product_id' => $line['product_id'], 'description' => 'Updated line', 'quantity' => '2', 'unit_price' => '12.50'],
                5 => ['line_id' => '', 'product_id' => '163', 'description' => 'New line', 'quantity' => '1', 'unit_price' => '1.00'],
            ],
        ]), []);
        self::assertSame(303, $response['status']);
        $saved = $service->get($this->actor(), $number);
        self::assertSame('26.00', $saved['document_total']);
        self::assertSame($line['source_line_id'], $saved['lines'][0]['source_line_id']);
        self::assertNull($saved['lines'][1]['source_line_id']);
        $memory->failReserve = true;
        $submit = $this->request('order-submit', ['expected_version' => '2']);
        $response = $pages->handle('POST', $path . '/submit', $this->actor(), $submit, []);
        self::assertSame(409, $response['status']);
        self::assertStringContainsString('Not enough available stock.', $response['body']);
        self::assertSame('Draft', $service->get($this->actor(), $number)['status']);
        self::assertSame([], $memory->reservations);
        $memory->failReserve = false;
        self::assertSame(303, $pages->handle('POST', $path . '/submit', $this->actor(), $submit, [])['status']);
        self::assertNotEmpty($memory->reservations);
        self::assertSame('Submitted', $service->get($this->actor(), $number)['status']);
        $memory->assigned = true;
        $return = $this->request('order-return', ['expected_version' => '3']);
        self::assertSame(409, $pages->handle('POST', $path . '/move-to-draft', $this->actor(), $return, [])['status']);
        self::assertNotEmpty($memory->reservations);
        $memory->assigned = false;
        self::assertSame(303, $pages->handle('POST', $path . '/move-to-draft', $this->actor(), $return, [])['status']);
        self::assertSame([], $memory->reservations);
        self::assertSame('Draft', $service->get($this->actor(), $number)['status']);
        self::assertSame(303, $pages->handle('POST', $path . '/delete', $this->actor(),
            $this->request('order-delete', ['expected_version' => '4']), [])['status']);
        self::assertCount(2, $memory->documents);
        self::assertSame('Y', $memory->documents[11]['IS_DELETED']);
    }

    public function testOrderCanUseATypedQuoteOutsideTheFirstHundredSuggestions(): void
    {
        $memory = new OrderMemoryConnection();
        $source = $memory->documents[10];
        for ($id = 100; $id < 202; $id++) {
            $memory->documents[$id] = [...$source, 'RECORD#' => $id,
                'DOCUMENT_NUMBER' => 'SQ-' . str_pad((string) $id, 15, '0', STR_PAD_LEFT)];
        }
        $number = 'SQ-000000000000201';
        foreach ([100, 101] as $id) {
            $memory->lines[$id + 1000] = [...$memory->lines[$id], 'RECORD#' => $id + 1000, 'DOCUMENT_RECORD#' => 201];
        }
        $db = $this->connection($memory);
        $orders = new OrderService($db, businessDate: static fn (): string => '2026-11-25');
        $pages = new DocumentPages($db, new WebPath('/training'), 'csrf', 'order', orders: $orders);
        $form = $pages->handle('GET', '/modules/sales/orders/new', $this->actor(), [], ['source_quote_number' => $number]);
        self::assertSame(200, $form['status']);
        self::assertStringContainsString('value="' . $number . '" placeholder=', $form['body']);
        self::assertStringNotContainsString('<option value="' . $number . '">', $form['body']);
        self::assertStringContainsString('You can type another Quote number', $form['body']);
        $created = $pages->handle('POST', '/modules/sales/orders/new', $this->actor(),
            $this->request('typed-quote-create', ['source_quote_number' => $number]), []);
        self::assertSame(303, $created['status']);
        $saved = $orders->get($this->actor(), basename($created['headers']['Location']));
        self::assertSame($number, $saved['source_quote_number']);
        self::assertCount(2, $saved['lines']);
        $rejected = $pages->handle('POST', '/modules/sales/orders/new', $this->actor(),
            $this->request('typed-quote-duplicate', ['source_quote_number' => $number]), []);
        self::assertSame(409, $rejected['status']);
        self::assertStringContainsString('Selected Quote is already used by another Order.', $rejected['body']);
        self::assertStringContainsString('value="' . $number . '" placeholder=', $rejected['body']);
    }

    public function testListsFilterPaginationEmptyStatesAndEscaping(): void
    {
        foreach (['quote', 'order'] as $kind) {
            $memory = $kind === 'quote' ? new QuoteMemoryConnection() : new OrderMemoryConnection();
            $db = $this->connection($memory);
            $pages = new DocumentPages($db, new WebPath('/training'), 'csrf', $kind);
            if ($kind === 'quote') {
                $pages->handle('POST', '/modules/sales/quotes/new', $this->actor(), $this->quoteInput(), []);
            } else {
                (new OrderService($db, businessDate: static fn (): string => '2026-11-25'))->create($this->actor(), ['source_quote_number' => 'SQ-000000000000010']);
            }
            $path = '/modules/sales/' . $kind . 's';
            $response = $pages->handle('GET', $path, $this->actor(), [], ['page_size' => '1', 'customer_code' => 'CUST-001', 'status' => 'Draft']);
            self::assertSame(200, $response['status']);
            self::assertStringNotContainsString('Next &gt;</a>', $response['body']);
            self::assertStringNotContainsString('name="page_size"', $response['body']);
            self::assertStringNotContainsString('name="warehouse_id"', $response['body']);
            self::assertStringContainsString('name="' . $kind . '_number"', $response['body']);
            self::assertStringContainsString('name="date_range"', $response['body']);
            self::assertStringContainsString('New ' . ucfirst($kind), $response['body']);
            $response = $pages->handle('GET', $path, $this->actor(), [], ['status' => '<Invalid>']);
            self::assertSame(400, $response['status']);
            self::assertStringContainsString('No ' . $kind . 's match your search.', $response['body']);
            self::assertStringNotContainsString('<Invalid>', $response['body']);
        }
    }

    public function testPermissionsCsrfAndRouteBoundariesCannotBeBypassed(): void
    {
        foreach (['quote', 'order'] as $kind) {
            $db = $this->createMock(Connection::class);
            $db->expects(self::never())->method('query');
            $db->expects(self::never())->method('begin');
            $pages = new DocumentPages($db, new WebPath(), 'csrf', $kind);
            try {
                $pages->handle('POST', '/modules/sales/' . $kind . 's/new', $this->actor(), ['csrf_token' => 'bad'], []);
                self::fail('CSRF required');
            } catch (AppError $error) { self::assertSame(403, $error->status); }
            try {
                $pages->handle('GET', '/modules/sales/' . $kind . 's-extra', $this->actor(), [], []);
                self::fail('Strict route boundary required');
            } catch (AppError $error) { self::assertSame(404, $error->status); }
            $memory = new OrderMemoryConnection();
            $pages = new SalesPages($memory, new WebPath(), 'csrf');
            try {
                $pages->handle('GET', '/modules/sales/' . $kind . 's', $this->actor(false), [], []);
                self::fail('Read permission required');
            } catch (AppError $error) { self::assertSame(403, $error->status); }
        }
    }

    public function testSubmittedOrderOffersInvoiceCreationThenLinksToExistingInvoice(): void
    {
        $memory = new OrderMemoryConnection();
        $db = $this->connection($memory);
        $service = new OrderService($db, businessDate: static fn (): string => '2026-11-25');
        $order = $service->create($this->actor(), ['source_quote_number' => 'SQ-000000000000010']);
        $pages = new DocumentPages($db, new WebPath('/training'), 'csrf', 'order', orders: $service);
        $path = '/modules/sales/orders/' . $order['order_number'];
        $html = $pages->handle('GET', $path, $this->actor(), [], [])['body'];
        self::assertStringNotContainsString('Create Invoice</button>', $html);
        self::assertStringNotContainsString('Customer PO', $html);
        $memory->documents[11]['STATUS'] = 'SUBMITTED';
        $html = $pages->handle('GET', $path, $this->actor(), [], [])['body'];
        self::assertStringContainsString('Create Invoice</button>', $html);
        self::assertStringContainsString('method="post" action="/training/modules/sales/invoices/new"', $html);
        self::assertStringContainsString('name="source_order_number" value="' . $order['order_number'] . '"', $html);
        self::assertStringContainsString('name="csrf_token" value="csrf"', $html);
        self::assertCount(2, $memory->documents); // Viewing the page never creates an Invoice.
        $memory->documents[12] = [...$memory->documents[11], 'RECORD#' => 12, 'DOCUMENT_TYPE' => 'SALES_INVOICE', 'DOCUMENT_NUMBER' => 'SI-1', 'STATUS' => 'DRAFT'];
        $memory->links[] = ['CNY#' => 7, 'SOURCE_DOCUMENT_RECORD#' => 11, 'TARGET_DOCUMENT_RECORD#' => 12];
        foreach (['SUBMITTED', 'IN_PROGRESS', 'CLOSED'] as $status) {
            $memory->documents[11]['STATUS'] = $status;
            $html = $pages->handle('GET', $path, $this->actor(), [], [])['body'];
            self::assertStringNotContainsString('Create Invoice</button>', $html);
            self::assertStringContainsString('href="/training/modules/sales/invoices/SI-1">View Invoice</a>', $html);
        }
        $memory->grants = ['sales.orders:read'];
        $html = $pages->handle('GET', $path, $this->actor(false), [], [])['body'];
        self::assertStringNotContainsString('View Invoice</a>', $html);
    }

    public function testCreateOrderIsDisabledOnlyWhenAnEligibleQuoteHasALinkedOrder(): void
    {
        $memory = new QuoteMemoryConnection();
        $db = $this->connection($memory);
        $pages = new DocumentPages($db, new WebPath('/training'), 'csrf', 'quote');
        $created = $pages->handle('POST', '/modules/sales/quotes/new', $this->actor(), $this->quoteInput(), []);
        $number = basename($created['headers']['Location']);
        $path = '/modules/sales/quotes/' . $number;
        $html = $pages->handle('GET', $path, $this->actor(), [], [])['body'];
        self::assertStringNotContainsString('Create Order</', $html); // Draft Quotes cannot create Orders.
        $memory->documents[1]['STATUS'] = 'SUBMITTED';
        $html = $pages->handle('GET', $path, $this->actor(), [], [])['body'];
        self::assertStringContainsString('href="/training/modules/sales/orders/new?source_quote_number=' . $number . '">Create Order</a>', $html);
        self::assertStringNotContainsString('document-disabled-action', $html);

        $memory->used = true;
        $html = $pages->handle('GET', $path, $this->actor(), [], [])['body'];
        self::assertStringContainsString('disabled title="An Order already exists for this Quote.">Create Order</button>', $html);
        self::assertStringNotContainsString('source_quote_number=', $html); // No navigable creation link remains.
        self::assertCount(1, $memory->documents); // Viewing does not create another document.
        $memory->used = false; // Deleting the linked Draft Order makes the Quote eligible again.
        $html = $pages->handle('GET', $path, $this->actor(), [], [])['body'];
        self::assertStringContainsString('Create Order</a>', $html);

        foreach ([false, true] as $used) {
            $memory->used = $used;
            $memory->grants = ['sales.quotes:read'];
            $html = $pages->handle('GET', $path, $this->actor(false), [], [])['body'];
            self::assertStringNotContainsString('Create Order</', $html);
            $memory->grants[] = 'sales.orders:create';
            $html = $pages->handle('GET', $path, $this->actor(false), [], [])['body'];
            self::assertStringContainsString($used ? 'Create Order</button>' : 'Create Order</a>', $html);
        }
    }

    public function testOrderSuggestionsListOnlyEligibleSubmittedQuotesAndAllowTypingWhenEmpty(): void
    {
        $memory = new OrderMemoryConnection();
        $memory->documents[20] = [...$memory->documents[10], 'RECORD#' => 20,
            'DOCUMENT_NUMBER' => 'SQ-DRAFT', 'STATUS' => 'DRAFT'];
        $memory->documents[30] = [...$memory->documents[10], 'RECORD#' => 30, 'DOCUMENT_NUMBER' => 'SQ-CLAIMED'];
        $memory->links[] = ['CNY#' => 7, 'SOURCE_DOCUMENT_RECORD#' => 30, 'TARGET_DOCUMENT_RECORD#' => 99];
        $memory->documents[40] = [...$memory->documents[10], 'RECORD#' => 40,
            'DOCUMENT_NUMBER' => 'SQ-FOREIGN', 'CNY#' => 8];
        $pages = new DocumentPages($this->connection($memory), new WebPath(), 'csrf', 'order');
        $html = $pages->handle('GET', '/modules/sales/orders/new', $this->actor(), [], [])['body'];
        self::assertStringContainsString('<option value="SQ-000000000000010"', $html);
        foreach (['SQ-DRAFT', 'SQ-CLAIMED', 'SQ-FOREIGN'] as $excluded) {
            self::assertStringNotContainsString('<option value="' . $excluded . '"', $html);
        }
        $memory->documents = [];
        $html = $pages->handle('GET', '/modules/sales/orders/new', $this->actor(), [], [])['body'];
        self::assertStringContainsString('No Quote suggestions are available. You can still enter a Submitted Quote number.', $html);
        self::assertStringContainsString('name="source_quote_number"', $html);
    }

    public function testQuoteAcceptsATypedCustomerCodeWhenNoSuggestionsAreReturned(): void
    {
        $memory = new QuoteMemoryConnection();
        $db = $this->connection($memory, []);
        $pages = new DocumentPages($db, new WebPath('/training'), 'csrf', 'quote', new QuoteService($db));
        $form = $pages->handle('GET', '/modules/sales/quotes/new', $this->actor(), [], []);
        self::assertStringContainsString('No Customer suggestions are available. You can still enter a Customer code.', $form['body']);
        self::assertStringNotContainsString('<option value="CUST-001">', $form['body']);
        $created = $pages->handle('POST', '/modules/sales/quotes/new', $this->actor(), $this->quoteInput(), []);
        self::assertSame(303, $created['status']);
        $quote = (new QuoteService($db))->get($this->actor(), basename($created['headers']['Location']));
        self::assertSame('CUST-001', $quote['customer_code']);
        $edit = $pages->handle('GET', '/modules/sales/quotes/' . $quote['quote_number'] . '/edit', $this->actor(), [], []);
        self::assertStringContainsString('value="CUST-001" placeholder=', $edit['body']);
    }

    public function testCustomerInputRetainsRejectedCodeOutsideSuggestions(): void
    {
        $memory = new QuoteMemoryConnection();
        $db = $this->connection($memory);
        $pages = new DocumentPages($db, new WebPath(), 'csrf', 'quote', new QuoteService($db));
        $input = $this->quoteInput();
        $input['customer_code'] = 'CUST-MISSING';
        $response = $pages->handle('POST', '/modules/sales/quotes/new', $this->actor(), $input, []);
        self::assertSame(400, $response['status']);
        self::assertStringContainsString('value="CUST-MISSING" placeholder=', $response['body']);
        self::assertStringContainsString('<option value="CUST-001">Example Traders</option>', $response['body']);
    }

    public function testProductDropdownRetainsRejectedSelectionOutsideAvailableList(): void
    {
        $memory = new QuoteMemoryConnection();
        $db = $this->connection($memory);
        $pages = new DocumentPages($db, new WebPath(), 'csrf', 'quote', new QuoteService($db));
        $input = $this->quoteInput();
        // A malformed id is rejected when the draft is saved. Unknown but well-formed ids are only checked
        // against Inventory on submit (see QuoteServiceTest::testInventoryReferencesAreValidatedOnSubmit).
        $input['lines'][0]['product_id'] = 'abc';
        $response = $pages->handle('POST', '/modules/sales/quotes/new', $this->actor(), $input, []);
        self::assertSame(400, $response['status']);
        self::assertStringContainsString('<option value="abc" selected>Product abc (not in available list)</option>', $response['body']);
        self::assertStringNotContainsString('<option value="163" selected>', $response['body']);
    }

    public function testQuoteOrderLookupScopesBothDocumentsAndLinkToTheCompany(): void
    {
        $memory = new QuoteMemoryConnection();
        $service = new QuoteService($memory);
        $quote = $service->create($this->actor(), ['customer_code' => 'CUST-001', 'warehouse_id' => 'W01', 'quote_date' => '2026-11-23',
            'lines' => [['product_id' => '163', 'description' => 'Item', 'quantity' => '1', 'unit_price' => '1.00']]]);
        $memory->documents[1]['STATUS'] = 'SUBMITTED';
        $lookups = 0;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(static function (string $sql, array $binds) use ($memory, $quote, &$lookups): array {
            if (str_contains($sql, 'AS LINKED_ORDER_ID')) {
                $lookups++;
                self::assertSame(['company_id' => 7, 'quote_number' => $quote['quote_number']], $binds);
                foreach (["Q.CNY# = L.CNY#", "O.CNY# = L.CNY#", "L.CNY# = :company_id",
                    "Q.DOCUMENT_TYPE = 'SALES_QUOTE'", "Q.DOCUMENT_NUMBER = :quote_number",
                    "O.DOCUMENT_TYPE = 'SALES_ORDER'", 'L.SOURCE_DOCUMENT_RECORD#', 'L.TARGET_DOCUMENT_RECORD#'] as $clause) {
                    self::assertStringContainsString($clause, $sql);
                }
                self::assertStringNotContainsString($quote['quote_number'], $sql);
                return [];
            }
            return $memory->query($sql, $binds);
        });
        $db->expects(self::never())->method('execute');
        $pages = new DocumentPages($db, new WebPath('/training'), 'csrf', 'quote');
        $pages->handle('GET', '/modules/sales/quotes/' . $quote['quote_number'], $this->actor(), [], []);
        self::assertSame(1, $lookups);
    }
}
