<?php

namespace App\Support;

use App\Models\CriticalService;
use Illuminate\Support\Collection;

class ServiceImpactCalculator
{
    /**
     * @param  Collection<int, CriticalService>  $services
     * @return array{level: string, affected_services: list<array{id: int, name: string, criticality: string}>, decisive_service: ?array{id: int, name: string, criticality: string}}
     */
    public function calculate(Collection $services): array
    {
        $affectedServices = [];
        $decisiveService = null;
        $highestRank = 0;
        $hasInvalidCriticality = false;

        foreach ($services as $service) {
            $entry = [
                'id' => $service->id,
                'name' => $service->name,
                'criticality' => $service->criticality,
            ];
            $affectedServices[] = $entry;

            $rank = match ($service->criticality) {
                'normal' => 1,
                'important' => 2,
                'critical' => 3,
                default => 0,
            };

            if ($rank === 0) {
                $hasInvalidCriticality = true;
            } elseif ($rank > $highestRank) {
                $highestRank = $rank;
                $decisiveService = $entry;
            }
        }

        $level = $hasInvalidCriticality ? 'unknown' : match ($highestRank) {
            1 => 'low',
            2 => 'medium',
            3 => 'high',
            default => 'unknown',
        };

        return [
            'level' => $level,
            'affected_services' => $affectedServices,
            'decisive_service' => $hasInvalidCriticality ? null : $decisiveService,
        ];
    }
}
