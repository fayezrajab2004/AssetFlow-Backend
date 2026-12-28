# Sprint 6 work order parts consumption

`POST /api/work-orders/{workOrder}/parts-consumption` is available only to the active technician assigned to an internal work order in progress. The request body confirms one part use:

```json
{
  "spare_part_id": 12,
  "quantity": 3,
  "idempotency_key": "wo-123-filter-use-1"
}
```

The server determines the source site from the issue's asset inside the work-order transaction. It calls `InventoryService::deductForWorkOrder()` with the locked order and writes one `work_order_parts` row linked uniquely to the resulting stock movement. The stock deduction and part record commit or roll back together. Each new confirmation needs a new key, even when using the same part again. Replaying the same key and payload returns the original row with HTTP 200 and `replayed: true`, including after the work order is completed or the asset changes sites. A new confirmation returns HTTP 201 and `replayed: false`. Reusing a key with changed input returns 409. Insufficient stock returns 422 without recording a part.

The response `data` contains the part ID, spare part ID and name, source site ID, stock movement and operation IDs, quantity, `unit_cost_snapshot`, `line_cost`, and timestamp. The unit cost is captured from the spare part's reference price at confirmation. A missing reference price is kept as `null` and does not block repair.

Work order details and completed asset maintenance history expose `parts` and `total_cost`. The total is the sum of each part's quantity multiplied by its saved unit price, plus `external_service_cost` for external work. It is a two-decimal string. If a required price is unknown, the total is `null`; it is not presented as zero. Old internal orders with no part records have `parts: []` and `total_cost: "0.00"`.
