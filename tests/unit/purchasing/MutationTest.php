<?php
declare(strict_types=1);
namespace MiniErp\Tests\unit\purchasing;

use MiniErp\purchasing\Mutation;
use MiniErp\shared\ActionExecutor;
use MiniErp\shared\AppError;
use MiniErp\shared\database\Connection;
use MiniErp\shared\database\DatabaseError;
use MiniErp\shared\database\TransactionContext;
use MiniErp\shared\security\Actor;
use PHPUnit\Framework\TestCase;

final class MutationTest extends TestCase
{
    private function actor(): Actor { return new Actor('u', 'user', [], 7, true); }
    public function testMetadataRequiresBothFieldsAndStrictTypes(): void
    {
        self::assertSame([], Mutation::metadata([]));
        foreach ([['expected_version' => '2026-12-14T10:00:00.000001'], ['action_reference' => 'x'], ['expected_version' => '1', 'action_reference' => 'x'],
            ['expected_version' => 0, 'action_reference' => 'x'], ['expected_version' => '2026-12-14T10:00:00.000001', 'action_reference' => 'bad ref']] as $input) {
            try { Mutation::metadata($input); self::fail('Invalid metadata accepted'); }
            catch (AppError $error) { self::assertSame(400, $error->status); }
        }
    }
    public function testReplayReturnsOriginalResultWithoutVersionCheckOrMutation(): void
    {
        foreach (['purchasing.vendor', 'purchasing.document'] as $object) {
            $changes = ['status' => 'active', 'expected_version' => '2026-12-14T10:00:00.000001', 'action_reference' => 'retry-1'];
            $payload = ['object' => $object, 'id' => 1, 'changes' => $changes];
            $hash = hash('sha256', 'PURCHASING_UPDATE' . "\0" . ActionExecutor::fingerprint($payload));
            $db = $this->createMock(Connection::class);
            $db->method('query')->willReturnCallback(static function (string $sql) use ($hash): array {
                if (str_contains($sql, 'FROM ME_OBJECTS')) return [['ACTIVE' => 1, 'ALLOW_UPDATE' => 1]];
                if (str_contains($sql, 'FROM ME_ACTIONS')) return [['ACTOR_ID' => 'u', 'PAYLOAD_HASH' => $hash, 'RESULT_JSON' => '{"id":1,"current_version":"2026-12-14T10:00:00.000002"}']];
                self::fail('Replay must not query current business state');
            });
            $db->expects(self::once())->method('execute')->with(self::stringContains('INSERT INTO ME_ACTIONS'))->willThrowException(new DatabaseError(1));
            $db->expects(self::once())->method('commit');
            self::assertSame(['id' => 1, 'current_version' => '2026-12-14T10:00:00.000002'], Mutation::run($db, $this->actor(), $object, 1, $changes,
                static function (): never { self::fail('Replay duplicated mutation'); }));
        }
    }
    public function testChangedPayloadOrOtherRecordCannotReuseReference(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(static fn (string $sql): array => str_contains($sql, 'FROM ME_OBJECTS')
            ? [['ACTIVE' => 1, 'ALLOW_UPDATE' => 1]]
            : [['ACTOR_ID' => 'u', 'PAYLOAD_HASH' => 'different-record-or-payload', 'RESULT_JSON' => '{}']]);
        $db->method('execute')->willThrowException(new DatabaseError(1));
        $db->expects(self::once())->method('rollback');
        try {
            Mutation::run($db, $this->actor(), 'purchasing.vendor', 2,
                ['status' => 'active', 'expected_version' => '2026-12-14T10:00:00.000001', 'action_reference' => 'retry-1'], fn () => []);
            self::fail('Reference reused with changed input');
        } catch (AppError $error) {
            self::assertSame('DUPLICATE_ACTION_CONFLICT', $error->errorCode);
            self::assertSame(409, $error->status);
        }
    }
    public function testLostVersionGuardRollsBackBusinessAndActionWrites(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(static fn (string $sql): array => str_contains($sql, 'FROM ME_OBJECTS')
            ? [['ACTIVE' => 1, 'ALLOW_UPDATE' => 1]] : [['VERSION' => '2026-12-14T10:00:00.000001']]);
        $db->method('execute')->willReturnCallback(static fn (string $sql): int => str_contains($sql, 'SET WHENMODIFIED') ? 0 : 1);
        $db->expects(self::once())->method('rollback');
        $db->expects(self::never())->method('commit');
        try {
            Mutation::run($db, $this->actor(), 'purchasing.vendor', 2,
                ['status' => 'active', 'expected_version' => '2026-12-14T10:00:00.000001', 'action_reference' => 'retry-1'],
                fn (TransactionContext $tx) => ['id' => 2]);
            self::fail('Zero affected rows accepted');
        } catch (AppError $error) { self::assertSame('STALE_VERSION', $error->errorCode); }
    }
    public function testUnauthorizedReplayNeverClaimsAction(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);
        $db->expects(self::never())->method('begin');
        $this->expectException(AppError::class);
        Mutation::run($db, $this->actor(), 'purchasing.document', 1,
            ['status' => 'submitted', 'expected_version' => '2026-12-14T10:00:00.000001', 'action_reference' => 'retry-1'], fn () => []);
    }
    public function testNewProtectedMutationUsesOneTransactionForBusinessVersionActionAndAudit(): void
    {
        $db = $this->createMock(Connection::class);
        $writes = [];
        $versionReads = 0;
        $db->method('query')->willReturnCallback(static function (string $sql, array $params) use (&$versionReads): array {
            if (str_contains($sql, 'FROM ME_OBJECTS')) return [['ACTIVE' => 1, 'ALLOW_UPDATE' => 1]];
            self::assertSame(['company_id' => 7, 'id' => 2], $params);
            return [['VERSION' => ++$versionReads === 1 ? '2026-12-14T10:00:00.000001' : '2026-12-14T10:00:00.000002']];
        });
        $db->method('execute')->willReturnCallback(static function (string $sql, array $params) use (&$writes): int {
            $writes[] = $sql;
            self::assertSame(7, $params['company_id']);
            return 1;
        });
        $db->expects(self::once())->method('begin');
        $db->expects(self::once())->method('commit');
        $result = Mutation::run($db, $this->actor(), 'purchasing.vendor', 2,
            ['status' => 'active', 'expected_version' => '2026-12-14T10:00:00.000001', 'action_reference' => 'retry-1'],
            static function (TransactionContext $tx): array {
                $tx->execute('UPDATE ME_PUR_VENDOR SET STATUS = :status WHERE CNYID = :company_id AND ID = :id', ['company_id' => 7, 'id' => 2, 'status' => 'active']);
                return ['id' => 2];
            });
        self::assertSame('2026-12-14T10:00:00.000002', $result['current_version']);
        self::assertCount(5, $writes);
        self::assertStringContainsString('ME_AUDIT', $writes[4]);
    }
}
