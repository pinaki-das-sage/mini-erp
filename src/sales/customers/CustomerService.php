<?php
declare(strict_types=1);

namespace MiniErp\sales\customers;

use MiniErp\sales\SalesPermissions;
use MiniErp\sales\Validation;

use MiniErp\shared\Api;
use MiniErp\shared\AppError;
use MiniErp\shared\database\Connection;
use MiniErp\shared\database\DatabaseError;
use MiniErp\shared\database\TransactionContext;
use MiniErp\shared\database\TransactionManager;
use MiniErp\shared\security\Actor;
use MiniErp\shared\security\Authorization;

final readonly class CustomerService
{
    private const TEXT = [
        'customer_name' => ['Customer Name', 100, true],
        'contact_name' => ['Contact Name', 100, false],
        'email_address' => ['Email Address', 254, true],
        'phone_number' => ['Phone Number', 10, true],
        'billing_address_line_1' => ['Billing Address Line 1', 150, true],
        'billing_address_line_2' => ['Billing Address Line 2', 150, false],
        'city' => ['City', 80, true],
        'state_province' => ['State / Province', 80, false],
        'postal_code' => ['Postal Code', 20, false],
        'country' => ['Country', 80, true],
        'notes' => ['Notes', 500, false],
    ];

    public function __construct(private Connection $connection) {}

    public function create(Actor $actor, array $input): array
    {
        $this->authorize($actor, 'create');
        $this->fields($input, true);
        $reference = $this->actionReference($input);
        return $this->actions()->run($actor, $reference, 'OE_CUSTOMER_CREATE', $input, function (TransactionContext $tx) use ($actor, $input): array {
            $values = $this->values($input, true);
            $this->uniqueContact($tx, $actor, $values);
            try {
                $number = $tx->query("SELECT TO_CHAR(ME_OE_CUST_CODE_SEQ.NEXTVAL, 'FM999999999999999') AS CODE_NUMBER FROM DUAL")[0]['CODE_NUMBER'] ?? null;
            } catch (DatabaseError $error) {
                if (in_array($error->oracleCode, [2289, 8004], true)) {
                    throw new AppError('NUMBERING_UNAVAILABLE', 'Customer Code could not be generated.', 503);
                }
                throw $error;
            }
            if (!is_string($number) || !preg_match('/\A[1-9][0-9]{0,14}\z/D', $number)) {
                throw new AppError('NUMBERING_UNAVAILABLE', 'Customer Code could not be generated.', 503);
            }
            $code = 'CUST-' . str_pad($number, 3, '0', STR_PAD_LEFT);
            $values = ['customer_code' => $code, ...$values];
            $columns = implode(', ', array_map('strtoupper', array_keys($values)));
            $binds = ':' . implode(', :', array_keys($values));
            try {
                $tx->execute("INSERT INTO ME_OE_CUSTOMERS (CNY#, $columns) VALUES (:company_id, $binds)", ['company_id' => $actor->companyId, ...$values]);
            } catch (DatabaseError $error) {
                if ($error->oracleCode === 1) {
                    throw new AppError('DUPLICATE_CUSTOMER', 'Generated Customer Code already exists. Contact the lab maintainer.', 409);
                }
                throw $error;
            }
            $rows = $tx->query('SELECT * FROM ME_OE_CUSTOMERS WHERE CNY# = :company_id AND CUSTOMER_CODE = :customer_code',
                ['company_id' => $actor->companyId, 'customer_code' => $code]);
            return $this->present($this->found($rows));
        });
    }

    public function get(Actor $actor, string $id): array
    {
        $this->authorize($actor, 'read');
        $rows = $this->connection->query('SELECT * FROM ME_OE_CUSTOMERS WHERE CNY# = :company_id AND RECORD# = :id',
            ['company_id' => $actor->companyId, 'id' => $this->id($id)]);
        return $this->present($this->found($rows));
    }

    public function list(Actor $actor, array $query = []): array
    {
        $this->authorize($actor, 'read');
        $page = Api::pagination($query, ['search', 'is_active']);
        $where = 'CNY# = :company_id';
        $binds = ['company_id' => $actor->companyId, 'offset_rows' => $page['offset'], 'limit_rows' => $page['page_size']];
        if (isset($page['filters']['is_active'])) {
            $this->active($page['filters']['is_active']);
            $where .= ' AND IS_ACTIVE = :is_active';
            $binds['is_active'] = $page['filters']['is_active'];
        }
        if (isset($page['filters']['search'])) {
            $q = Validation::text($page['filters']['search'], 'Search', 100, false);
            $where .= " AND (UPPER(CUSTOMER_CODE) LIKE UPPER(:search_code) ESCAPE '!' OR UPPER(CUSTOMER_NAME) LIKE UPPER(:search_name) ESCAPE '!')";
            $pattern = '%' . strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $binds['search_code'] = $pattern;
            $binds['search_name'] = $pattern;
        }
        $rows = $this->connection->query("SELECT * FROM ME_OE_CUSTOMERS WHERE $where ORDER BY CUSTOMER_CODE, RECORD# OFFSET :offset_rows ROWS FETCH NEXT :limit_rows ROWS ONLY", $binds);
        return ['items' => array_map(fn (array $row): array => $this->present($row), $rows), 'page' => $page['page'], 'page_size' => $page['page_size']];
    }

    public function update(Actor $actor, string $id, array $input): array
    {
        $this->authorize($actor, 'edit');
        $this->fields($input, false);
        $id = $this->id($id);
        $reference = $this->actionReference($input);
        return $this->actions()->run($actor, $reference, 'OE_CUSTOMER_UPDATE', ['id' => $id, 'input' => $input], function (TransactionContext $tx) use ($actor, $id, $input): array {
            $binds = ['company_id' => $actor->companyId, 'id' => $id];
            $saved = $this->found($tx->query('SELECT * FROM ME_OE_CUSTOMERS WHERE CNY# = :company_id AND RECORD# = :id FOR UPDATE', $binds));
            $values = $this->values($input, false);
            if ($values === []) {
                throw new AppError('VALIDATION_ERROR', 'Supply at least one editable Customer field.');
            }
            // Partial updates retain contacts, but the resulting Customer must have both.
            $contact = $this->values([
                'email_address' => $values['email_address'] ?? $saved['EMAIL_ADDRESS'] ?? '',
                'phone_number' => $values['phone_number'] ?? $saved['PHONE_NUMBER'] ?? '',
            ], false);
            $this->uniqueContact($tx, $actor, $contact, $id);
            $assignments = implode(', ', array_map(static fn (string $key): string => strtoupper($key) . ' = :' . $key, array_keys($values)));
            $changed = $tx->execute("UPDATE ME_OE_CUSTOMERS SET $assignments, WHENMODIFIED = CURRENT_TIMESTAMP WHERE CNY# = :company_id AND RECORD# = :id",
                [...$binds, ...$values]);
            if ($changed !== 1) {
                throw new AppError('NOT_FOUND', 'Customer not found.', 404);
            }
            return $this->present($this->found($tx->query(
                'SELECT * FROM ME_OE_CUSTOMERS WHERE CNY# = :company_id AND RECORD# = :id', $binds,
            )));
        });
    }

    private function actionReference(array $input): string
    {
        return array_key_exists('action_reference', $input)
            ? Api::string($input, 'action_reference')
            : bin2hex(random_bytes(16));
    }

    private function fields(array $input, bool $create): void
    {
        if (array_key_exists('amount_customer_owes_us', $input)) {
            throw new AppError('VALIDATION_ERROR', 'Amount Customer Owes Us is calculated and cannot be edited.');
        }
        if (array_key_exists('customer_code', $input)) {
            throw new AppError('VALIDATION_ERROR', $create
                ? 'Customer Code is generated by the system and cannot be supplied.'
                : 'Customer Code cannot be changed after creation.');
        }
        Validation::allowedFields($input, [...array_keys(self::TEXT), 'is_active', 'payment_terms', 'action_reference']);
    }

    private function values(array $input, bool $create): array
    {
        $values = [];
        foreach (self::TEXT as $key => [$label, $limit, $required]) {
            if ($create || array_key_exists($key, $input)) {
                if (array_key_exists($key, $input) && $input[$key] === null) {
                    throw new AppError('VALIDATION_ERROR', $label . ' must be text.');
                }
                // Check the supplied phone before text trimming can hide formatting characters.
                if ($key === 'phone_number' && is_string($input[$key] ?? null)
                    && $input[$key] !== '' && !preg_match('/\A[0-9]{10}\z/D', $input[$key])) {
                    throw new AppError('VALIDATION_ERROR', 'Phone Number must contain exactly 10 digits (0-9).');
                }
                $values[$key] = Validation::text($input[$key] ?? ($required ? '' : null), $label, $limit, $required);
            }
        }
        if (($values['email_address'] ?? '') !== '' && !filter_var($values['email_address'], FILTER_VALIDATE_EMAIL)) {
            throw new AppError('VALIDATION_ERROR', 'Enter a valid Email Address.');
        }
        if (isset($values['customer_name'])
            && (!preg_match('/\A[\p{L}\p{M} \x{2019}\x{0027}-]+\z/uD', $values['customer_name'])
                || !preg_match('/\p{L}/u', $values['customer_name']))) {
            throw new AppError('VALIDATION_ERROR', 'Customer Name may contain only letters, spaces, hyphens and apostrophes.');
        }
        if (($values['contact_name'] ?? '') !== ''
            && (!preg_match('/\A[\p{L}\p{M} \x{2019}\x{0027}-]+\z/uD', $values['contact_name'])
                || !preg_match('/\p{L}/u', $values['contact_name']))) {
            throw new AppError('VALIDATION_ERROR', 'Contact Name may contain only letters, spaces, hyphens and apostrophes.');
        }
        if ($create || array_key_exists('is_active', $input)) {
            $values['is_active'] = $this->active(array_key_exists('is_active', $input) ? $input['is_active'] : 'T');
        }
        if ($create || array_key_exists('payment_terms', $input)) {
            $terms = array_key_exists('payment_terms', $input) ? $input['payment_terms'] : 'NET_30';
            if (!in_array($terms, ['DUE_ON_RECEIPT', 'NET_15', 'NET_30'], true)) {
                throw new AppError('VALIDATION_ERROR', 'Select valid Payment Terms.');
            }
            $values['payment_terms'] = $terms;
        }
        return $values;
    }

    /** Both contacts must match the same Customer; a shared phone or email alone is allowed. */
    private function uniqueContact(TransactionContext $tx, Actor $actor, array $values, ?int $excludeId = null): void
    {
        $where = 'CNY# = :company_id
            AND LOWER(TRIM(EMAIL_ADDRESS)) = :contact_email
            AND REGEXP_REPLACE(PHONE_NUMBER, \'[^0-9]\', \'\') = :contact_phone';
        $binds = ['company_id' => $actor->companyId,
            'contact_email' => strtolower(trim($values['email_address'])),
            'contact_phone' => preg_replace('/[^0-9]/', '', $values['phone_number'])];
        if ($excludeId !== null) {
            $where .= ' AND RECORD# <> :exclude_id';
            $binds['exclude_id'] = $excludeId;
        }
        if ($tx->query('SELECT RECORD# FROM ME_OE_CUSTOMERS WHERE ' . $where . ' FETCH FIRST 1 ROWS ONLY', $binds) !== []) {
            throw new AppError('DUPLICATE_CUSTOMER', 'A customer with this email address and phone number already exists.', 409);
        }
    }

    private function active(mixed $value): string
    {
        if (!in_array($value, ['T', 'F'], true)) {
            throw new AppError('VALIDATION_ERROR', 'Select a valid Is Active value (T or F).');
        }
        return $value;
    }

    private function id(string $id): int
    {
        if (!preg_match('/\A[1-9][0-9]{0,14}\z/D', $id)) {
            throw new AppError('NOT_FOUND', 'Customer not found.', 404);
        }
        return (int) $id;
    }

    private function found(array $rows): array
    {
        if ($rows === []) {
            throw new AppError('NOT_FOUND', 'Customer not found.', 404);
        }
        return $rows[0];
    }

    private function present(array $row): array
    {
        $result = ['id' => (int) $row['RECORD#'], 'customer_code' => $row['CUSTOMER_CODE'], 'is_active' => $row['IS_ACTIVE'],
            'payment_terms' => $row['PAYMENT_TERMS']];
        foreach (self::TEXT as $key => $_) {
            $result[$key] = $row[strtoupper($key)] ?? '';
        }
        $balance = $row['AMOUNT_CUSTOMER_OWES_US'] ?? null;
        if (!is_string($balance) || !preg_match('/\A(?:[0-9]{1,16}(?:\.[0-9]{1,2})?|\.[0-9]{1,2})\z/D', $balance)) {
            throw new AppError('BALANCE_UNAVAILABLE', 'Customer balance is unavailable.', 503);
        }
        [$whole, $fraction] = array_pad(explode('.', $balance, 2), 2, '');
        $balance = (ltrim($whole, '0') ?: '0') . '.' . str_pad($fraction, 2, '0');
        return [...$result, 'amount_customer_owes_us' => $balance];
    }

    private function authorize(Actor $actor, string $action): void
    {
        (new SalesPermissions(new Authorization($this->connection)))->requireCustomer($actor, $action);
    }

    private function actions(): CustomerActions
    {
        return new CustomerActions(new TransactionManager($this->connection), new SalesPermissions(new Authorization($this->connection)));
    }
}
