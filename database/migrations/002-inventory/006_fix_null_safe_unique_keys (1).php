<?php
declare(strict_types=1);

// Oracle treats a composite unique key as a duplicate when some columns are NULL and the
// non-NULL columns match (only an all-NULL key is exempt). So these two constraints allowed just
// ONE row per company with no reservation / no trip. Replace them with unique indexes that only
// look at rows where the reservation / trip is actually set.
//
// Do not edit the applied 003 / 004 files; this file corrects them going forward.
return [
    'ALTER TABLE ME_INV_STOCK_MOVEMENT DROP CONSTRAINT ME_INV_MOV_RES_UK',
    'ALTER TABLE ME_INV_RESERVATION DROP CONSTRAINT ME_INV_RES_TRIP_UK',
    <<<'SQL'
    CREATE UNIQUE INDEX ME_INV_MOV_RES_UX ON ME_INV_STOCK_MOVEMENT
        (CASE WHEN RESERVATION_ID IS NOT NULL THEN COMPANY_ID END, RESERVATION_ID)
    SQL,
    <<<'SQL'
    CREATE UNIQUE INDEX ME_INV_RES_TRIP_UX ON ME_INV_RESERVATION
        (CASE WHEN TRIP_ID IS NOT NULL THEN COMPANY_ID END, TRIP_ID, TRIP_LINE_ID)
    SQL,
];
