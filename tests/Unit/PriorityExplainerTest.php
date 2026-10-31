<?php

namespace Tests\Unit;

use App\Support\PriorityExplainer;
use PHPUnit\Framework\TestCase;

class PriorityExplainerTest extends TestCase
{
    public function test_explains_priority_with_ai_severity_and_service(): void
    {
        $explainer = new PriorityExplainer();

        $result = $explainer->explain(
            'high',
            'low',
            'ai',
            'medium',
            'Water Supply'
        );

        $this->assertSame(
            'Priority is medium because the issue has high impact on Water Supply and AI-assessed severity of low.',
            $result
        );
    }

    public function test_explains_priority_with_manual_severity(): void
    {
        $explainer = new PriorityExplainer();

        $result = $explainer->explain(
            'medium',
            'high',
            'manual',
            'high'
        );

        $this->assertSame(
            'Priority is high because the issue has medium impact and manually set severity of high.',
            $result
        );
    }

    public function test_explains_priority_without_service_name(): void
    {
        $explainer = new PriorityExplainer();

        $result = $explainer->explain(
            'low',
            'medium',
            'ai',
            'low'
        );

        $this->assertStringContainsString(
            'low impact and AI-assessed severity of medium',
            $result
        );
    }

    public function test_explains_unknown_impact(): void
    {
        $explainer = new PriorityExplainer();

        $result = $explainer->explain(
            'unknown',
            'high',
            'ai',
            null
        );

        $this->assertSame(
            'Priority cannot be calculated because the impact is unknown.',
            $result
        );
    }

    public function test_explains_missing_severity(): void
    {
        $explainer = new PriorityExplainer();

        $result = $explainer->explain(
            'high',
            null,
            null,
            null
        );

        $this->assertSame(
            'Priority cannot be calculated because severity is unavailable.',
            $result
        );
    }

    public function test_explains_missing_priority(): void
    {
        $explainer = new PriorityExplainer();

        $result = $explainer->explain(
            'high',
            'medium',
            'ai',
            null
        );

        $this->assertSame(
            'Priority cannot be calculated because required information is missing.',
            $result
        );
    }
}
