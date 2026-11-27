# Sprint 5: Asset issue history

## Verified contract

The existing `GET /api/issues` endpoint lists an organization's issues without an `asset_id` filter. Filtering that cursor-paginated response in React could omit older issues for an asset. Asset issue history therefore has its own read-only endpoint:

```http
GET /api/assets/{asset}/issues?per_page=20
```

It uses the existing Sanctum session, `auth:sanctum` and `active` middleware, and the `maintenance_manager` role. The asset and every returned issue must belong to the authenticated user's organization. A missing or foreign asset returns `404`; other active roles receive `403`; unauthenticated requests receive `401`.

Results include every issue for the asset, whether or not a work order exists. They are ordered by `created_at` descending, then `id` descending. The response uses Laravel's existing `data`, `links`, and `meta` cursor-pagination envelope. `per_page` defaults to 20 and accepts integers from 1 through 100. Follow `links.next` to request the next page. Invalid pagination types or bounds return `422`.

Each `data` item has the existing issue ID, full `description`, current `status` value, and ISO 8601 `created_at`. The frontend can use the ID with the existing `GET /api/issues/{issue}` details endpoint and shorten the description for display. The history endpoint does not calculate Impact or Priority, change issue state, or write to the database.

Example item:

```json
{
  "id": 104,
  "description": "The water pump is leaking.",
  "status": "reported",
  "created_at": "2026-11-23T10:00:00.000000Z"
}
```

An asset with no issues returns `"data": []` in the same pagination envelope.

## Postman request

After signing in as an active maintenance manager through the existing Sanctum session flow, send:

```http
GET {{base_url}}/api/assets/{{asset_id}}/issues?per_page=20
Accept: application/json
```

Use the returned `links.next` URL for the next page. Test an asset from another organization for `404`, a reporter account for `403`, and an invalid `per_page` for `422`.

## Audit notes

- `issues.asset_id`, `issues.organization_id`, `issues.created_at`, and the `Asset::issues()` relationship already exist. No history table is needed.
- The new composite index supports the organization and asset scope followed by the stable sort.
- Work orders use the existing `open`, `in_progress`, and `completed` statuses, and `completed_at` is nullable. Maintenance history and manager create/assign APIs remain in Fayez's Sprint 4/5 work.
- Dashboard counts remain a Sprint 5 Should item, after both Must histories and their combined workflow pass.
