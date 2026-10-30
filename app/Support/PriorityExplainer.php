<?php

namespace App\Support;

class PriorityExplainer
{
    public function explain(
        ?string $impact,
        ?string $severity,
        ?string $severitySource,
        ?string $priority,
        ?string $serviceName = null
    ): string {
        if ($impact === null || $impact === 'unknown') {
            return 'Priority cannot be calculated because the impact is unknown.';
        }

        if ($severity === null) {
            return 'Priority cannot be calculated because severity is unavailable.';
        }

        if ($priority === null) {
            return 'Priority cannot be calculated because required information is missing.';
        }

        $sourceDescription = match ($severitySource) {
            'manual' => 'manually set',
            'ai' => 'AI-assessed',
            default => 'determined',
        };

        $impactDescription = $serviceName !== null
            ? "{$impact} impact on {$serviceName}"
            : "{$impact} impact";

        return "Priority is {$priority} because the issue has {$impactDescription} and {$sourceDescription} severity of {$severity}.";
    }
}
