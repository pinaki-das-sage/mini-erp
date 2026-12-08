<?php
declare(strict_types=1);

namespace MiniErp\Tests\unit\sales;

use MiniErp\shared\database\Connection;
use MiniErp\shared\database\MigrationRunner;
use PHPUnit\Framework\TestCase;

final class OrderSoftDeleteMigrationTest extends TestCase
{
    public function testOnlyPendingSoftDeletionMigrationRunsWithoutRecreatingTablesOrChangingForeignKeys(): void
    {
        $db = $this->createMock(Connection::class);
        $runner = new MigrationRunner($db);
        $directory = dirname(__DIR__, 3) . '/database/migrations/004-sales';
        $plan = $runner->plan($directory);
        $pending = '015_oe_order_soft_delete.php';
        $applied = [];
        foreach ($plan as $migration) {
            if ($migration['version'] !== $pending) {
                $applied[] = ['VERSION' => $migration['version'], 'CHECKSUM' => $migration['checksum'], 'STATUS' => 'APPLIED'];
            }
        }
        $db->method('query')->willReturnOnConsecutiveCalls([['TABLE_NAME' => 'ME_MIGRATIONS']], $applied);
        $db->expects(self::once())->method('executeSchema')->willReturnCallback(static function (string $sql): void {
            self::assertStringStartsWith('ALTER TABLE ME_OE_DOCUMENTS ADD', $sql);
            self::assertStringContainsString("IS_DELETED CHAR(1) DEFAULT 'N' NOT NULL", $sql);
            self::assertStringContainsString('DELETED_AT TIMESTAMP WITH TIME ZONE', $sql);
            self::assertStringContainsString("DOCUMENT_TYPE = 'SALES_ORDER'", $sql);
            self::assertStringContainsString("STATUS = 'DRAFT'", $sql);
            self::assertStringNotContainsString('DROP ', $sql);
            self::assertStringNotContainsString('ME_INV_', $sql);
        });
        $db->method('execute')->willReturn(1);
        self::assertSame([$pending], $runner->apply($directory));
    }
}
