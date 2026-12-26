<?php

use App\Services\AiProvider;
use App\Services\GeminiService;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'services.gemini.key' => 'gemini-test-key',
        'services.gemini.import_model' => 'gemini-3.5-flash',
        'services.ai.provider' => 'gemini',
    ]);
});

function geminiTextReply(array $json): PromiseInterface
{
    return Http::response([
        'candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => json_encode($json)]]], 'finishReason' => 'STOP']],
        'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 50],
        'modelVersion' => 'gemini-3.5-flash',
    ]);
}

test('AI_PROVIDER=gemini sends Writing evaluation to Gemini with the examiner prompt and a JSON schema', function () {
    Http::fake(['generativelanguage.googleapis.com/*' => geminiTextReply([
        'overall' => 6.5,
        'scores' => ['task_response' => 6, 'coherence_cohesion' => 7, 'lexical_resource' => 6.5, 'grammatical_range_accuracy' => 6],
        'feedback' => '**Good** essay.',
    ])]);

    expect(AiProvider::name())->toBe('gemini')
        ->and(AiProvider::text())->toBeInstanceOf(GeminiService::class);

    $json = json_decode(AiProvider::text()->evaluateEssay('Task 2', '<p>Question?</p>', 'My essay text.'), true);

    expect($json['overall'])->toBe(6.5)
        ->and($json['scores']['coherence_cohesion'])->toBe(7)
        ->and($json['feedback'])->toBe('**Good** essay.');

    Http::assertSent(function (Request $request) {
        $body = $request->data();

        return $request->url() === 'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash:generateContent'
            && $request->hasHeader('x-goog-api-key', 'gemini-test-key')
            && str_contains($body['systemInstruction']['parts'][0]['text'], 'IELTS writing examiner')
            && str_contains($body['contents'][0]['parts'][0]['text'], 'Essay: My essay text.')
            && $body['generationConfig']['responseSchema']['required'] === ['overall', 'scores', 'feedback']
            && ! isset($body['generationConfig']['temperature']);
    });
});

test('the test document parser runs on Gemini and returns its errors instead of throwing', function () {
    Http::fakeSequence('generativelanguage.googleapis.com/*')
        ->push(['candidates' => [['content' => ['parts' => [['text' => json_encode(['sections' => [[
            'textarea' => 'Questions 1-2', 'question_type' => 'fill_blank', 'from_option' => null, 'to_option' => null,
            'options' => [], 'questions' => [['textarea' => 'Q1 ___', 'answer_text' => 'river', 'options' => []]],
        ]]])]]], 'finishReason' => 'STOP']]])
        ->push(['error' => ['code' => 400, 'status' => 'INVALID_ARGUMENT', 'message' => 'API key not valid.']], 400);

    $parsed = AiProvider::text()->parseTestDocument('Questions 1-2 ...');
    expect($parsed['sections'][0]['questions'][0]['answer_text'])->toBe('river');

    $failed = AiProvider::text()->parseTestDocument('again');
    expect($failed['sections'])->toBe([])
        ->and($failed['error'])->toContain('API key not valid');
});

test('an unknown provider still falls back to OpenAI', function () {
    config(['services.ai.provider' => 'something-else']);
    expect(AiProvider::name())->toBe('openai');
});
