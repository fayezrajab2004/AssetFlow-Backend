<?php

namespace App\Services\AI;

use Illuminate\Support\Facades\Http;
use UnexpectedValueException;

class IssueAnalysisService
{
    public function analyze(string $description): array
    {
        $apiKey = config('services.gemini.api_key');
        $model = config('services.gemini.model');

        $prompt = <<<PROMPT
You are a maintenance fault analysis assistant for AssetFlow.

Analyze the reported maintenance issue.
Understand English, Modern Standard Arabic, and Palestinian Arabic dialect.

Rules:
- Provide a preliminary technical assessment, not a confirmed diagnosis.
- Category must be one of: mechanical, electrical, hydraulic, software, other.
- Choose the most relevant primary category.
- Severity must be one of: low, medium, high.
- Use Arabic for possible_causes and suggested_checks.
- Do not invent missing technical details.
- Suggest safe initial checks only.
- For dangerous symptoms such as burning smells, smoke, or overheating,
  recommend stopping the equipment and avoiding restart until inspected.
- Any physical inspection must be performed safely by qualified personnel
  after shutdown and appropriate energy isolation.
- Do not recommend touching running or energized equipment.

Issue description:
{$description}
PROMPT;

        $response = Http::withHeaders([
            'x-goog-api-key' => $apiKey,
        ])
            ->timeout(30)
            ->post(
                "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent",
                [
                    'contents' => [
                        [
                            'parts' => [
                                ['text' => $prompt],
                            ],
                        ],
                    ],
                    'generationConfig' => [
                        'temperature' => 0.2,
                        'responseMimeType' => 'application/json',
                        'responseSchema' => [
                            'type' => 'OBJECT',
                            'properties' => [
                                'category' => [
                                    'type' => 'STRING',
                                    'enum' => [
                                        'mechanical',
                                        'electrical',
                                        'hydraulic',
                                        'software',
                                        'other',
                                    ],
                                ],
                                'severity' => [
                                    'type' => 'STRING',
                                    'enum' => ['low', 'medium', 'high'],
                                ],
                                'possible_causes' => [
                                    'type' => 'ARRAY',
                                    'items' => ['type' => 'STRING'],
                                ],
                                'suggested_checks' => [
                                    'type' => 'ARRAY',
                                    'items' => ['type' => 'STRING'],
                                ],
                            ],
                            'required' => [
                                'category',
                                'severity',
                                'possible_causes',
                                'suggested_checks',
                            ],
                        ],
                    ],
                ]
            );

        $response->throw();

        $analysisText = $response->json('candidates.0.content.parts.0.text');

        if (! is_string($analysisText)) {
            throw new UnexpectedValueException('Gemini returned an invalid response.');
        }

        $analysis = json_decode($analysisText, true, 512, JSON_THROW_ON_ERROR);

        $validCategories = [
            'mechanical',
            'electrical',
            'hydraulic',
            'software',
            'other',
        ];

        $validSeverities = ['low', 'medium', 'high'];

        if (
            ! is_array($analysis)
            || ! in_array($analysis['category'] ?? null, $validCategories, true)
            || ! in_array($analysis['severity'] ?? null, $validSeverities, true)
            || ! is_array($analysis['possible_causes'] ?? null)
            || ! is_array($analysis['suggested_checks'] ?? null)
            || ($analysis['possible_causes'] === [] && $analysis['suggested_checks'] === [])
        ) {
            throw new UnexpectedValueException('Gemini returned invalid analysis data.');
        }

        foreach (['possible_causes', 'suggested_checks'] as $field) {
            foreach ($analysis[$field] as $item) {
                if (! is_string($item) || trim($item) === '') {
                    throw new UnexpectedValueException('Gemini returned invalid analysis items.');
                }
            }
        }

        return $analysis;
    }
}
