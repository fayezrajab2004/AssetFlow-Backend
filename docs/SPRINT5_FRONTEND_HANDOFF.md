# Sprint 5 frontend API handoff

All four endpoints are read-only and require an active `maintenance_manager`. Use the existing Laravel Sanctum SPA session. Send `Accept: application/json` and include cookies on cross-origin requests. Keep the API and frontend hostnames consistent with the [Postman setup guide](POSTMAN_SETUP.md).

| Method and path | Parameters | Response |
| --- | --- | --- |
| `GET /api/assets/{asset}/maintenance-history` | Numeric asset ID, optional `per_page` and `cursor` | Completed work orders for the asset |
| `GET /api/assets/{asset}/issues` | Numeric asset ID, optional `per_page` and `cursor` | All issues for the asset, including issues without a work order |
| `GET /api/dashboard/overview` | None | `data` object with four organization counts |
| `GET /api/dashboard/recent-activity` | None | `data` array with up to five organization events |

## Asset histories

Both responses use `data`, `links`, and `meta`. `per_page` defaults to 20 and accepts integers from 1 to 100. Omit `cursor` on the first request. Follow `links.next` or `links.prev` as returned, and treat cursor strings as opaque. `meta` contains `path`, `per_page`, `next_cursor`, and `prev_cursor`. `links.first` and `links.last` are null. There are no totals or page numbers. An asset with no matching records returns `200` with `data: []` and null pagination links.

| History | Fields on each item | Ordering |
| --- | --- | --- |
| Maintenance | `id` (work-order ID), `issue_id`, `status` (`completed`), `diagnosis`, `repair_notes`, `technician_id`, `technician_name`, `completed_at` | `completed_at` descending, then `id` descending |
| Issues | `id` (issue ID), `description`, `status` (`reported` or `under_review`), `created_at` | `created_at` descending, then `id` descending |

Dates are ISO 8601 UTC strings when present. `diagnosis`, `repair_notes`, `technician_id`, `technician_name`, `completed_at`, and `created_at` can be null. A technician's ID and name are null when there is no assigned technician in the manager's organization. A same-organization technician can still appear after becoming inactive. Historical records with missing dates remain in the paginated results. Use the returned IDs to open the existing work-order and issue detail views.

## Dashboard

| Overview field | Definition |
| --- | --- |
| `total_assets` | Assets in the manager's organization whose site is also in that organization |
| `total_issues` | All issues in the organization |
| `active_work_orders` | Work orders with status `open` or `in_progress` |
| `completed_work_orders` | Work orders with status `completed`, including records with a null `completed_at` |

The overview returns integers and uses zero for empty counts. Both dashboard endpoints derive the organization from the session and ignore a client-supplied `organization_id`.

Recent activity returns `type`, `id`, `issue_id`, `asset_id`, `asset_name`, and `occurred_at` on each item. `type` is `issue_created` or `work_order_completed`. For an issue event, `id` is the issue ID. For a work-order event, `id` is the work-order ID. Use `(type, id)` as the UI list key because IDs can overlap between event types. `occurred_at` is the issue creation time or the work-order completion time. Events without that timestamp are omitted. Results are sorted newest first, then by `type` ascending and `id` descending for ties. There is no pagination, and an organization with no qualifying events returns `data: []`.

## Errors and Postman

| HTTP status | Frontend handling |
| --- | --- |
| `401` | No valid session. Prompt for sign-in. |
| `403` | The account is inactive or the role is unauthorized. Hide these views from other roles. |
| `404` | On either history endpoint, the asset is missing or outside the manager's organization scope. |
| `422` | On either history endpoint, `per_page` is invalid or `cursor` is not a string. Use the `errors` object for field feedback. |

Import the [cumulative Postman collection](AssetFlow_Sprint1.postman_collection.json) and open **Sprint 5 - Histories and Dashboard**. Set `base_url` and local login credentials, run **Obtain CSRF Cookie**, **Login**, and **Current User**, then set `asset_id` to an existing asset in the manager's organization. To page through a history in Postman, follow its returned `links.next` URL with the same session. Saved examples cover first and last pages, empty results, nullable fields, and relevant errors. Use the HTTP status and validation keys in UI logic because error messages can vary.
