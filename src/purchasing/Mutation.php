<?php
declare(strict_types=1);

namespace MiniErp\purchasing;

use MiniErp\shared\ActionExecutor;
use MiniErp\shared\AppError;
use MiniErp\shared\database\Connection;
use MiniErp\shared\database\TransactionContext;
use MiniErp\shared\database\TransactionManager;
use MiniErp\shared\security\Actor;
use MiniErp\shared\security\Authorization;

/** Versions use existing audit timestamps; no schema changes. HTTP update clients must send both metadata fields. */
final class Mutation
{
    public const VERSION_SQL = "TO_CHAR(COALESCE(WHENMODIFIED, WHENCREATED, TIMESTAMP '1970-01-01 00:00:00'), 'YYYY-MM-DD\"T\"HH24:MI:SS.FF6')";

    public static function metadata(array $input, bool $required = false): array
    {
        if (!$required && !array_key_exists('expected_version', $input) && !array_key_exists('action_reference', $input)) {
            return [];
        }
        if (!is_string($input['expected_version'] ?? null)
            || !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}\.[0-9]{6}\z/', $input['expected_version'])
            || !is_string($input['action_reference'] ?? null)
            || !preg_match('/\A[a-zA-Z0-9_-]{1,100}\z/', $input['action_reference'])) {
            throw new AppError('VALIDATION_ERROR', 'Supply the current_version token from GET as expected_version and a 1-100 character action_reference (letters, digits, underscore or hyphen) together.');
        }
        return array_intersect_key($input, array_flip(['expected_version', 'action_reference']));
    }

    public static function check(array $row, array $changes): void
    {
        if (isset($changes['expected_version']) && (string) $row['VERSION'] !== $changes['expected_version']) {
            throw new AppError('STALE_VERSION', 'This record has changed. Refresh before saving again.', 409);
        }
    }

    /** The operation holds the header lock and checks its version before changing business data. */
    public static function run(Connection $connection, Actor $actor, string $object, int $id, array $changes, callable $operation): array
    {
        self::metadata($changes);
        $auth = new Authorization($connection);
        $auth->requirePermission($actor, $object, 'update');
        if ($object === 'purchasing.document' && ($changes['status'] ?? '') === 'submitted') {
            $auth->requirePermission($actor, $object, 'submit');
        }
        if ($object === 'purchasing.document' && ($changes['status'] ?? '') === 'received') {
            $auth->requirePermission($actor, 'inventory.stock', 'receive');
        }
        $table = match ($object) {
            'purchasing.vendor' => 'ME_PUR_VENDOR',
            'purchasing.document' => 'ME_PUR_DOC',
            default => throw new \LogicException('Unsupported purchasing mutation.'),
        };
        $work = static function (TransactionContext $tx) use ($operation, $table, $actor, $id, $changes): array {
            $result = $operation($tx);
            $rows = $tx->query('SELECT ' . self::VERSION_SQL . ' AS VERSION FROM ' . $table . ' WHERE CNYID = :company_id AND ID = :id FOR UPDATE',
                ['company_id' => $actor->companyId, 'id' => $id]);
            if ($rows === []) {
                throw new AppError('NOT_FOUND', 'Record not found.', 404);
            }
            self::check($rows[0], $changes);
            $version = (string) $rows[0]['VERSION'];
            $affected = $tx->execute('UPDATE ' . $table . " SET WHENMODIFIED = GREATEST(CAST(SYSTIMESTAMP AS TIMESTAMP),
                    TO_TIMESTAMP(:version, 'YYYY-MM-DD\"T\"HH24:MI:SS.FF6') + INTERVAL '0.000001' SECOND)
                 WHERE CNYID = :company_id AND ID = :id AND " . self::VERSION_SQL . ' = :version',
                ['company_id' => $actor->companyId, 'id' => $id, 'version' => $version]);
            if ($affected !== 1) {
                throw new AppError('STALE_VERSION', 'This record has changed. Refresh before saving again.', 409);
            }
            $current = $tx->query('SELECT ' . self::VERSION_SQL . ' AS VERSION FROM ' . $table
                . ' WHERE CNYID = :company_id AND ID = :id', ['company_id' => $actor->companyId, 'id' => $id]);
            return $result + ['current_version' => (string) $current[0]['VERSION']];
        };
        $transactions = new TransactionManager($connection);
        if (isset($changes['action_reference'])) {
            return (new ActionExecutor($transactions))->run($actor, $changes['action_reference'],
                ['object' => $object, 'id' => $id, 'changes' => $changes], $work, 'PURCHASING_UPDATE');
        }
        return $transactions->run($work);
    }
}
