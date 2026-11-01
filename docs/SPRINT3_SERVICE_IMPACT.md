# Sprint 3 Service Impact contract

This document covers Amir's Service Impact workstream. Priority and manual
severity calculation belong to the separate Priority workstream.

## Existing endpoint

`GET /api/issues/{issue}` keeps the Sprint 2 issue fields and adds `data.impact`
and `data.priority`:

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
    },
    "priority": {
      "level": "medium",
      "severity_used": "low",
      "severity_source": "ai",
      "manual_severity": null,
      "reason": "Priority is medium because the issue has high impact on Water Supply and AI-assessed severity of low."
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

## Priority integration

`ServiceImpactCalculator::calculate()` also returns an internal
`decisive_service` (`id`, `name`, `criticality`, or `null`) for the Priority
workstream's explanation. It is not an extra public field in `data.impact`.

The details endpoint passes `impact.level` and the resolved severity to
`PriorityCalculator`, then passes the result and decisive service name to
`PriorityExplainer`. Severity comes from `SeverityResolver`: a manual value
takes precedence over a completed AI analysis. Without usable impact or
severity, `priority.level` is `null` and `reason` explains why.

The Priority workstream supplies the nullable `issues.manual_severity` column
and `PATCH /api/issues/{issue}/severity`. After a manager sets a manual value,
the next details request uses it before AI severity. Clearing it with `null`
restores a completed AI severity when one is available.
