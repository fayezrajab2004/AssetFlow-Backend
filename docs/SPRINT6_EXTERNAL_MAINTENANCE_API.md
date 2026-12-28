# Sprint 6 external maintenance and asset QR access

All routes use the existing `auth:sanctum` and `active` middleware. The server derives the organization from the signed-in user.

## External work orders

The maintenance manager creates an external order through the existing `POST /api/work-orders` route:

```json
{
  "issue_id": 123,
  "maintenance_type": "external",
  "external_provider_name": "Repair Company",
  "external_provider_contact": "0599000000",
  "external_reason": "Specialist repair",
  "external_service_cost": "125.50"
}
```

`external_provider_name` and `external_reason` are required for an external order. Contact and cost can be supplied later. Cost is a nonnegative amount with up to two decimal places. Existing requests without `maintenance_type` continue to create internal orders. External orders always have `assigned_to: null`.

The manager updates provider details and advances the state with `PATCH /api/work-orders/{workOrder}/external`. Valid states are `open → in_progress → completed`; each transition is a separate request. The manager can also send `diagnosis` and `repair_notes`. Completed orders cannot be edited. An external order cannot be assigned to a technician. The existing technician status and notes routes remain for assigned internal orders.

The existing `GET /api/work-orders/{workOrder}` and `GET /api/assets/{asset}/maintenance-history` responses now include `maintenance_type`, `external_provider_name`, `external_provider_contact`, `external_reason`, and `external_service_cost`. Internal and old orders have `maintenance_type: "internal"` and null external fields.

## QR access

The frontend may encode the normal asset-details URL in a QR code. `GET /api/assets/{asset}` requires an active, authenticated user. Managers and reporters can read asset details in their organization. A technician needs at least one assigned work order for the asset in their organization whose status is other than `completed`. Without a qualifying assignment, an asset in the same organization returns `403`. A foreign asset returns `404`, and the asset list is restricted to managers and reporters.

The technician response includes current asset details and `data.maintenance_history`, with up to five completed records ordered by `completed_at` descending, then work order ID descending. Records without a completion date follow dated records. Each entry contains `completed_at`, `maintenance_type`, `issue_summary`, and `repair_notes`. Missing values are `null`. Technician responses omit `serial_number`, provider details, and costs. The separate maintenance-history endpoint remains restricted to maintenance managers.
