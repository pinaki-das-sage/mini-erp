<?php
declare(strict_types=1);

return [
    'ALTER TABLE ME_INV_RESERVATION MODIFY (
        SALES_ORDER_ID NUMBER(15),
        SALES_LINE_ID NUMBER(15)
    )',
];