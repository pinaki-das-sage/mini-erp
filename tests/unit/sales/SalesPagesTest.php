<?php
declare(strict_types=1);

namespace MiniErp\Tests\unit\sales;

use MiniErp\sales\SalesPages;
use MiniErp\sales\invoices\InvoicePages;
use MiniErp\sales\invoices\InvoiceService;
use MiniErp\sales\payments\PaymentService;
use MiniErp\shared\AppError;
use MiniErp\shared\Config;
use MiniErp\shared\Kernel;
use MiniErp\shared\WebPath;
use MiniErp\shared\database\Connection;
use MiniErp\shared\security\Actor;
use MiniErp\Tests\unit\sales\fixtures\InvoiceMemoryConnection;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/CustomerServiceTest.php';

final class SalesPagesTest extends TestCase
{
    private function actor(bool $admin = true): Actor
    {
        return new Actor('admin', 'admin', [], 7, $admin);
    }

    private function invoiceConnection(InvoiceMemoryConnection $memory): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(static function (string $sql, array $binds = []) use ($memory): array {
            if (str_contains($sql, 'FROM ME_INV_PRODUCTS') && !isset($binds['product_id'])) {
                $ids = $binds;
                unset($ids['company_id']);
                return array_values(array_filter($memory->products, static fn (array $p): bool =>
                    $p['COMPANY_ID'] === $binds['company_id'] && in_array((string) $p['PRODUCT_ID'], $ids, true)));
            }
            return $memory->query($sql, $binds);
        });
        foreach (['begin', 'commit', 'rollback'] as $method) {
            $db->method($method)->willReturnCallback($memory->$method(...));
        }
        $db->method('execute')->willReturnCallback($memory->execute(...));
        return $db;
    }

    private function source(InvoiceMemoryConnection $db): void
    {
        $db->documents[100] = $db->document(100, 'SO-1', 'SALES_ORDER', 'SUBMITTED');
        $db->lines[101] = $db->line(101, 100, 1, 163, '<Product>', '2', '10.25');
    }

    public function testKernelDelegatesSalesAndPreservesMountedUrlsAndOtherModules(): void
    {
        $session = ['actor_id' => 'admin', 'company_id' => 7, 'security_version' => 1, 'csrf_token' => 'csrf'];
        $kernel = new Kernel(Config::fromArray(['APP_BASE_PATH' => '/training']), $session, new InvoiceMemoryConnection());
        $response = $kernel->handle('GET', '/training/modules/sales', []);
        self::assertSame(200, $response['status']);
        self::assertStringContainsString('href="/training/modules/sales/customers"', $response['body']);
        self::assertStringContainsString('href="/training/modules/sales/invoices"', $response['body']);
        self::assertStringContainsString('href="/training/modules/sales/quotes"', $response['body']);
        self::assertStringContainsString('href="/training/modules/sales/orders"', $response['body']);
        self::assertStringContainsString('href="/training/modules/sales/payments"', $response['body']);
        $payments = $kernel->handle('GET', '/training/modules/sales/payments', []);
        self::assertSame(200, $payments['status']);
        self::assertStringContainsString('Customer payments', $payments['body']);
        self::assertSame(404, $kernel->handle('GET', '/training/modules/sales/payments-extra', [])['status']);
        self::assertSame(200, $kernel->handle('GET', '/training/modules/inventory', [])['status']);
        self::assertSame(404, $kernel->handle('GET', '/training/modules/sales/customers-extra', [])['status']);
        $anonymous = [];
        $kernel = new Kernel(Config::fromArray([]), $anonymous);
        self::assertSame(403, $kernel->handle('GET', '/modules/sales/customers', [])['status']);
        self::assertSame(403, $kernel->handle('GET', '/modules/sales/invoices', [])['status']);
        self::assertSame(403, $kernel->handle('GET', '/modules/sales/payments', [])['status']);
    }

    public function testLandingShowsOnlyPermittedSections(): void
    {
        $db = new InvoiceMemoryConnection();
        $db->grants = ['7:admin:sales.customers:read'];
        $pages = new SalesPages($db, new WebPath(), 'csrf');
        $response = $pages->handle('GET', '/modules/sales', $this->actor(false), [], []);
        self::assertStringContainsString('href="/modules/sales/customers"', $response['body']);
        self::assertStringNotContainsString('href="/modules/sales/invoices"', $response['body']);
        self::assertStringNotContainsString('href="/modules/sales/payments"', $response['body']);
        $this->expectException(AppError::class);
        $pages->handle('GET', '/modules/sales/invoices/new', $this->actor(false), [], []);
    }

    public function testCustomerCreateEditListAndEscapingThroughSalesRouter(): void
    {
        $db = new CustomerMemoryConnection();
        $pages = new SalesPages($db, new WebPath('/training'), 'csrf');
        $base = '/modules/sales/customers';
        $form = $pages->handle('GET', $base . '/new', $this->actor(), [], []);
        self::assertSame(200, $form['status']);
        self::assertStringContainsString('pattern="[0-9]{10}"', $form['body']);
        self::assertStringContainsString('Digits are not allowed.', $form['body']);
        self::assertStringContainsString('Exactly 10 digits, without spaces or punctuation.', $form['body']);
        foreach (['email_address', 'phone_number'] as $field) {
            self::assertMatchesRegularExpression('/<input\b[^>]*name="' . $field . '"[^>]*\brequired\b/s', $form['body']);
        }
        $response = $pages->handle('POST', $base . '/new', $this->actor(), [
            'csrf_token' => 'csrf', 'action_reference' => 'customer-create', 'customer_name' => 'Customer', 'billing_address_line_2' => '<Suite>',
            'email_address' => 'customer@example.com', 'phone_number' => '9876543210',
            'billing_address_line_1' => '12 Market Road', 'city' => 'Bengaluru', 'country' => 'India',
        ], []);
        self::assertSame(303, $response['status']);
        self::assertSame('/training/modules/sales/customers/1', $response['headers']['Location']);
        $response = $pages->handle('POST', $base . '/1/edit', $this->actor(), [
            'csrf_token' => 'csrf', 'action_reference' => 'customer-edit', 'contact_name' => 'Updated contact',
        ], []);
        self::assertSame(303, $response['status']);
        $html = $pages->handle('GET', $base . '/1', $this->actor(), [], [])['body'];
        self::assertStringContainsString('Customer', $html);
        self::assertStringContainsString('Updated contact', $html);
        self::assertStringContainsString('&lt;Suite&gt;', $html);
        self::assertStringContainsString('Customer', $pages->handle('GET', $base, $this->actor(), [], [])['body']);
    }

    public function testInvalidCsrfCannotWriteCustomersOrInvoices(): void
    {
        foreach (['customers', 'invoices'] as $section) {
            $db = $this->createMock(Connection::class);
            $db->expects(self::never())->method('query');
            $db->expects(self::never())->method('begin');
            try {
                (new SalesPages($db, new WebPath(), 'csrf'))->handle('POST', '/modules/sales/' . $section . '/new',
                    $this->actor(), ['csrf_token' => 'wrong'], []);
                self::fail('Expected CSRF rejection');
            } catch (AppError $error) { self::assertSame(403, $error->status); }
        }
    }

    public function testInvoiceAllowsTypedOrdersBeyondSuggestionsAndRetainsRejectedInput(): void
    {
        $memory = new InvoiceMemoryConnection();
        for ($id = 100; $id <= 201; $id++) {
            $memory->documents[$id] = $memory->document($id, 'SO-' . str_pad((string) $id, 15, '0', STR_PAD_LEFT), 'SALES_ORDER', 'SUBMITTED');
        }
        $number = 'SO-000000000000201';
        $memory->lines[3001] = $memory->line(3001, 201, 1, 163, 'Typed Order item', '3', '2.50');
        $db = $this->invoiceConnection($memory);
        $pages = new InvoicePages($db, new WebPath('/training'), 'csrf', static fn (): string => '2026-11-25');
        $base = '/modules/sales/invoices';
        $html = $pages->handle('GET', $base . '/new', $this->actor(), [], [])['body'];
        self::assertStringNotContainsString('<option value="' . $number . '"', $html);
        self::assertStringContainsString('You can type another Order number', $html);
        $created = $pages->handle('POST', $base . '/new', $this->actor(), [
            'csrf_token' => 'csrf', 'action_reference' => 'typed-order-create', 'source_order_number' => $number,
        ], []);
        self::assertSame(303, $created['status']);
        $invoice = (new InvoiceService($db))->get($this->actor(), basename($created['headers']['Location']));
        self::assertSame($number, $invoice['source_order_number']);
        self::assertSame('7.50', $invoice['document_total']);
        $rejected = $pages->handle('POST', $base . '/new', $this->actor(), [
            'csrf_token' => 'csrf', 'action_reference' => 'typed-order-duplicate', 'source_order_number' => $number,
        ], []);
        self::assertSame(409, $rejected['status']);
        self::assertStringContainsString('value="' . $number . '" placeholder=', $rejected['body']);

        $memory->documents = [];
        $html = $pages->handle('GET', $base . '/new', $this->actor(), [], [])['body'];
        self::assertStringContainsString('No Order suggestions are available. You can still enter a Submitted Order number.', $html);
        self::assertStringContainsString('name="source_order_number"', $html);
    }

    public function testInvoiceCreatesFromOrderAndEditsOnlyHeader(): void
    {
        $memory = new InvoiceMemoryConnection();
        $this->source($memory);
        $db = $this->invoiceConnection($memory);
        $pages = new InvoicePages($db, new WebPath('/training'), 'csrf', static fn (): string => '2026-11-25');
        $base = '/modules/sales/invoices';
        $html = $pages->handle('GET', $base . '/new', $this->actor(), [], [])['body'];
        self::assertStringContainsString('name="source_order_number"', $html);
        self::assertMatchesRegularExpression('/<input\b[^>]*name="source_order_number"[^>]*required/s', $html);
        self::assertStringContainsString('<option value="SO-1"', $html);
        self::assertStringContainsString('list="invoice-order-options"', $html);
        self::assertStringContainsString('<datalist id="invoice-order-options">', $html);
        self::assertStringNotContainsString('name="customer_code"', $html);
        $response = $pages->handle('POST', $base . '/new', $this->actor(), [
            'csrf_token' => 'csrf', 'action_reference' => 'invoice-create', 'source_order_number' => 'SO-1',
        ], []);
        self::assertSame(303, $response['status']);
        $number = basename($response['headers']['Location']);
        $newForm = $pages->handle('GET', $base . '/new', $this->actor(), [], [])['body'];
        self::assertStringNotContainsString('<option value="SO-1"', $newForm);
        self::assertStringContainsString('No Order suggestions are available. You can still enter a Submitted Order number.', $newForm);
        $html = $pages->handle('GET', $base . '/' . $number . '/edit', $this->actor(), [], [])['body'];
        self::assertStringContainsString('&lt;Product&gt;', $html);
        self::assertStringContainsString('name="expected_version" value="1"', $html);
        self::assertStringNotContainsString('name="lines[', $html);
        self::assertStringNotContainsString('name="source_order_number"', $html);
        $lines = $memory->lines;
        $response = $pages->handle('POST', $base . '/' . $number . '/edit', $this->actor(), [
            'csrf_token' => 'csrf', 'action_reference' => 'invoice-edit', 'expected_version' => '1',
            'invoice_date' => '2026-11-25', 'due_date' => '', 'notes' => 'Updated notes',
        ], []);
        self::assertSame(303, $response['status']);
        $saved = (new InvoiceService($db))->get($this->actor(), $number);
        self::assertSame(2, $saved['current_version']);
        self::assertSame('Updated notes', $saved['notes']);
        self::assertSame('2026-12-25', $saved['due_date']);
        self::assertSame($lines, $memory->lines);
        $response = $pages->handle('POST', $base . '/' . $number . '/edit', $this->actor(), [
            'csrf_token' => 'csrf', 'action_reference' => 'invoice-stale', 'expected_version' => '1', 'notes' => '<Unsaved>',
        ], []);
        self::assertSame(409, $response['status']);
        self::assertStringContainsString('name="expected_version" value="1"', $response['body']);
        self::assertStringContainsString('&lt;Unsaved&gt;', $response['body']);
        self::assertStringContainsString('value="invoice-stale"', $response['body']);
        self::assertSame('Updated notes', (new InvoiceService($db))->get($this->actor(), $number)['notes']);
        $detail = $pages->handle('GET', $base . '/' . $number, $this->actor(), [], [])['body'];
        self::assertStringContainsString('/training/modules/sales/payments/history?invoice_number=' . $number, $detail);
        self::assertStringNotContainsString('/modules/sales/payments/new?invoice_number=', $detail);
    }

    public function testInvoiceSourceDropdownExcludesDraftProgressClosedAndForeignOrders(): void
    {
        $memory = new InvoiceMemoryConnection();
        $this->source($memory);
        foreach (['DRAFT', 'IN_PROGRESS', 'CLOSED'] as $index => $status) {
            $id = 200 + $index;
            $memory->documents[$id] = $memory->document($id, 'SO-' . $status, 'SALES_ORDER', $status);
        }
        $memory->documents[300] = [...$memory->document(300, 'SO-FOREIGN', 'SALES_ORDER', 'SUBMITTED'), 'CNY#' => 8];
        $pages = new InvoicePages($this->invoiceConnection($memory), new WebPath(), 'csrf');
        $html = $pages->handle('GET', '/modules/sales/invoices/new', $this->actor(), [], [])['body'];
        self::assertStringContainsString('<option value="SO-1"', $html);
        foreach (['DRAFT', 'IN_PROGRESS', 'CLOSED', 'FOREIGN'] as $excluded) {
            self::assertStringNotContainsString('<option value="SO-' . $excluded . '"', $html);
        }
        $retry = $pages->handle('POST', '/modules/sales/invoices/new', $this->actor(),
            ['csrf_token' => 'csrf', 'action_reference' => 'invalid reference', 'source_order_number' => 'SO-1'], []);
        self::assertSame(400, $retry['status']);
        self::assertStringContainsString('value="SO-1" placeholder=', $retry['body']);
    }

    public function testInvoicePaymentLinksRespectStatusPermissionsAndOutstandingBalance(): void
    {
        $memory = new InvoiceMemoryConnection();
        $this->source($memory);
        $db = $this->invoiceConnection($memory);
        $clock = static fn (): string => '2026-11-26';
        $service = new InvoiceService($db, $clock);
        $invoice = $service->create($this->actor(), ['source_order_number' => 'SO-1']);
        $number = $invoice['invoice_number'];
        $pages = new InvoicePages($db, new WebPath('/training'), 'csrf', $clock);
        $path = '/modules/sales/invoices/' . $number;
        $recordUrl = '/training/modules/sales/payments/new?invoice_number=' . $number;
        $historyUrl = '/training/modules/sales/payments/history?invoice_number=' . $number;
        $service->action($this->actor(), $number, 'submit', ['expected_version' => 1]);
        $html = $pages->handle('GET', $path, $this->actor(), [], [])['body'];
        self::assertStringContainsString($recordUrl, $html);
        self::assertStringContainsString($historyUrl, $html);
        $memory->grants = ['7:admin:sales.invoices:read'];
        $html = $pages->handle('GET', $path, $this->actor(false), [], [])['body'];
        self::assertStringNotContainsString($recordUrl, $html);
        self::assertStringNotContainsString($historyUrl, $html);
        $memory->grants[] = '7:admin:sales.payments:read';
        $html = $pages->handle('GET', $path, $this->actor(false), [], [])['body'];
        self::assertStringNotContainsString($recordUrl, $html);
        self::assertStringContainsString($historyUrl, $html);
        $memory->grants = ['7:admin:sales.invoices:read', '7:admin:sales.payments:record'];
        $html = $pages->handle('GET', $path, $this->actor(false), [], [])['body'];
        self::assertStringContainsString($recordUrl, $html);
        self::assertStringNotContainsString($historyUrl, $html);
        (new PaymentService($db, $clock))->record($this->actor(), $number, [
            'expected_version' => 2, 'payment_amount' => '20.50', 'payment_date' => '2026-11-26',
            'payment_reference' => 'Full payment', 'action_reference' => 'invoice-paid',
        ]);
        $html = $pages->handle('GET', $path, $this->actor(), [], [])['body'];
        self::assertStringNotContainsString($recordUrl, $html);
        self::assertStringContainsString($historyUrl, $html);
    }

    public function testInvoiceConfirmationActionsUseVersionsAndExistingWorkflow(): void
    {
        $memory = new InvoiceMemoryConnection();
        $this->source($memory);
        $db = $this->invoiceConnection($memory);
        $service = new InvoiceService($db, static fn (): string => '2026-11-25');
        $invoice = $service->create($this->actor(), ['source_order_number' => 'SO-1']);
        $number = $invoice['invoice_number'];
        $pages = new InvoicePages($db, new WebPath('/training'), 'csrf', static fn (): string => '2026-11-25');
        $base = '/modules/sales/invoices/' . $number;
        foreach (['submit', 'move-to-draft', 'delete'] as $index => $action) {
            $response = $pages->handle('GET', $base . '/' . $action, $this->actor(), [], []);
            self::assertSame(200, $response['status']);
            self::assertStringContainsString('name="expected_version"', $response['body']);
            $response = $pages->handle('POST', $base . '/' . $action, $this->actor(), [
                'csrf_token' => 'csrf', 'expected_version' => (string) ($index + 1), 'action_reference' => 'action-' . $action,
            ], []);
            self::assertSame(303, $response['status']);
            self::assertSame($action === 'submit' ? '20.50' : '0.00', $memory->customers[1]['BALANCE']);
        }
        self::assertSame('/training/modules/sales/invoices', $response['headers']['Location']);
        self::assertCount(1, $memory->documents);
        self::assertSame([], $memory->links);
    }

    public function testInvoiceListRendersAndReportsInvalidFilters(): void
    {
        $db = $this->createMock(Connection::class);
        $memory = new InvoiceMemoryConnection();
        $db->method('query')->willReturnCallback(static function (string $sql, array $binds = []) use ($memory): array {
            if (str_contains($sql, 'WITH LINE_TOTALS')) { return []; }
            return $memory->query($sql, $binds);
        });
        $pages = new SalesPages($db, new WebPath('/training'), 'csrf');
        $response = $pages->handle('GET', '/modules/sales/invoices', $this->actor(), [], []);
        self::assertSame(200, $response['status']);
        self::assertStringContainsString('No invoices match your search.', $response['body']);
        self::assertStringContainsString('href="/training/modules/sales/invoices/new"', $response['body']);
        $response = $pages->handle('GET', '/modules/sales/invoices', $this->actor(), [], ['status' => '<Invalid>']);
        self::assertSame(400, $response['status']);
        self::assertStringContainsString('role="alert"', $response['body']);
    }
}
