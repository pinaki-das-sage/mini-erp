<?php
declare(strict_types=1);

namespace MiniErp\Tests\unit;

use MiniErp\purchasing\model\PurchasingDocumentModel;
use MiniErp\shared\AppError;
use MiniErp\shared\database\Connection;
use MiniErp\shared\security\Actor;
use PHPUnit\Framework\TestCase;

final class PurchasingWorkflowTest extends TestCase
{
    private function actor(): Actor { return new Actor('u', 'admin', [], 7, true); }

    private function database(string $type, array &$writes, string $status = 'draft', bool $failStock = false): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())->method('begin');
        $db->method('query')->willReturnCallback(static function (string $sql, array $p) use ($type, $status): array {
            if (str_contains($sql, 'FROM ME_OBJECTS')) return [['ACTIVE' => 1, 'ALLOW_UPDATE' => 1]];
            if (str_contains($sql, 'FROM ME_OBJECT_ACTIONS')) return [['ACTION_CODE' => $p['operation']]];
            if (str_contains($sql, 'ME_INV_MOVEMENT_SEQ.NEXTVAL')) return [['ID' => 301]];
            self::assertSame(7, $p['company_id'] ?? null, $sql);
            if (str_contains($sql, 'FROM ME_PUR_VENDOR')) return [['STATUS' => 'active']];
            if (str_contains($sql, 'FROM ME_INV_PRODUCTS')) return [['PRODUCT_ID' => 1, 'WAREHOUSE_ID' => 'W01']];
            if (str_contains($sql, 'FROM ME_INV_STOCK_BALANCE')) return [['ON_HAND' => 10]];
            if (str_contains($sql, 'FROM ME_INV_STOCK_MOVEMENT')) return [];
            if (str_contains($sql, 'ME_PUR_DOC_ENTRY')) {
                if (str_contains($sql, 'COUNT(*)')) return [['LINE_COUNT' => 1, 'UNIQUE_LINES' => 1, 'TOTAL' => '12.00']];
                return [['ID' => 201, 'LEGACY_ID' => null, 'LINENO' => 1, 'PRODUCT_ID' => 1,
                    'DESCRIPTION' => 'Product', 'QUANTITY' => '2', 'UNITCOST' => '6.00', 'LINEAMOUNT' => '12.00']];
            }
            if (str_contains($sql, 'FROM ME_PUR_DOC')) {
                $source = ($p['id'] ?? null) === 100;
                return [['RECORDTYPE' => $source ? ($type === 'invoice' ? 'receiver' : 'order') : $type,
                    'STATUS' => $source ? ($status === 'received' ? 'received' : ($type === 'invoice' ? 'received' : 'submitted')) : $status,
                    'VENDOR_ID' => 1, 'DOCNO' => ($type === 'invoice' ? 'INV-' : 'PO-') . '001',
                    'DOC_DATE' => '2026-11-26', 'PAYMENT_TERMS' => 'net_30', 'VENDOR_REF' => null,
                    'DELIVERY_ADDR' => null, 'SOURCE_DOC_ID' => $type === 'order' ? null : 100]];
            }
            throw new \LogicException('Unexpected purchasing SQL: ' . $sql);
        });
        $db->method('execute')->willReturnCallback(static function (string $sql, array $p) use (&$writes, $failStock): int {
            self::assertSame(7, $p['company_id']);
            $writes[] = [$sql, $p];
            if ($failStock && str_contains($sql, 'UPDATE ME_INV_STOCK_BALANCE')) throw new \RuntimeException('Injected stock failure');
            return 1;
        });
        return $db;
    }

    public function testOrderSubmissionCommitsStatusWithoutPostingStock(): void
    {
        $writes = []; $db = $this->database('order', $writes);
        $db->expects(self::once())->method('commit'); $db->expects(self::never())->method('rollback');
        $result = (new PurchasingDocumentModel($db))->update($this->actor(), 101, ['status' => 'submitted']);
        self::assertSame('submitted', $result['status']);
        self::assertSame('submitted', $writes[0][1]['status']);
        foreach ($writes as [$sql]) self::assertStringNotContainsString('ME_INV_', $sql);
    }

    public function testInvoiceSubmissionSetsOwnAmountDueWithoutPostingStock(): void
    {
        $writes = []; $db = $this->database('invoice', $writes);
        $db->expects(self::once())->method('commit'); $db->expects(self::never())->method('rollback');
        $result = (new PurchasingDocumentModel($db))->update($this->actor(), 101, ['status' => 'submitted']);
        self::assertSame('submitted', $result['status']);
        self::assertSame('12.00', $writes[array_key_last($writes)][1]['amount_due']);
        foreach ($writes as [$sql]) self::assertStringNotContainsString('ME_INV_', $sql);
    }

    public function testSubmittedDocumentsRejectEditsWithoutWrites(): void
    {
        $writes = []; $db = $this->database('order', $writes, 'submitted');
        $db->expects(self::never())->method('commit'); $db->expects(self::once())->method('rollback');
        try { (new PurchasingDocumentModel($db))->update($this->actor(), 101, ['notes' => 'Changed']); self::fail('Expected rejection'); }
        catch (AppError $e) { self::assertSame('CONFLICT', $e->errorCode); }
        self::assertSame([], $writes);
    }

    public function testAlreadyReceivedDocumentDoesNotPostStockTwice(): void
    {
        if (!PurchasingDocumentModel::receivingAvailable()) {
            self::markTestSkipped('Inventory StockReceiptService is not included in the purchasing-only update.');
        }
        $writes = []; $db = $this->database('receiver', $writes, 'received');
        $db->expects(self::once())->method('commit'); $db->expects(self::never())->method('rollback');
        $result = (new PurchasingDocumentModel($db))->receive($this->actor(), 101);
        self::assertSame('received', $result['status']); self::assertSame([], $writes);
    }

    public function testReceivingPostsStockAndBothDocumentStatesInOneTransaction(): void
    {
        if (!PurchasingDocumentModel::receivingAvailable()) {
            self::markTestSkipped('Inventory StockReceiptService is not included in the purchasing-only update.');
        }
        $writes = []; $db = $this->database('receiver', $writes);
        $db->expects(self::once())->method('commit'); $db->expects(self::never())->method('rollback');
        $result = (new PurchasingDocumentModel($db))->receive($this->actor(), 101);
        self::assertSame('received', $result['status']);
        $movements = array_values(array_filter($writes, static fn ($write) => str_contains($write[0], 'INSERT INTO ME_INV_STOCK_MOVEMENT')));
        self::assertCount(1, $movements);
        self::assertSame(2, $movements[0][1]['quantity']);
        self::assertSame('PUR_ENTRY_201', $movements[0][1]['source_id']);
        self::assertSame(12, $movements[0][1]['closing']);
        $last = $writes[array_key_last($writes)];
        self::assertStringContainsString("STATUS = 'received'", $last[0]);
        self::assertSame(100, $last[1]['order_id']); self::assertSame(101, $last[1]['receiver_id']);
    }

    public function testStockFailureRollsBackAndDoesNotMarkDocumentsReceived(): void
    {
        if (!PurchasingDocumentModel::receivingAvailable()) {
            self::markTestSkipped('Inventory StockReceiptService is not included in the purchasing-only update.');
        }
        $writes = []; $db = $this->database('receiver', $writes, failStock: true);
        $db->expects(self::never())->method('commit'); $db->expects(self::once())->method('rollback');
        try { (new PurchasingDocumentModel($db))->receive($this->actor(), 101); self::fail('Expected stock failure'); }
        catch (\RuntimeException $e) { self::assertSame('Injected stock failure', $e->getMessage()); }
        foreach ($writes as [$sql]) self::assertStringNotContainsString("STATUS = 'received'", $sql);
    }

}
