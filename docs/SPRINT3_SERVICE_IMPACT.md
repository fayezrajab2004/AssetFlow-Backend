# Sprint 3 Service Impact contract

This document covers Amir's Service Impact workstream. Priority and manual
severity calculation belong to the separate Priority workstream.

## Existing endpoint

`GET /api/issues/{issue}` keeps the Sprint 2 issue fields and adds `data.impact`:

```json
{
  "data": {
    "id": 27,
    "asset_id": 12,
    "impact": {
      "level": "high",
      "affected_services": [
        { "id": 4, "name": "Water Supply", "criticality": "critical" }
      ]
    }
  }
}
```

The example omits unchanged Sprint 2 fields for brevity. There is no `/v1`
prefix, no new impact route, and no client-supplied impact value.

## Calculation and access rules

- A service is included only if it is linked to the issue's asset and belongs
  to the authenticated user's organization.
- `critical` maps to `high`, `important` to `medium`, and `normal` to `low`.
  The highest linked criticality wins. No linked services means `unknown`.
- An unexpected criticality also returns `unknown` rather than guessing.
- The result is recalculated on each details request, so link and criticality
  changes take effect without a queue or a persisted impact column.
- The existing Sanctum, active-user, role, and organization checks remain in
  force; a foreign issue returns `404`.

## Priority integration handoff

`ServiceImpactCalculator::calculate()` also returns an internal
`decisive_service` (`id`, `name`, `criticality`, or `null`) for the Priority
workstream's explanation. It is not an extra public field in `data.impact`.

The approved final contract adds `data.priority` to this same details response
with `level`, `severity_used`, `severity_source`, `manual_severity`, and
`reason`. That object is not emitted by this branch until the separate
PriorityCalculator and SeverityResolver are available and integrated. Do not
represent missing Priority code as a calculated result.
