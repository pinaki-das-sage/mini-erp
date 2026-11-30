# Information needed to finish the Logistics runners

Missing case IDs: **74, 75, 76, 79, 80, 81, 84, 98, 112, 113, 114**. TC048/049
also need current-Trip and prior-history fixtures from this owner.

The provided repository exposes Sales-side methods:

```text
SalesFulfillment::lockOrderForEvent
SalesFulfillment::recordTripAssignment
SalesFulfillment::recordTripCancellation
SalesFulfillment::recordDelivery
```

The real `MiniErp\logistics\SalesOrderProvider` validates persisted
`ME_LOG_TRIPS`, `ME_LOG_TRIP_LINES`, `ME_LOG_DRIVERS` and company-scoped users.
It expects recorded actor/timestamp evidence, complete line mappings, one Trip
and shared status for the whole Order, and assigned-driver delivery authority.
Its event references use `logtrip_assignment_`, `logtrip_dispatch_`,
`logtrip_cancellation_`, or `logtrip_delivery_`.

The repository does not supply that module's API registration, schema migrations,
Trip lifecycle writers, or a supported reconciliation writer. Guessing those
table definitions or writing fake event facts would not test the real integration.

To implement the remaining runners, provide the source path/repository or approved
test API/schema documentation for:

1. Creating a valid Trip, driver and vehicle fixture and its complete Order-line
   mapping, including all required keys, defaults and foreign keys.
2. Assignment/cancellation/dispatch/delivery writers and persisted history/event
   identities. Dispatch must consume the real Inventory reservations atomically.
3. The authoritative missed-event/reconciliation writer and stale-event rules.
4. The shared parent/Trip/Inventory lock order and boundaries for coordinated
   assignment/return/delete and different-line concurrent events.
5. Agreed requirement differences: the inspected implementation uses whole-Order
   fulfillment; several workbook scenarios expect independent line assignments.

TC078 is included as a real Sales permission-guard test because denial occurs
before any Trip owner lookup. Its evidence explicitly does not claim to test
HTTP token authentication or a real Trip owner writer.
