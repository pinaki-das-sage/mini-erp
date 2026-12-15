<?php
declare(strict_types=1);

namespace MiniErp\purchasing;

use MiniErp\shared\AppError;
use MiniErp\shared\database\TransactionContext;
use MiniErp\shared\security\Actor;

/** Allocate business codes within the caller's transaction; never commit here. */
final class Numbering
{
    public static function next(TransactionContext $tx, Actor $actor, string $type): string
    {
        [$prefix, $table, $column] = match ($type) {
            'vendor' => ['V-', 'ME_PUR_VENDOR', 'VENDOR_ID'],
            'order' => ['PO-', 'ME_PUR_DOC', 'ORDER_ID'],
            'receiver' => ['RCV-', 'ME_PUR_DOC', 'RECEIVER_ID'],
            'invoice' => ['INV-', 'ME_PUR_DOC', 'INVOICE_ID'],
            default => throw new \LogicException('Unsupported purchasing code type.'),
        };
        // A company row always exists, including before its first counter.
        // This serializes both counter initialization and concurrent creates.
        if ($tx->query('SELECT ID FROM ME_COMPANY WHERE ID = :company_id FOR UPDATE',
            ['company_id' => $actor->companyId]) === []) {
            throw new AppError('NOT_FOUND', 'Company not found.', 404);
        }
        $keys = ['company_id' => $actor->companyId, 'code_type' => $type];
        $counter = $tx->query(
            'SELECT LAST_NUMBER FROM ME_PUR_NUMBERING WHERE CNYID = :company_id AND CODE_TYPE = :code_type',
            $keys,
        );
        // Also consider existing/manual codes so deployments never restart at 001
        // or collide with codes created before automatic numbering was enabled.
        $codes = "SELECT {$column} AS CODE FROM {$table} WHERE CNYID = :company_id";
        if ($type !== 'vendor') {
            $codes .= ' UNION ALL SELECT DOCNO AS CODE FROM ME_PUR_DOC WHERE CNYID = :doc_company_id';
        }
        $bindings = ['company_id' => $actor->companyId, 'pattern' => '^' . $prefix . '[0-9]{1,15}$'];
        if ($type !== 'vendor') {
            $bindings['doc_company_id'] = $actor->companyId;
        }
        $start = strlen($prefix) + 1;
        $existing = $tx->query(
            "SELECT MAX(CASE WHEN REGEXP_LIKE(UPPER(CODE), :pattern)
                THEN TO_NUMBER(SUBSTR(CODE, {$start})) END) AS LAST_NUMBER FROM ({$codes})",
            $bindings,
        );
        $last = max((int) ($counter[0]['LAST_NUMBER'] ?? 0), (int) ($existing[0]['LAST_NUMBER'] ?? 0));
        if ($last >= 999999999999999) {
            throw new AppError('CONFLICT', 'Automatic numbering is exhausted for ' . $type . '.', 409);
        }
        $number = $last + 1;
        if ($counter === []) {
            $tx->execute('INSERT INTO ME_PUR_NUMBERING (CNYID, CODE_TYPE, LAST_NUMBER)
                VALUES (:company_id, :code_type, :last_number)', $keys + ['last_number' => $number]);
        } else {
            $tx->execute('UPDATE ME_PUR_NUMBERING SET LAST_NUMBER = :last_number
                WHERE CNYID = :company_id AND CODE_TYPE = :code_type', $keys + ['last_number' => $number]);
        }
        return $prefix . str_pad((string) $number, 3, '0', STR_PAD_LEFT);
    }
}
