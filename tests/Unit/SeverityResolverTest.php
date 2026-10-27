<?php

namespace Tests\Unit;

use App\Support\SeverityResolver;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class SeverityResolverTest extends TestCase
{
    public function test_manual_severity_takes_priority_over_ai(): void
    {
        $resolver = new SeverityResolver();

        $result = $resolver->resolve('high', 'low', 'completed');

        $this->assertSame([
            'severity' => 'high',
            'source' => 'manual',
        ], $result);
    }

    public function test_it_uses_ai_when_manual_severity_is_missing(): void
    {
        $resolver = new SeverityResolver();

        $result = $resolver->resolve(null, 'medium', 'completed');

        $this->assertSame([
            'severity' => 'medium',
            'source' => 'ai',
        ], $result);
    }

    public function test_it_ignores_failed_ai_analysis(): void
    {
        $resolver = new SeverityResolver();

        $result = $resolver->resolve(null, 'high', 'failed');

        $this->assertSame([
            'severity' => null,
            'source' => null,
        ], $result);
    }

    public function test_it_returns_null_when_no_severity_is_available(): void
    {
        $resolver = new SeverityResolver();

        $result = $resolver->resolve(null, null, null);

        $this->assertSame([
            'severity' => null,
            'source' => null,
        ], $result);
    }

    public function test_it_ignores_invalid_ai_severity(): void
    {
        $resolver = new SeverityResolver();

        $result = $resolver->resolve(null, 'extreme', 'completed');

        $this->assertSame([
            'severity' => null,
            'source' => null,
        ], $result);
    }

    public function test_it_rejects_invalid_manual_severity(): void
    {
        $resolver = new SeverityResolver();

        $this->expectException(InvalidArgumentException::class);

        $resolver->resolve('extreme', 'low', 'completed');
    }

    public function test_clearing_manual_severity_restores_ai(): void
    {
        $resolver = new SeverityResolver();

        $result = $resolver->resolve(null, 'high', 'completed');

        $this->assertSame([
            'severity' => 'high',
            'source' => 'ai',
        ], $result);
    }
}
