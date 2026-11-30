<?php

declare(strict_types=1);

namespace MiniErp\inventory;

use MiniErp\shared\AppError;
use MiniErp\shared\database\Connection;
use MiniErp\shared\database\TransactionContext;
use MiniErp\shared\security\Actor;
use MiniErp\shared\security\Authorization;

/** Read-only Trip-line lookup for Inventory screens, using the same Logistics read permission as the trip API. */
final class LogisticsTripLookup
{
    private const STATUS_LABELS = ['D' => 'DRAFT', 'S' => 'DISPATCHED', 'C' => 'DELIVERED', 'X' => 'CANCELLED'];

    public function __construct(private readonly Connection $connection) {}

    /**
     * Returns the saved line with its trip, sales line, product and stock. Missing values are shown as "—".
     *
     * @return array<string, array<string, string>>|null
     */
    public function getTripLine(Actor $actor, TransactionContext $tx, int $tripId, int $tripLineId): ?array
    {
        (new Authorization($this->connection))->requirePermission($actor, 'logistics.trips', 'read');
        $rows = $tx->query(
            "SELECT L.ID, L.TRIP_ID, L.SALES_LINE_ID, L.PRODUCT_ID, L.QUANTITY, L.TOTAL_WEIGHT, L.LINE_LOAD,
                    TO_CHAR(L.CREATED_AT, 'YYYY-MM-DD HH24:MI:SS') AS CREATED_AT,
                    TO_CHAR(L.UPDATED_AT, 'YYYY-MM-DD HH24:MI:SS') AS UPDATED_AT,
                    T.TRIP_CODE, T.STATUS, T.SALES_ORDER_ID, T.VEHICLE_ID, T.DRIVER_ID,
                    TO_CHAR(T.PLANNED_DEPARTURE_AT, 'YYYY-MM-DD HH24:MI:SS') AS PLANNED_DEPARTURE_AT,
                    T.CANCELLATION_REASON,
                    S.LINE_NUMBER, S.DESCRIPTION, S.QUANTITY AS SALE_QUANTITY, S.UNIT_PRICE,
                    P.PRODUCT_NAME, P.SKU, P.WAREHOUSE_ID, P.UNIT_LABEL, P.UNIT_WEIGHT_GRAMS,
                    B.ON_HAND, B.RESERVED,
                    TO_CHAR(B.WHEN_UPDATED, 'YYYY-MM-DD HH24:MI:SS') AS STOCK_UPDATED_AT
             FROM ME_LOG_TRIP_LINES L
             JOIN ME_LOG_TRIPS T ON T.COMPANY_ID = L.COMPANY_ID AND T.ID = L.TRIP_ID
             LEFT JOIN ME_OE_DOCUMENT_LINES S ON T.STATUS <> 'X'
               AND S.CNY# = T.COMPANY_ID AND S.DOCUMENT_RECORD# = T.SALES_ORDER_ID AND S.RECORD# = L.SALES_LINE_ID
             LEFT JOIN ME_INV_PRODUCTS P ON P.COMPANY_ID = S.CNY# AND P.PRODUCT_ID = S.PRODUCT_ID
             LEFT JOIN ME_INV_STOCK_BALANCE B ON B.COMPANY_ID = P.COMPANY_ID AND B.PRODUCT_ID = P.PRODUCT_ID
             WHERE L.COMPANY_ID = :company_id AND L.ID = :trip_line_id AND L.TRIP_ID = :trip_id",
            ['company_id' => $actor->companyId, 'trip_line_id' => $tripLineId, 'trip_id' => $tripId],
        );
        if ($rows === []) {
            return null;
        }
        $row = $rows[0];
        if (!isset(self::STATUS_LABELS[$row['STATUS']])) {
            throw new AppError('INVALID_STATE', 'Trip has an unknown persisted status.', 409);
        }
        $available = $row['ON_HAND'] === null || $row['RESERVED'] === null
            ? null : (int) $row['ON_HAND'] - (int) $row['RESERVED'];

        return [
            'line' => [
                'line_id' => self::text($row['ID']),
                'trip_id' => self::text($row['TRIP_ID']),
                'sales_line_id' => self::text($row['SALES_LINE_ID']),
                'product_id' => self::text($row['PRODUCT_ID']),
                'quantity' => self::text($row['QUANTITY']),
                'line_load' => self::text($row['LINE_LOAD']),
                'total_weight' => self::text($row['TOTAL_WEIGHT']),
                'created_at' => self::text($row['CREATED_AT']),
                'updated_at' => self::text($row['UPDATED_AT']),
            ],
            'trip' => [
                'trip_code' => self::text($row['TRIP_CODE']),
                'status' => self::STATUS_LABELS[$row['STATUS']],
                'sales_order_id' => self::text($row['SALES_ORDER_ID']),
                'vehicle_id' => self::text($row['VEHICLE_ID']),
                'driver_id' => self::text($row['DRIVER_ID']),
                'planned_departure_at' => self::text($row['PLANNED_DEPARTURE_AT']),
                'cancellation_reason' => self::text($row['CANCELLATION_REASON']),
            ],
            'sales_line' => [
                'line_id' => self::text($row['SALES_LINE_ID']),
                'order_id' => self::text($row['SALES_ORDER_ID']),
                'line_number' => self::text($row['LINE_NUMBER']),
                'description' => self::text($row['DESCRIPTION']),
                'quantity' => self::text($row['SALE_QUANTITY']),
                'unit_price' => self::text($row['UNIT_PRICE']),
            ],
            'product' => [
                'product_id' => self::text($row['PRODUCT_ID']),
                'name' => self::text($row['PRODUCT_NAME']),
                'sku' => self::text($row['SKU']),
                'warehouse' => self::text($row['WAREHOUSE_ID']),
                'unit_pack' => self::text($row['UNIT_LABEL']),
                'unit_weight_grams' => self::text($row['UNIT_WEIGHT_GRAMS']),
            ],
            'stock' => [
                'on_hand' => self::text($row['ON_HAND']),
                'reserved' => self::text($row['RESERVED']),
                'available' => self::text($available),
                'updated_at' => self::text($row['STOCK_UPDATED_AT']),
            ],
        ];
    }

    private static function text(mixed $value): string
    {
        return $value === null || $value === '' ? '—' : (string) $value;
    }
}
