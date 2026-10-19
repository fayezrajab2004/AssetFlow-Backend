<?php

namespace Tests\Unit\AI;

use App\Services\AI\IssueAnalysisService;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use UnexpectedValueException;

class IssueAnalysisServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.gemini.api_key', 'test-api-key');
        config()->set('services.gemini.model', 'test-gemini-model');

        Http::preventStrayRequests();
    }

    public function test_it_returns_valid_analysis_and_sends_the_expected_request(): void
    {
        $analysis = self::validAnalysis();
        $this->fakeAnalysis($analysis);

        $this->assertSame($analysis, (new IssueAnalysisService)->analyze('The pump is vibrating.'));

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            $body = $request->data();
            $prompt = $body['contents'][0]['parts'][0]['text'] ?? null;
            $schema = $body['generationConfig']['responseSchema'] ?? [];

            return $request->method() === 'POST'
                && $request->url() === 'https://generativelanguage.googleapis.com/v1beta/models/test-gemini-model:generateContent'
                && $request->hasHeader('x-goog-api-key', 'test-api-key')
                && is_string($prompt)
                && str_contains($prompt, 'The pump is vibrating.')
                && ($body['generationConfig']['responseMimeType'] ?? null) === 'application/json'
                && ($schema['type'] ?? null) === 'OBJECT'
                && ($schema['required'] ?? null) === [
                    'category', 'severity', 'possible_causes', 'suggested_checks',
                ]
                && ($schema['properties']['category']['enum'] ?? null) === [
                    'mechanical', 'electrical', 'hydraulic', 'software', 'other',
                ]
                && ($schema['properties']['severity']['enum'] ?? null) === ['low', 'medium', 'high'];
        });
    }

    #[DataProvider('invalidClassificationProvider')]
    public function test_it_rejects_invalid_category_or_severity(string $field, string $value): void
    {
        $analysis = self::validAnalysis();
        $analysis[$field] = $value;
        $this->fakeAnalysis($analysis);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Gemini returned invalid analysis data.');

        (new IssueAnalysisService)->analyze('The pump is vibrating.');
    }

    public static function invalidClassificationProvider(): array
    {
        return [
            'invalid category' => ['category', 'plumbing'],
            'invalid severity' => ['severity', 'critical'],
        ];
    }

    #[DataProvider('requiredFieldProvider')]
    public function test_it_rejects_missing_required_fields(string $field): void
    {
        $analysis = self::validAnalysis();
        unset($analysis[$field]);
        $this->fakeAnalysis($analysis);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Gemini returned invalid analysis data.');

        (new IssueAnalysisService)->analyze('The pump is vibrating.');
    }

    public static function requiredFieldProvider(): array
    {
        return [
            'category' => ['category'],
            'severity' => ['severity'],
            'possible causes' => ['possible_causes'],
            'suggested checks' => ['suggested_checks'],
        ];
    }

    #[DataProvider('invalidArrayItemProvider')]
    public function test_it_rejects_invalid_or_blank_array_items(string $field, mixed $item): void
    {
        $analysis = self::validAnalysis();
        $analysis[$field] = [$item];
        $this->fakeAnalysis($analysis);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Gemini returned invalid analysis items.');

        (new IssueAnalysisService)->analyze('The pump is vibrating.');
    }

    public static function invalidArrayItemProvider(): array
    {
        return [
            'non-string cause' => ['possible_causes', 123],
            'blank cause' => ['possible_causes', '   '],
            'non-string check' => ['suggested_checks', null],
            'empty check' => ['suggested_checks', ''],
        ];
    }

    public function test_it_rejects_analysis_when_both_arrays_are_empty(): void
    {
        $analysis = self::validAnalysis();
        $analysis['possible_causes'] = [];
        $analysis['suggested_checks'] = [];
        $this->fakeAnalysis($analysis);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Gemini returned invalid analysis data.');

        (new IssueAnalysisService)->analyze('The pump is vibrating.');
    }

    public function test_it_accepts_empty_causes_when_checks_are_valid(): void
    {
        $analysis = self::validAnalysis();
        $analysis['possible_causes'] = [];
        $this->fakeAnalysis($analysis);

        $this->assertSame($analysis, (new IssueAnalysisService)->analyze('The pump is vibrating.'));
    }

    public function test_it_accepts_empty_checks_when_causes_are_valid(): void
    {
        $analysis = self::validAnalysis();
        $analysis['suggested_checks'] = [];
        $this->fakeAnalysis($analysis);

        $this->assertSame($analysis, (new IssueAnalysisService)->analyze('The pump is vibrating.'));
    }

    public function test_it_rejects_invalid_json_in_the_gemini_response(): void
    {
        $this->fakeText('{invalid json');

        $this->expectException(JsonException::class);

        (new IssueAnalysisService)->analyze('The pump is vibrating.');
    }

    public function test_it_rejects_missing_gemini_response_content(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => []])]);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Gemini returned an invalid response.');

        (new IssueAnalysisService)->analyze('The pump is vibrating.');
    }

    public function test_it_throws_when_gemini_returns_an_http_error(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => 'Unavailable'], 503)]);

        $this->expectException(RequestException::class);

        (new IssueAnalysisService)->analyze('The pump is vibrating.');
    }

    private function fakeAnalysis(array $analysis): void
    {
        $this->fakeText(json_encode($analysis, JSON_THROW_ON_ERROR));
    }

    private function fakeText(string $text): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    ['content' => ['parts' => [['text' => $text]]]],
                ],
            ]),
        ]);
    }

    private static function validAnalysis(): array
    {
        return [
            'category' => 'mechanical',
            'severity' => 'medium',
            'possible_causes' => ['اهتزاز في المضخة'],
            'suggested_checks' => ['فحص المضخة بعد إيقافها'],
        ];
    }
}
