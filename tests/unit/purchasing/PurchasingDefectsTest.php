<?php
declare(strict_types=1);

namespace MiniErp\Tests\unit\purchasing;

use MiniErp\purchasing\controller\PurchasingDocumentController;
use MiniErp\purchasing\controller\VendorController;
use MiniErp\purchasing\model\PurchasingDocumentModel;
use MiniErp\purchasing\model\VendorModel;
use MiniErp\shared\AppError;
use MiniErp\shared\database\Connection;
use MiniErp\shared\security\Actor;
use PHPUnit\Framework\TestCase;

final class PurchasingDefectsTest extends TestCase
{
    private function actor(): Actor { return new Actor('buyer', 'buyer', [], 7, true); }
    private function line(): array
    {
        return ['id' => 11, 'lineno' => 1, 'product_id' => 31, 'description' => 'Widget',
            'quantity' => 2, 'unitcost' => 0, 'lineamount' => 0, 'notes' => ''];
    }
    private function order(): array
    {
        return ['recordtype' => 'order', 'vendor_id' => 1, 'doc_date' => '2026-12-10',
            'vendor_ref' => '', 'delivery_addr' => 'Warehouse road', 'payment_terms' => 'net_30',
            'notes' => '', 'status' => 'draft', 'duedate' => null];
    }
    private function saved(array $overrides = []): array
    {
        return array_replace(['RECORDTYPE' => 'order', 'STATUS' => 'draft', 'VERSION' => '2026-12-14T10:00:00.000003',
            'VENDOR_ID' => 1, 'DOCNO' => 'PO-001', 'DOC_DATE' => '2026-12-10',
            'PAYMENT_TERMS' => 'net_30', 'VENDOR_REF' => '', 'DELIVERY_ADDR' => 'Warehouse road',
            'SOURCE_DOC_ID' => null], $overrides);
    }
    private function connection(?callable $query = null): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('execute')->willReturn(1);
        $versionReads = 0;
        $db->method('query')->willReturnCallback(function (string $sql, array $params) use ($query, &$versionReads): array {
            $answer = $query ? $query($sql, $params) : null;
            if ($answer !== null) return $answer;
            if (str_contains($sql, 'ME_OBJECTS')) return [['ACTIVE' => 1, 'ALLOW_CREATE' => 1, 'ALLOW_READ' => 1, 'ALLOW_UPDATE' => 1]];
            if (str_contains($sql, 'ME_OBJECT_ACTIONS')) return [['ACTION_CODE' => 'submit']];
            if (str_contains($sql, 'NEXTVAL') || str_contains($sql, 'FROM ME_COMPANY')) return [['ID' => 1]];
            if (str_contains($sql, 'LAST_NUMBER')) return [['LAST_NUMBER' => 0]];
            if (str_starts_with($sql, 'SELECT TO_CHAR')) return [['VERSION' => ++$versionReads === 1 ? '2026-12-14T10:00:00.000003' : '2026-12-14T10:00:00.000004']];
            if (str_contains($sql, 'FROM ME_PUR_VENDOR')) return [['STATUS' => 'active', 'NAME' => 'Vendor', 'VERSION' => '2026-12-14T10:00:00.000003']];
            if (str_contains($sql, 'FROM ME_INV_PRODUCTS')) return [['PRODUCT_ID' => 31, 'WAREHOUSE_ID' => 'W01', 'IS_ACTIVE' => 'Y']];
            if (str_contains($sql, 'COUNT(*)')) return [['LINE_COUNT' => 1, 'UNIQUE_LINES' => 1, 'TOTAL' => 0]];
            if (str_contains($sql, 'FROM ME_PUR_DOC_ENTRY')) return [array_change_key_case($this->line(), CASE_UPPER)];
            if (str_contains($sql, 'FROM ME_PUR_DOC')) return [$this->saved()];
            self::fail('Unexpected query: ' . $sql);
        });
        return $db;
    }
    private function invalid(callable $operation, string $message): void
    {
        try { $operation(); self::fail('Expected validation failure'); }
        catch (AppError $error) {
            self::assertSame('VALIDATION_ERROR', $error->errorCode);
            self::assertSame(400, $error->status);
            self::assertStringContainsString($message, $error->getMessage());
        }
    }
    public function testVendorRejectsNumericNamesBeforeStartingTransaction(): void
    {
        $db = $this->connection();
        $db->expects(self::never())->method('begin');
        $controller = new VendorController(new VendorModel($db));
        foreach (['contact', 'city', 'state', 'country'] as $field) {
            $input = ['name' => 'Vendor', 'addr_1' => 'Road', 'city' => 'Hyderabad', 'country' => 'India', $field => '１２３٤٥'];
            $this->invalid(fn () => $controller->create($this->actor(), $input, [], []), $field);
        }
    }
    public function testLocationsRejectAlphanumericAndUnsupportedCharactersBeforeWriting(): void
    {
        $db = $this->connection();
        $db->expects(self::never())->method('begin');
        $controller = new VendorController(new VendorModel($db));
        foreach (['city', 'state', 'country'] as $field) {
            foreach (['Hyderabad123', 'New York 2', 'भारत१', 'Paris１２', 'Texas@', 'France_'] as $value) {
                $input = ['name' => 'Vendor', 'addr_1' => 'Road', 'city' => 'Hyderabad', 'country' => 'India', $field => $value];
                $this->invalid(fn () => $controller->create($this->actor(), $input, [], []), $field);
            }
        }
    }
    public function testUnicodeNamesAndLocationsAreAccepted(): void
    {
        $db = $this->connection();
        $db->expects(self::exactly(3))->method('commit');
        foreach (["O'Connor-José", '李 小龍', 'अंजली शर्मा'] as $contact) {
            $result = (new VendorController(new VendorModel($db)))->create($this->actor(),
                ['name' => 'Vendor', 'addr_1' => 'Road', 'city' => "L'Haÿ-les-Roses", 'state' => 'Île-de-France', 'country' => 'भारत', 'contact' => $contact], [], []);
            self::assertSame(1, $result['id']);
        }
    }
    public function testOrderCreateRejectsDuplicateProductsBeforeWriting(): void
    {
        $db = $this->connection(); $db->expects(self::never())->method('begin');
        $line = $this->line(); unset($line['id']);
        $this->invalid(fn () => (new PurchasingDocumentController(new PurchasingDocumentModel($db)))->create(
            $this->actor(), array_diff_key($this->order(), ['duedate' => true]) + ['entries' => [$line, array_replace($line, ['lineno' => 2])]], [], []), 'unique');
    }
    public function testOrderRejectsInvoiceOnlyFieldsOnCreateAndUpdate(): void
    {
        $db = $this->connection(); $db->expects(self::never())->method('begin');
        $controller = new PurchasingDocumentController(new PurchasingDocumentModel($db));
        foreach (['duedate', 'amountdue', 'invoice_id', 'receiver_id'] as $field) {
            $this->invalid(fn () => $controller->create($this->actor(), $this->order() + [$field => '2026-12-20'], [], []), 'Unsupported field');
            $this->invalid(fn () => $controller->update($this->actor(), [$field => '2026-12-20'], ['id' => '1'], []), 'Unsupported field');
        }
    }
    public function testFractionalQuantityFailsCreateAndUpdateContracts(): void
    {
        $db = $this->connection(); $db->expects(self::never())->method('begin');
        $controller = new PurchasingDocumentController(new PurchasingDocumentModel($db));
        $line = $this->line(); unset($line['id']);
        foreach ([2.4, 0.5, 0, -1] as $quantity) {
            $this->invalid(fn () => $controller->create($this->actor(), array_diff_key($this->order(), ['duedate' => true]) + ['entries' => [array_replace($line, ['quantity' => $quantity])]], [], []), 'quantity');
            $this->invalid(fn () => $controller->update($this->actor(), ['entries' => [['id' => 11, 'quantity' => $quantity]]], ['id' => '1'], []), 'quantity');
        }
    }
    public function testInactiveProductIsRejectedOnOrderCreateUpdateAndSubmit(): void
    {
        foreach (['create', 'update', 'submit'] as $operation) {
            $db = $this->connection(fn (string $sql) => str_contains($sql, 'FROM ME_INV_PRODUCTS')
                ? [['PRODUCT_ID' => 31, 'WAREHOUSE_ID' => 'W01', 'IS_ACTIVE' => 'N']] : null);
            $db->expects(self::once())->method('rollback');
            $model = new PurchasingDocumentModel($db);
            $this->invalid(fn () => match ($operation) {
                'create' => $model->create($this->actor(), $this->order(), [$this->line()]),
                'update' => $model->update($this->actor(), 1, ['notes' => 'Only a header edit']),
                'submit' => $model->update($this->actor(), 1, ['status' => 'submitted']),
            }, 'active');
        }
    }
    public function testOrderSubmissionRequiresNonblankAddress(): void
    {
        foreach ([null, '', '   '] as $address) {
            $db = $this->connection(fn (string $sql) => str_contains($sql, 'AS VERSION, VENDOR_ID')
                ? [$this->saved(['DELIVERY_ADDR' => $address])] : null);
            $db->expects(self::once())->method('rollback');
            $this->invalid(fn () => (new PurchasingDocumentModel($db))->update($this->actor(), 1, ['status' => 'submitted']), 'Delivery address');
        }
    }
    public function testDownstreamCreationRequiresSourceAddressAndActiveReceiverProducts(): void
    {
        foreach (['receiver', 'invoice'] as $type) {
            foreach ([true, false] as $hasAddress) {
                $db = $this->connection(function (string $sql) use ($type, $hasAddress): ?array {
                    if (str_contains($sql, 'SOURCE_DOC_ID = :source_id')) return [];
                    if (str_contains($sql, 'SELECT ID, VENDOR_ID, RECORDTYPE')) return [[
                        'ID' => 1, 'VENDOR_ID' => 1, 'RECORDTYPE' => $type === 'receiver' ? 'order' : 'receiver',
                        'STATUS' => $type === 'receiver' ? 'submitted' : 'received', 'SOURCE_DATE' => '2026-12-10',
                        'DELIVERY_ADDR' => $hasAddress ? 'Road' : ' ', 'PAYMENT_TERMS' => 'net_30', 'VENDOR_REF' => '',
                    ]];
                    if (str_contains($sql, 'ME_INV_PRODUCTS')) return [['PRODUCT_ID' => 31, 'WAREHOUSE_ID' => 'W01', 'IS_ACTIVE' => 'N']];
                    return null;
                });
                $model = new PurchasingDocumentModel($db);
                $operation = fn () => $model->create($this->actor(), ['recordtype' => $type, 'source_document_id' => 1, 'doc_date' => '2026-12-10', 'notes' => ''], []);
                if (!$hasAddress || $type === 'receiver') {
                    $db->expects(self::once())->method('rollback');
                    $this->invalid($operation, !$hasAddress ? 'Delivery address' : 'active');
                } else {
                    // A received product may later be deactivated; accounting its receipt remains valid.
                    $db->expects(self::once())->method('commit');
                    self::assertSame(1, $operation()['id']);
                }
            }
        }
    }
    public function testPartialOrderUpdateChecksUnchangedLinesForDuplicateProducts(): void
    {
        $db = $this->connection(fn (string $sql) => str_starts_with($sql, 'SELECT PRODUCT_ID FROM ME_PUR_DOC_ENTRY')
            ? [['PRODUCT_ID' => 31], ['PRODUCT_ID' => 31]] : null);
        $db->expects(self::once())->method('rollback');
        $this->invalid(fn () => (new PurchasingDocumentModel($db))->update($this->actor(), 1, ['notes' => 'Edit']), 'unique');
    }
    public function testReceiverAndInvoiceEditCannotPredateSource(): void
    {
        foreach (['receiver', 'invoice'] as $type) {
            $db = $this->connection(function (string $sql) use ($type): ?array {
                if (str_contains($sql, 'AS SOURCE_DATE')) return [['SOURCE_DATE' => '2026-12-10']];
                if (str_contains($sql, 'AS VERSION, VENDOR_ID')) return [$this->saved(['RECORDTYPE' => $type, 'SOURCE_DOC_ID' => 2])];
                return null;
            });
            $db->expects(self::once())->method('rollback');
            $this->invalid(fn () => (new PurchasingDocumentModel($db))->update($this->actor(), 1, ['doc_date' => '2026-12-09']), 'source document date');
        }
    }
    public function testZeroCostWorkflowAndValidDatesSucceed(): void
    {
        foreach (['order', 'receiver', 'invoice'] as $type) {
            $db = $this->connection(function (string $sql) use ($type): ?array {
                if (str_contains($sql, 'AS SOURCE_DATE')) return [['SOURCE_DATE' => '2026-12-10']];
                if (str_contains($sql, 'AS VERSION, VENDOR_ID')) return [$this->saved([
                    'RECORDTYPE' => $type, 'DOCNO' => $type === 'invoice' ? 'INV-001' : 'PO-001', 'SOURCE_DOC_ID' => $type === 'order' ? null : 2])];
                if (str_contains($sql, 'SELECT RECORDTYPE, STATUS, VENDOR_ID, PAYMENT_TERMS')) return [$this->saved(['RECORDTYPE' => 'receiver', 'STATUS' => 'received'])];
                return null;
            });
            $db->expects(self::once())->method('commit');
            $result = (new PurchasingDocumentModel($db))->update($this->actor(), 1, $type === 'receiver'
                ? ['doc_date' => '2026-12-10'] : ['status' => 'submitted']);
            self::assertSame('2026-12-14T10:00:00.000004', $result['current_version']);
            self::assertSame($type === 'receiver' ? 'draft' : 'submitted', $result['status']);
        }
    }
    public function testUpdateEndpointsRequireVersionAndRetryProtectionBeforeWriting(): void
    {
        $db = $this->connection();
        $db->expects(self::never())->method('begin');
        $controllers = [new VendorController(new VendorModel($db)),
            new PurchasingDocumentController(new PurchasingDocumentModel($db))];
        foreach ($controllers as $controller) {
            $business = $controller instanceof VendorController ? ['status' => 'inactive'] : ['notes' => 'Changed'];
            foreach ([[], ['expected_version' => '2026-12-14T10:00:00.000003'], ['action_reference' => 'retry']] as $metadata) {
                $this->invalid(fn () => $controller->update($this->actor(), $business + $metadata, ['id' => '1'], []), 'expected_version');
            }
        }
    }

    public function testUpdateEndpointsAcceptProtectedBusinessChanges(): void
    {
        foreach (['vendor', 'document'] as $type) {
            $db = $this->connection();
            $db->expects(self::once())->method('commit');
            $controller = $type === 'vendor' ? new VendorController(new VendorModel($db))
                : new PurchasingDocumentController(new PurchasingDocumentModel($db));
            $business = $type === 'vendor' ? ['status' => 'inactive'] : ['notes' => 'Changed'];
            $result = $controller->update($this->actor(), $business + [
                'expected_version' => '2026-12-14T10:00:00.000003', 'action_reference' => 'protected-' . $type,
            ], ['id' => '1'], []);
            self::assertSame(1, $result['id']);
            self::assertSame('2026-12-14T10:00:00.000004', $result['current_version']);
        }
    }

    public function testProductLookupFiltersInactiveProductsBeforeApplyingLimit(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())->method('query')->willReturnCallback(static function (string $sql, array $params): array {
            self::assertStringContainsString("AND IS_ACTIVE = 'Y'", $sql);
            self::assertSame(['company_id' => 7, 'warehouse_id' => 'W01', 'search' => '%Widget%'], $params);
            return [['PRODUCT_ID' => 31, 'PRODUCT_NAME' => 'Widget', 'SKU' => 'W-31', 'IS_ACTIVE' => 'Y']];
        });
        $products = (new \MiniErp\purchasing\model\PurchasingReferenceModel($db))->products($this->actor(), 'Widget');
        self::assertSame([['product_id' => 31, 'name' => 'Widget', 'sku' => 'W-31', 'active' => true]], $products);
    }

    public function testVendorSearchIsBoundAndPaginatedAcrossDataset(): void
    {
        $db = $this->connection(function (string $sql, array $params): ?array {
            if (str_contains($sql, 'FROM ME_PUR_VENDOR')) {
                self::assertStringContainsString('UPPER(NAME) LIKE', $sql);
                self::assertStringContainsString('UPPER(VENDOR_ID) LIKE', $sql);
                self::assertStringContainsString('OFFSET :offset ROWS FETCH NEXT :limit', $sql);
                self::assertSame(['company_id' => 7, 'search' => '%V-900%', 'offset' => 25, 'limit' => 25], $params);
                return [];
            }
            return null;
        });
        self::assertSame([], (new VendorController(new VendorModel($db)))->list($this->actor(), [], [], ['search' => 'V-900', 'page' => '2', 'page_size' => '25']));
    }
    public function testStaleVendorAndDocumentUpdatesFailBeforeBusinessWrites(): void
    {
        foreach (['vendor', 'document'] as $type) {
            $db = $this->connection();
            $db->expects(self::once())->method('execute')->with(self::stringContains('INSERT INTO ME_ACTIONS'))->willReturn(1);
            $db->expects(self::once())->method('rollback');
            try {
                $changes = ['expected_version' => '2026-12-14T10:00:00.000002', 'action_reference' => 'stale', 'notes' => 'new'];
                if ($type === 'vendor') (new VendorModel($db))->update($this->actor(), 1, $changes);
                else (new PurchasingDocumentModel($db))->update($this->actor(), 1, $changes);
                self::fail('Stale update accepted');
            } catch (AppError $error) {
                self::assertSame('STALE_VERSION', $error->errorCode);
                self::assertSame(409, $error->status);
            }
        }
    }
    public function testReceiveRechecksProductAndPostsZeroCostLinesInSharedTransaction(): void
    {
        foreach (['N', 'Y'] as $active) {
            $db = $this->connection(function (string $sql, array $params) use ($active): ?array {
                if (str_contains($sql, 'SELECT RECORDTYPE, SOURCE_DOC_ID')) return [['RECORDTYPE' => 'receiver', 'SOURCE_DOC_ID' => 2]];
                if (str_contains($sql, 'SELECT RECORDTYPE, STATUS, TO_CHAR(DOC_DATE')) return [$this->saved(['STATUS' => 'submitted'])];
                if (str_contains($sql, 'AS VERSION, DELIVERY_ADDR')) return [$this->saved(['RECORDTYPE' => 'receiver', 'SOURCE_DOC_ID' => 2])];
                if (str_contains($sql, 'FROM ME_INV_PRODUCTS')) return [['PRODUCT_ID' => 31, 'WAREHOUSE_ID' => 'W01', 'IS_ACTIVE' => $active]];
                if (str_contains($sql, 'SELECT ON_HAND')) return [['ON_HAND' => 0]];
                if (str_contains($sql, 'FROM ME_INV_STOCK_MOVEMENT')) return [];
                return null;
            });
            if ($active === 'N') {
                $db->expects(self::once())->method('rollback');
                $this->invalid(fn () => (new PurchasingDocumentModel($db))->update($this->actor(), 1, ['status' => 'received']), 'active');
            } else {
                $writes = [];
                $db->method('execute')->willReturnCallback(static function (string $sql, array $params) use (&$writes): int { $writes[] = [$sql, $params]; return 1; });
                $db->expects(self::once())->method('begin');
                $db->expects(self::once())->method('commit');
                $result = (new PurchasingDocumentModel($db))->update($this->actor(), 1, ['status' => 'received']);
                self::assertSame('received', $result['status']);
                $stockWrites = array_values(array_filter($writes, static fn (array $write): bool => str_contains($write[0], 'UPDATE ME_INV_STOCK_BALANCE')));
                self::assertCount(1, $stockWrites);
                self::assertSame(2, $stockWrites[0][1]['quantity']);
                self::assertSame(7, $stockWrites[0][1]['company_id']);
            }
        }
    }
    public function testProductNamesAreReturnedForAllDocumentTypesWithOneScopedQuery(): void
    {
        foreach (['order', 'receiver', 'invoice'] as $type) {
            $db = $this->createMock(Connection::class);
            $db->expects(self::once())->method('query')->willReturnCallback(static function (string $sql, array $params) use ($type): array {
                self::assertStringContainsString('P.COMPANY_ID = E.CNYID AND P.PRODUCT_ID = E.PRODUCT_ID', $sql);
                self::assertSame(['company_id' => 7, 'id' => 1], $params);
                $row = array_fill_keys(explode(' ', 'DOC_CNYID DOC_ID VERSION VENDOR_ID DOCNO DOC_DATE VENDOR_REF DELIVERY_ADDR PAYMENT_TERMS STATUS DUEDATE RECORDTYPE SOURCE_DOC_ID DOC_NOTES AMOUNTDUE TOTAL DOC_CREATEDBY DOC_MODIFIEDBY DOC_WHENCREATED DOC_WHENMODIFIED ENTRY_CNYID ENTRY_ID ENTRY_DOC_ID LINENO PRODUCT_ID PRODUCT_NAME DESCRIPTION QUANTITY UNITCOST LINEAMOUNT NOTES ENTRY_CREATEDBY ENTRY_MODIFIEDBY ENTRY_WHENCREATED ENTRY_WHENMODIFIED ORDER_ID RECEIVER_ID INVOICE_ID'), null);
                return [array_replace($row, ['DOC_CNYID' => 7, 'DOC_ID' => 1, 'VERSION' => '2026-12-14T10:00:00.000003', 'VENDOR_ID' => 1, 'RECORDTYPE' => $type,
                    'ENTRY_CNYID' => 7, 'ENTRY_ID' => 11, 'ENTRY_DOC_ID' => 1, 'LINENO' => 1, 'PRODUCT_ID' => 31, 'PRODUCT_NAME' => 'Widget 名', 'DESCRIPTION' => 'Custom text'])];
            });
            $result = (new PurchasingDocumentModel($db))->find($this->actor(), 1);
            self::assertSame('Widget 名', $result['entries'][0]['product_name']);
            self::assertSame('Custom text', $result['entries'][0]['description']);
            self::assertSame('2026-12-14T10:00:00.000003', $result['current_version']);
        }
    }

}
