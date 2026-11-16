# Sprint 4: Technician work orders

These endpoints use the existing Sanctum session and `/api` prefix. The user must be an active `technician`. An order is visible or editable only when its `organization_id` matches the user's organization and its `assigned_to` is the user's ID. An order assigned to someone else returns `404`.

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/api/my-work-orders?per_page=20` | Cursor-paginated list of the current technician's orders, newest first. `per_page` is 1–100. |
| GET | `/api/work-orders/{id}` | Details for a manager in the same organization or the assigned technician. Includes the issue description and asset identity. |
| PATCH | `/api/work-orders/{id}/status` | Start or complete an assigned order. |
| PATCH | `/api/work-orders/{id}/notes` | Record diagnosis or repair notes while work is in progress. |

The routes return the shared `WorkOrderResource` in Laravel's `data` envelope. The list uses the same resource, plus cursor pagination metadata. The manager's Work Order API and resource are owned by Fayez.

The agreed response shape for an in-progress order is illustrated below. The final relation fields will follow the shared resource once the Foundation PR is integrated:

```json
{
  "data": {
    "id": 201,
    "issue_id": 104,
    "issue": {"id": 104, "description": "The pump is leaking"},
    "asset": {"id": 55, "name": "Water pump"},
    "status": "in_progress",
    "diagnosis": "Worn pump seal",
    "repair_notes": null,
    "started_at": "2026-11-05T10:00:00Z",
    "completed_at": null
  }
}
```

## Workflow

1. The manager creates an `open` work order from an issue and assigns an active technician from the same organization.
2. The assigned technician starts it:

   ```http
   PATCH /api/work-orders/201/status
   Content-Type: application/json

   {"status":"in_progress"}
   ```

   The server sets `started_at` once. Starting an already started or completed order returns `409`.

3. While in progress, the same technician saves one or both notes:

   ```http
   PATCH /api/work-orders/201/notes
   Content-Type: application/json

   {"diagnosis":"Worn pump seal","repair_notes":"Replaced the seal and tested the pump"}
   ```

   Omitted fields retain their current values. A provided field may be `null` to clear it. An empty body or an invalid field type returns `422`. Notes on an `open` or `completed` order return `409`.

4. When both notes contain non-whitespace text, the technician completes the order:

   ```http
   PATCH /api/work-orders/201/status
   Content-Type: application/json

   {"status":"completed"}
   ```

   The server sets `completed_at` once. Missing notes return `422`; completing an `open` or already `completed` order returns `409`. The operation does not change the issue or asset status.

## Error responses

| HTTP | Meaning |
| --- | --- |
| 401 | No authenticated session. |
| 403 | User is inactive, or the role is not allowed for the requested operation. |
| 404 | Order does not exist, belongs to another organization, or is assigned to another technician. |
| 409 | Invalid state transition or notes changed outside `in_progress`. |
| 422 | Invalid payload or missing documentation for completion. |

The `work_orders` migration, `WorkOrder` model, and `WorkOrderResource` come from the manager Foundation work. Issue and asset fields are included only in the details response.
