# Sprint 5: Dashboard overview (Should)

This endpoint is prepared as a separate Sprint 5 Should feature. Merge it after the Issue History and Maintenance History Must features pass their combined workflow and Fayez confirms the work-order count definitions.

```http
GET /api/dashboard/overview
```

The route uses the existing Sanctum session, `auth:sanctum` and `active` middleware, and the `maintenance_manager` role. Every count is scoped to the authenticated user's organization. A client-supplied `organization_id` has no effect. Guests receive `401`; other or inactive roles receive `403`.

Response:

```json
{
  "data": {
    "total_assets": 12,
    "total_issues": 27,
    "active_work_orders": 5,
    "completed_work_orders": 8
  }
}
```

- `total_assets` matches the existing asset list scope, including its same-organization site check.
- `total_issues` counts all issues in the organization, regardless of status or work-order link.
- `active_work_orders` counts `open` and `in_progress` work orders.
- `completed_work_orders` counts orders whose status is `completed`, even if old data has a null `completed_at`.
- Each value is zero when the organization has no records.

The counts are calculated in SQL. The GET request does not change any asset, issue, or work order.

Postman: sign in as an active maintenance manager using the existing session setup, then send `GET {{base_url}}/api/dashboard/overview` with `Accept: application/json`.
