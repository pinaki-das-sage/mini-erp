<?php
declare(strict_types=1);

// Keep Order identities and lines available to Inventory/Logistics history after deletion.
return [
    "ALTER TABLE ME_OE_DOCUMENTS ADD (
        IS_DELETED CHAR(1) DEFAULT 'N' NOT NULL,
        DELETED_AT TIMESTAMP WITH TIME ZONE,
        CONSTRAINT ME_OE_DOC_DELETED_CK CHECK (
            (IS_DELETED = 'N' AND DELETED_AT IS NULL)
            OR (IS_DELETED = 'Y' AND DOCUMENT_TYPE = 'SALES_ORDER'
                AND STATUS = 'DRAFT' AND DELETED_AT IS NOT NULL)
        )
    )",
];
