<?php
declare(strict_types=1);

return [
    // Replace the malformed trigger using a forward migration; preserve applied checksums.
    <<<'SQL'
    CREATE OR REPLACE TRIGGER ME_INV_RES_BU_TRG
    BEFORE INSERT OR UPDATE ON ME_INV_RESERVATION
    FOR EACH ROW
    BEGIN
        IF INSERTING AND :NEW.RESERVATION_ID IS NULL THEN
            :NEW.RESERVATION_ID := ME_INV_RESERVATION_SEQ.NEXTVAL;
        END IF;
        IF UPDATING THEN
            :NEW.WHEN_UPDATED := SYSTIMESTAMP;
        END IF;
    END;
    SQL,
    <<<'SQL'
    MERGE INTO ME_OBJECTS O
    USING (SELECT 'inventory.reservations' AS CODE FROM DUAL) S
    ON (O.CODE = S.CODE)
    WHEN NOT MATCHED THEN INSERT
        (CODE, NAME, MODULE_CODE, ALLOW_CREATE, ALLOW_READ, ALLOW_UPDATE, ALLOW_DELETE)
        VALUES (S.CODE, 'Reservations', 'inventory', 0, 1, 0, 0)
    SQL,
    <<<'SQL'
    MERGE INTO ME_OBJECT_ACTIONS A
    USING (SELECT 'inventory.reservations' AS OBJECT_CODE, 'reserve' AS ACTION_CODE FROM DUAL) S
    ON (A.OBJECT_CODE = S.OBJECT_CODE AND A.ACTION_CODE = S.ACTION_CODE)
    WHEN NOT MATCHED THEN INSERT (OBJECT_CODE, ACTION_CODE, NAME)
        VALUES (S.OBJECT_CODE, S.ACTION_CODE, 'Reserve stock')
    SQL,
];
