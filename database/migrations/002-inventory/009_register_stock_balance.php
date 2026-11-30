<?php
declare(strict_types=1);

return [
    <<<'SQL'
    MERGE INTO ME_OBJECTS O
    USING (SELECT 'inventory.stock_balance' AS CODE FROM DUAL) S
    ON (O.CODE = S.CODE)
    WHEN NOT MATCHED THEN INSERT
        (CODE, NAME, MODULE_CODE, ALLOW_CREATE, ALLOW_READ, ALLOW_UPDATE, ALLOW_DELETE)
        VALUES (S.CODE, 'Stock balances', 'inventory', 0, 1, 0, 0)
    SQL,
];
