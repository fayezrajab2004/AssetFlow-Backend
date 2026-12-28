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

The frontend may encode the normal asset-details URL in a QR code. The QR code carries only the URL; authentication remains required. `GET /api/assets/{asset}` is available to managers and reporters as before. A technician can open it only when they are assigned to a work order for that asset in their organization. Other assets in the same organization return `403`, and foreign assets return `404`; the technician's asset list remains unavailable. The response does not expose `serial_number` to technicians.
