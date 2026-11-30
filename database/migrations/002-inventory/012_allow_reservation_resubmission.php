<?php
declare(strict_types=1);

// Keep released reservation history while enforcing one open/fulfilled commitment per Sales line.
// Create the replacement protection before dropping the original all-status unique constraint.
return [
    <<<'SQL'
    CREATE UNIQUE INDEX ME_INV_RES_CURRENT_LINE_UX ON ME_INV_RESERVATION (
        CASE WHEN RESERVATION_STATUS IN ('ACTIVE', 'DISPATCHED') THEN COMPANY_ID END,
        CASE WHEN RESERVATION_STATUS IN ('ACTIVE', 'DISPATCHED') THEN SALES_ORDER_ID END,
        CASE WHEN RESERVATION_STATUS IN ('ACTIVE', 'DISPATCHED') THEN SALES_LINE_ID END
    )
    SQL,
    'ALTER TABLE ME_INV_RESERVATION DROP CONSTRAINT ME_INV_RES_LINE_UK',
];
