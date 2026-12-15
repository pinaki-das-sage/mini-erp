# Draft Order deletion and retained history

An eligible Draft Order is now soft-deleted. The Delete API and UI use their existing routes,
permissions, expected version, optional retry reference and success response. Deleted Orders return
404 for normal reads/actions and are omitted from lists before pagination. No restore endpoint or
deleted-record browser is introduced.

Deletion updates only the Order header: IS_DELETED=Y, DELETED_AT, VERSION and WHENMODIFIED. The Order
lines, Quote source link, Inventory reservations and any historical Logistics references remain.
The same Quote therefore cannot create a replacement Order, and its linked Create Order button stays
disabled. Quote edits/deletion remain subject to existing downstream-reference guards.

The Order must be Draft, have no current Trip assignment and no downstream documents. Through the Sales
Inventory adapter, Inventory verifies every reservation for the company and Order is RELEASED (or none
exists). ACTIVE, DISPATCHED or unknown statuses block deletion. Inventory lookup/permission failures
also prevent deletion. This guard is read-only; releaseReservation(), balances, history and foreign
keys are unchanged. Participating writers must hold the existing Sales parent/line locks.

All state, audit and replay writes share the existing transaction. Failure rolls them back together.
An exact successful deletion retry returns the original saved result after the Order is hidden;
a new request against that number returns 404. Numbers are never reused. Inventory can still read
historical reservations by their original IDs after deletion.

Invoice and Logistics operational Order lookups exclude deleted records. Historical Inventory reads
retain access to their original source identities; deletion does not cascade into other modules.

## Deployment

Apply the new migration database/migrations/004-sales/015_oe_order_soft_delete.php before serving the
updated application code. Do not edit previously applied migrations or remove Inventory foreign keys.
On this branch the console uses a positional component:

```sh
php bin/console.php migrate sales --confirm-schema=YOUR_SCHEMA
```

Existing documents default to IS_DELETED=N. The database constraint permits IS_DELETED=Y only on Draft
Sales Orders with a deletion timestamp, so neither Quotes nor Invoices are soft-deleted by this change.
Inventory read permission is required for Order deletion, including never-submitted Drafts.

Regression coverage includes Submit -> return to Draft -> Delete with retained released reservations,
foreign-key-like delete restrictions, hidden reads/lists, blocked reservations, replay, rollback,
retained Quote claims, and Invoice/Logistics rejection. Actual Oracle acceptance must also be run against
a disposable migrated schema before deployment; in-memory tests do not execute Oracle DDL.
