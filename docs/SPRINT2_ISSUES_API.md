# Sprint 2 Issues API

This document defines Amir's Sprint 2 Issues Core contract. AI analysis is owned
by the separate AI workstream and is not implemented here.

## Route convention

The Sprint 2 plan lists `/api/v1`, but the team's latest approved Sprint 1
contract removed URL versioning. These endpoints therefore follow the active
project convention and use `/api`.

All routes require a valid Laravel Sanctum session and an active user.

| Method | Endpoint | Allowed role | Purpose |
| --- | --- | --- | --- |
| `POST` | `/api/issues` | `reporter` | Report an issue for an asset in the reporter's organization |
| `GET` | `/api/issues` | `maintenance_manager` | List organization issues |
| `GET` | `/api/issues/{issue}` | `maintenance_manager`; owning `reporter` | View an organization issue |
| `GET` | `/api/my-issues` | `reporter` | List only the authenticated reporter's issues |

There is intentionally no issue update, status transition, or delete endpoint
in this sprint.

## Create an issue

```json
{
  "asset_id": 12,
  "description": "The generator makes an unusual noise during startup."
}
```

A successful response is `201 Created`. The server always derives
`organization_id`, `reported_by`, and the initial `reported` status from the
authenticated session. Sending any of these protected fields returns `422`.
An asset outside the authenticated user's organization is also treated as an
invalid `asset_id` without revealing foreign organization data.

## List responses

List endpoints use cursor pagination ordered by newest issue first. `per_page`
is optional, defaults to `20`, and accepts values from `1` through `100`.
Follow the URL in `links.next` to request the next page.

Each issue contains the asset's `id`, `name`, and `code`, and the reporter's
`id` and `name`. Passwords, email addresses, and other user data are never
included.

## Error contract

- `401`: missing or expired Sanctum authentication.
- `403`: inactive account or role not allowed for the endpoint.
- `404`: issue does not exist inside the caller's permitted organization or,
  for a reporter, was submitted by another reporter.
- `422`: invalid input or an asset that is not in the caller's organization.
