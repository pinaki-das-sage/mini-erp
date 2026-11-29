<?php
declare(strict_types=1);

// Existing business codes are retained. Counters initialize lazily from those
// codes while holding the company's row lock in the document/vendor transaction.
return [
    'CREATE TABLE ME_PUR_NUMBERING (
        CNYID NUMBER(10) NOT NULL,
        CODE_TYPE VARCHAR2(10) NOT NULL,
        LAST_NUMBER NUMBER(15) NOT NULL,
        CONSTRAINT ME_PUR_NUMBERING_PK PRIMARY KEY (CNYID, CODE_TYPE),
        CONSTRAINT ME_PUR_NUMBERING_COM_FK FOREIGN KEY (CNYID) REFERENCES ME_COMPANY (ID),
        CONSTRAINT ME_PUR_NUMBERING_TYPE_CK CHECK (CODE_TYPE IN (\'vendor\', \'order\', \'receiver\', \'invoice\')),
        CONSTRAINT ME_PUR_NUMBERING_NUM_CK CHECK (LAST_NUMBER >= 1)
    )',
];

