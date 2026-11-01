<?php

namespace App\Support;

class SeverityResolver
{
    public function resolve(
        ?string $manualSeverity,
        ?string $aiSeverity,
        ?string $aiStatus
    ): array {
        $validLevels = ['low', 'medium', 'high'];

        if ($manualSeverity !== null) {
            if (! in_array($manualSeverity, $validLevels, true)) {
                throw new \InvalidArgumentException('Invalid manual severity.');
            }

            return [
                'severity' => $manualSeverity,
                'source' => 'manual',
            ];
        }

        if ($aiStatus === 'completed' && in_array($aiSeverity, $validLevels, true)) {
            return [
                'severity' => $aiSeverity,
                'source' => 'ai',
            ];
        }

        return [
            'severity' => null,
            'source' => null,
        ];
    }
}
