<?php
declare(strict_types=1);

// Apply with purchasing writes stopped and a database backup available.
// Do not edit the checksummed migrations 001-008. Original keys are retained
// in LEGACY_* columns for reconciliation and immutable Inventory source IDs.
// Oracle DDL commits implicitly: use the documented DDL recovery procedure
// after any interrupted migration; do not blindly retry a RUNNING migration.
$statements = [
    <<<'SQL'
DECLARE
    unsupported NUMBER;
BEGIN
    SELECT COUNT(*) INTO unsupported
    FROM USER_CONSTRAINTS C
    JOIN USER_CONSTRAINTS P ON P.CONSTRAINT_NAME = C.R_CONSTRAINT_NAME
    WHERE C.CONSTRAINT_TYPE = 'R'
      AND P.CONSTRAINT_NAME IN ('ME_PUR_VENDOR_PK', 'ME_PUR_DOC_PK', 'ME_PUR_DOC_ENTRY_PK')
      AND C.CONSTRAINT_NAME NOT IN
        ('ME_PUR_DOC_VENDOR_FK', 'ME_PUR_DOC_ENTRY_DOC_FK', 'ME_PUR_DOC_SOURCE_FK');
    IF unsupported > 0 THEN
        RAISE_APPLICATION_ERROR(-20004, 'Other tables reference purchasing IDs. Migrate those foreign keys before migration 009.');
    END IF;
    SELECT COUNT(*) INTO unsupported FROM USER_TRIGGERS
    WHERE TABLE_NAME IN ('ME_PUR_VENDOR', 'ME_PUR_DOC', 'ME_PUR_DOC_ENTRY');
    IF unsupported > 0 THEN
        RAISE_APPLICATION_ERROR(-20004, 'Review existing purchasing table triggers before changing ID columns.');
    END IF;
    SELECT COUNT(*) INTO unsupported
    FROM USER_IND_COLUMNS
    WHERE (TABLE_NAME, COLUMN_NAME) IN (
        ('ME_PUR_VENDOR', 'ID'), ('ME_PUR_DOC', 'ID'), ('ME_PUR_DOC', 'VENDOR_ID'),
        ('ME_PUR_DOC', 'SOURCE_DOC_ID'), ('ME_PUR_DOC_ENTRY', 'ID'), ('ME_PUR_DOC_ENTRY', 'DOC_ID'))
      AND INDEX_NAME NOT IN ('ME_PUR_VENDOR_PK', 'ME_PUR_DOC_PK', 'ME_PUR_DOC_ENTRY_PK',
        'ME_PUR_DOC_VENDOR_IX', 'ME_PUR_DOC_ENTRY_DOC_IX', 'ME_PUR_DOC_SOURCE_UX');
    IF unsupported > 0 THEN
        RAISE_APPLICATION_ERROR(-20004, 'Review custom indexes on purchasing ID columns before migration 009.');
    END IF;
END;
SQL,
];
foreach (['VENDOR', 'DOC', 'ENTRY'] as $entity) {
    $statements[] = "CREATE SEQUENCE ME_PUR_{$entity}_SEQ START WITH 1 INCREMENT BY 1 MAXVALUE 999999999999999 NOCYCLE";
}
$statements = array_merge($statements, [
    'ALTER TABLE ME_PUR_VENDOR ADD (ID_NUM NUMBER(15))',
    'ALTER TABLE ME_PUR_DOC ADD (ID_NUM NUMBER(15), VENDOR_ID_NUM NUMBER(15), SOURCE_DOC_ID_NUM NUMBER(15))',
    'ALTER TABLE ME_PUR_DOC_ENTRY ADD (ID_NUM NUMBER(15), DOC_ID_NUM NUMBER(15))',
    'UPDATE ME_PUR_VENDOR SET ID_NUM = ME_PUR_VENDOR_SEQ.NEXTVAL',
    'UPDATE ME_PUR_DOC SET ID_NUM = ME_PUR_DOC_SEQ.NEXTVAL',
    'UPDATE ME_PUR_DOC_ENTRY SET ID_NUM = ME_PUR_ENTRY_SEQ.NEXTVAL',
    'UPDATE ME_PUR_DOC D SET VENDOR_ID_NUM =
        (SELECT V.ID_NUM FROM ME_PUR_VENDOR V WHERE V.CNYID = D.CNYID AND V.ID = D.VENDOR_ID)',
    'UPDATE ME_PUR_DOC D SET SOURCE_DOC_ID_NUM =
        (SELECT S.ID_NUM FROM ME_PUR_DOC S WHERE S.CNYID = D.CNYID AND S.ID = D.SOURCE_DOC_ID)
        WHERE SOURCE_DOC_ID IS NOT NULL',
    'UPDATE ME_PUR_DOC_ENTRY E SET DOC_ID_NUM =
        (SELECT D.ID_NUM FROM ME_PUR_DOC D WHERE D.CNYID = E.CNYID AND D.ID = E.DOC_ID)',
    <<<'SQL'
DECLARE
    missing NUMBER;
BEGIN
    SELECT COUNT(*) INTO missing FROM ME_PUR_DOC
    WHERE VENDOR_ID_NUM IS NULL OR (SOURCE_DOC_ID IS NOT NULL AND SOURCE_DOC_ID_NUM IS NULL);
    IF missing > 0 THEN
        RAISE_APPLICATION_ERROR(-20004, 'A document reference could not be mapped. Stop and recover migration 009.');
    END IF;
    SELECT COUNT(*) INTO missing FROM ME_PUR_DOC_ENTRY WHERE DOC_ID_NUM IS NULL;
    IF missing > 0 THEN
        RAISE_APPLICATION_ERROR(-20004, 'An entry document could not be mapped. Stop and recover migration 009.');
    END IF;
END;
SQL,
    'ALTER TABLE ME_PUR_DOC DROP CONSTRAINT ME_PUR_DOC_SOURCE_FK',
    'ALTER TABLE ME_PUR_DOC_ENTRY DROP CONSTRAINT ME_PUR_DOC_ENTRY_DOC_FK',
    'ALTER TABLE ME_PUR_DOC DROP CONSTRAINT ME_PUR_DOC_VENDOR_FK',
    'ALTER TABLE ME_PUR_DOC_ENTRY DROP PRIMARY KEY DROP INDEX',
    'ALTER TABLE ME_PUR_DOC DROP PRIMARY KEY DROP INDEX',
    'ALTER TABLE ME_PUR_VENDOR DROP PRIMARY KEY DROP INDEX',
    'DROP INDEX ME_PUR_DOC_VENDOR_IX',
    'DROP INDEX ME_PUR_DOC_ENTRY_DOC_IX',
    'DROP INDEX ME_PUR_DOC_SOURCE_UX',
]);
$columns = [
    'ME_PUR_VENDOR' => ['ID'],
    'ME_PUR_DOC' => ['ID', 'VENDOR_ID', 'SOURCE_DOC_ID'],
    'ME_PUR_DOC_ENTRY' => ['ID', 'DOC_ID'],
];
foreach ($columns as $table => $fields) {
    foreach ($fields as $field) {
        $statements[] = "ALTER TABLE {$table} RENAME COLUMN {$field} TO LEGACY_{$field}";
        $statements[] = "ALTER TABLE {$table} RENAME COLUMN {$field}_NUM TO {$field}";
        if ($field !== 'SOURCE_DOC_ID') {
            $statements[] = "ALTER TABLE {$table} MODIFY (LEGACY_{$field} NULL, {$field} NOT NULL)";
        }
    }
}
$statements = array_merge($statements, [
    'ALTER TABLE ME_PUR_VENDOR ADD CONSTRAINT ME_PUR_VENDOR_PK PRIMARY KEY (CNYID, ID)',
    'ALTER TABLE ME_PUR_DOC ADD CONSTRAINT ME_PUR_DOC_PK PRIMARY KEY (CNYID, ID)',
    'ALTER TABLE ME_PUR_DOC_ENTRY ADD CONSTRAINT ME_PUR_DOC_ENTRY_PK PRIMARY KEY (CNYID, ID)',
    'ALTER TABLE ME_PUR_DOC ADD CONSTRAINT ME_PUR_DOC_VENDOR_FK
        FOREIGN KEY (CNYID, VENDOR_ID) REFERENCES ME_PUR_VENDOR (CNYID, ID) ENABLE VALIDATE',
    'ALTER TABLE ME_PUR_DOC_ENTRY ADD CONSTRAINT ME_PUR_DOC_ENTRY_DOC_FK
        FOREIGN KEY (CNYID, DOC_ID) REFERENCES ME_PUR_DOC (CNYID, ID) ENABLE VALIDATE',
    'ALTER TABLE ME_PUR_DOC ADD CONSTRAINT ME_PUR_DOC_SOURCE_FK
        FOREIGN KEY (CNYID, SOURCE_DOC_ID) REFERENCES ME_PUR_DOC (CNYID, ID) ENABLE VALIDATE',
    'CREATE INDEX ME_PUR_DOC_VENDOR_IX ON ME_PUR_DOC (CNYID, VENDOR_ID)',
    'CREATE INDEX ME_PUR_DOC_ENTRY_DOC_IX ON ME_PUR_DOC_ENTRY (CNYID, DOC_ID)',
    'CREATE UNIQUE INDEX ME_PUR_DOC_SOURCE_UX ON ME_PUR_DOC
        (CASE WHEN SOURCE_DOC_ID IS NOT NULL THEN CNYID END, SOURCE_DOC_ID)',
]);
foreach (['VENDOR' => 'VENDOR', 'DOC' => 'DOC', 'DOC_ENTRY' => 'ENTRY'] as $table => $sequence) {
    $statements[] = "CREATE OR REPLACE TRIGGER ME_PUR_{$sequence}_ID_TRG
        BEFORE INSERT ON ME_PUR_{$table}
        FOR EACH ROW
        WHEN (NEW.ID IS NULL)
        BEGIN
            :NEW.ID := ME_PUR_{$sequence}_SEQ.NEXTVAL;
        END;";
}
return $statements;
