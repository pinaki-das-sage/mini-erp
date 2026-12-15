<?php
declare(strict_types=1);

// The Products screen has a Delete action. Migration 005 registered inventory.products without
// delete, so enable it. ProductService::delete still refuses any product with stock, reservations
// or movement history. Grants are not created here; an administrator assigns them in Settings.
return [
    "UPDATE ME_OBJECTS SET ALLOW_DELETE = 1 WHERE CODE = 'inventory.products'",
];
