<?php

namespace App\Support;

use InvalidArgumentException;

class PriorityCalculator
{
    public function calculate(?string $impact, ?string $severity): ?string
    {
        $validLevels = ['low', 'medium', 'high'];

        if ($impact === null || $impact === 'unknown' || $severity === null) {
            return null;
        }

        if (! in_array($impact, $validLevels, true) ||
            ! in_array($severity, $validLevels, true)) {
            throw new InvalidArgumentException('Invalid impact or severity level.');
        }

        $priorityMatrix = [
            'low' => [
                'low' => 'low',
                'medium' => 'low',
                'high' => 'medium',
            ],
            'medium' => [
                'low' => 'low',
                'medium' => 'medium',
                'high' => 'high',
            ],
            'high' => [
                'low' => 'medium',
                'medium' => 'high',
                'high' => 'high',
            ],
        ];

        return $priorityMatrix[$impact][$severity];
    }
}
