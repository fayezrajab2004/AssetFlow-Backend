<?php

namespace Tests\Unit;

use App\Support\PriorityCalculator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class PriorityCalculatorTest extends TestCase
{
    public function test_it_calculates_priority_for_all_valid_combinations(): void
    {
        $calculator = new PriorityCalculator();

        $testCases = [
            ['low', 'low', 'low'],
            ['low', 'medium', 'low'],
            ['low', 'high', 'medium'],
            ['medium', 'low', 'low'],
            ['medium', 'medium', 'medium'],
            ['medium', 'high', 'high'],
            ['high', 'low', 'medium'],
            ['high', 'medium', 'high'],
            ['high', 'high', 'high'],
        ];

        foreach ($testCases as [$impact, $severity, $expectedPriority]) {
            $actualPriority = $calculator->calculate($impact, $severity);

            $this->assertSame($expectedPriority, $actualPriority);
        }
    }

    public function test_it_returns_null_when_data_is_missing(): void
    {
        $calculator = new PriorityCalculator();

        $this->assertNull($calculator->calculate('unknown', 'high'));
        $this->assertNull($calculator->calculate(null, 'high'));
        $this->assertNull($calculator->calculate('high', null));
    }

    public function test_it_rejects_invalid_levels(): void
    {
        $calculator = new PriorityCalculator();

        $this->expectException(InvalidArgumentException::class);

        $calculator->calculate('extreme', 'low');
    }

    public function test_it_rejects_invalid_severity(): void
    {
        $calculator = new PriorityCalculator();

        $this->expectException(InvalidArgumentException::class);

        $calculator->calculate('high', 'extreme');
    }
}
