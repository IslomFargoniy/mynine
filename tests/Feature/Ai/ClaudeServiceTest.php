<?php

use Anthropic\Client as AnthropicClient;
use App\Jobs\ImportMockModuleJob;
use App\Models\AiUsageLog;
use App\Services\AiProvider;
use App\Services\ClaudeService;
use App\Services\GeminiService;
use App\Services\Import\AiOutputTruncatedException;
use App\Services\Import\AiRateLimitException;
use App\Services\Import\MockTestPdfParser;
use App\Services\OpenAIService;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Support\Facades\Cache;

/**
 * Server-sent events of one streamed Messages response whose text is $text.
 */
function claudeStream(string $text, string $stopReason = 'end_turn', string $model = 'claude-sonnet-5-5', int $in = 1000, int $out = 200): Psr7Response
{
    $events = [
        ['message_start', ['type' => 'message_start', 'message' => [
            'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => $model, 'content' => [],
            'stop_reason' => null, 'stop_sequence' => null,
            'usage' => ['input_tokens' => $in, 'output_tokens' => 1, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0],
        ]]],
        ['content_block_start', ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']]],
        ['content_block_delta', ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $text]]],
        ['content_block_stop', ['type' => 'content_block_stop', 'index' => 0]],
        ['message_delta', ['type' => 'message_delta', 'delta' => ['stop_reason' => $stopReason, 'stop_sequence' => null], 'usage' => ['output_tokens' => $out]]],
        ['message_stop', ['type' => 'message_stop']],
    ];

    $body = '';
    foreach ($events as [$name, $data]) {
        $body .= "event: {$name}\ndata: ".json_encode($data)."\n\n";
    }

    return new Psr7Response(200, ['Content-Type' => 'text/event-stream'], $body);
}

/**
 * ClaudeService with a real SDK client over a faked transport; $history collects the sent requests.
 *
 * @param  array<int, Psr7Response>  $responses
 * @param  array<int, array<string, mixed>>  $history
 */
function claudeWith(array $responses, array &$history = []): ClaudeService
{
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));
    $guzzle = new GuzzleClient(['handler' => $stack]);

    $client = new AnthropicClient(apiKey: 'test-key', requestOptions: [
        'transporter' => $guzzle,
        'streamingTransporter' => $guzzle,
        'maxRetries' => 0,
    ]);

    $service = (new ClaudeService)->usingClient($client);
    app()->instance(ClaudeService::class, $service);

    return $service;
}

/**
 * @return array<string, mixed>
 */
function claudeRequestBody(array $history, int $i = 0): array
{
    return json_decode((string) $history[$i]['request']->getBody(), true);
}

/**
 * A module response in the Gemini/Claude shape with questions $from..$to in one part.
 *
 * @return array<string, mixed>
 */
function claudeModuleJson(string $part, int $from, int $to): array
{
    return [
        'answers' => array_map(fn ($n) => ['number' => $n, 'answer' => "word{$n}"], range($from, $to)),
        'parts' => [[
            'name' => $part,
            'passage_html' => '',
            'sections' => [[
                'question_type' => 'fill_blank',
                'instructions_html' => "<p><strong>Questions {$from}-{$to}</strong></p>",
                'content_html' => '',
                'from_option' => null,
                'to_option' => null,
                'options' => [],
                'questions' => array_map(fn ($n) => ['numbers' => [$n], 'text' => "Sentence [[{$n}]].", 'options' => []], range($from, $to)),
            ]],
        ]],
    ];
}

function claudePdf(string $content = 'paper'): string
{
    $path = tempnam(sys_get_temp_dir(), 'pdf').'.pdf';
    file_put_contents($path, "%PDF-1.4\n{$content}\n%%EOF");

    return $path;
}

beforeEach(function () {
    config([
        'services.anthropic.key' => 'test-key',
        'services.anthropic.model' => 'claude-sonnet-5-5',
        'services.mock_import.provider' => 'claude',
        'services.ai.provider' => 'claude',
    ]);
});

test('the PDF import sends both PDFs as documents with a JSON schema, effort and the refusal fallback', function () {
    $history = [];
    $json = claudeModuleJson('Part 1', 1, 40);
    claudeWith([claudeStream(json_encode($json))], $history);

    $paper = claudePdf('listening paper');
    $key = claudePdf('answer key');
    $result = app(MockTestPdfParser::class)->parseFiles('Listening', $paper, $key);

    expect($result['questions'])->toBe(40)
        ->and($result['numbers'])->toBe(range(1, 40))
        ->and($result['parts'][0]['sections'][0]['questions'][0]['answer_text'])->toBe('word1');

    expect($history)->toHaveCount(1);
    $request = $history[0]['request'];
    $body = claudeRequestBody($history);
    $docs = array_values(array_filter($body['messages'][0]['content'], fn ($b) => $b['type'] === 'document'));

    expect((string) $request->getUri())->toContain('/v1/messages')
        ->and($request->getHeaderLine('Authorization'))->toBe('Bearer test-key')
        ->and($request->getHeaderLine('anthropic-beta'))->toContain(ClaudeService::FALLBACK_BETA)
        ->and($body['model'])->toBe('claude-sonnet-5-5')
        ->and($body['stream'])->toBeTrue()
        ->and($body['fallbacks'])->toBe('default')
        ->and($body['output_config']['effort'])->toBe('medium')
        ->and($body['output_config']['format']['type'])->toBe('json_schema')
        ->and($body['output_config']['format']['schema']['additionalProperties'])->toBeFalse()
        ->and($docs)->toHaveCount(2)
        ->and(base64_decode($docs[0]['source']['data']))->toBe(file_get_contents($paper))
        ->and(base64_decode($docs[1]['source']['data']))->toBe(file_get_contents($key))
        ->and(end($body['messages'][0]['content'])['text'])->toContain('Take the answers ONLY from the attached ANSWER KEY');
});

test('the import call is logged with the Claude model and token counts', function () {
    claudeWith([claudeStream(json_encode(claudeModuleJson('Part 1', 1, 40)), in: 12000, out: 3000)]);

    app(MockTestPdfParser::class)->parseFiles('Listening', claudePdf());

    $log = AiUsageLog::sole();
    expect($log->provider)->toBe('claude')
        ->and($log->model)->toBe('claude-sonnet-5-5')
        ->and($log->input_tokens)->toBe(12000)
        ->and($log->output_tokens)->toBe(3000);
});

test('the Gemini schema becomes a strict JSON schema', function () {
    $schema = ClaudeService::jsonSchema(GeminiService::moduleSchema());
    $section = $schema['properties']['parts']['items']['properties']['sections']['items'];

    expect($schema['type'])->toBe('object')
        ->and($schema['additionalProperties'])->toBeFalse()
        ->and($section['properties']['from_option']['type'])->toBe(['string', 'null'])
        ->and($section['properties']['question_type']['enum'])->toContain('multiple_choice')
        ->and($section['additionalProperties'])->toBeFalse()
        ->and($section)->not->toHaveKey('propertyOrdering')
        ->and(json_encode($schema))->not->toContain('"OBJECT"');
});

test('a cut-off answer is reported as truncated and a refusal as an error', function () {
    claudeWith([claudeStream('{"answers": [', 'max_tokens')]);
    expect(fn () => app(ClaudeService::class)->importJson([['type' => 'text', 'text' => 'x']], ['type' => 'object']))
        ->toThrow(AiOutputTruncatedException::class);

    claudeWith([claudeStream('', 'refusal')]);
    expect(fn () => app(ClaudeService::class)->importJson([['type' => 'text', 'text' => 'x']], ['type' => 'object']))
        ->toThrow(RuntimeException::class, 'Claude declined the document');
});

test('429 and overloaded answers become retryable rate-limit errors with a Claude message', function () {
    $error = fn (int $status, string $type) => new Psr7Response($status, ['Content-Type' => 'application/json'], json_encode(['type' => 'error', 'error' => ['type' => $type, 'message' => 'slow down']]));

    claudeWith([$error(429, 'rate_limit_error')]);
    try {
        app(ClaudeService::class)->importJson([['type' => 'text', 'text' => 'x']], ['type' => 'object']);
        $this->fail('no exception');
    } catch (AiRateLimitException $e) {
        expect($e->provider)->toBe('claude')->and($e->status)->toBe(429)
            ->and(ImportMockModuleJob::describe($e))->toContain('console.anthropic.com');
    }

    claudeWith([$error(529, 'overloaded_error')]);
    expect(fn () => app(ClaudeService::class)->importJson([['type' => 'text', 'text' => 'x']], ['type' => 'object']))
        ->toThrow(AiRateLimitException::class);

    claudeWith([$error(400, 'invalid_request_error')]);
    expect(fn () => app(ClaudeService::class)->importJson([['type' => 'text', 'text' => 'x']], ['type' => 'object']))
        ->toThrow(RuntimeException::class, 'Claude API error');
});

test('a Writing paper goes to Claude when Claude is the provider', function () {
    $history = [];
    claudeWith([claudeStream(json_encode(['tasks' => [
        ['number' => 1, 'page' => 1, 'minutes' => 20, 'min_words' => 150, 'prompt_html' => '<p>The chart shows sales.</p>', 'visual_kind' => 'letter', 'visual_description' => '', 'visual_box' => []],
        ['number' => 2, 'page' => 1, 'minutes' => 40, 'min_words' => 250, 'prompt_html' => '<p>Discuss both views.</p>', 'visual_kind' => 'none', 'visual_description' => '', 'visual_box' => []],
    ]]))], $history);

    $result = app(MockTestPdfParser::class)->parseFiles('Writing', claudePdf('writing'));

    expect(array_column($result['parts'], 'name'))->toBe(['Task 1', 'Task 2'])
        ->and(end(claudeRequestBody($history)['messages'][0]['content'])['text'])->toContain('IELTS Writing question paper');
});

test('essays are evaluated by Claude and the JSON keeps the OpenAI shape', function () {
    $history = [];
    claudeWith([claudeStream(json_encode([
        'overall' => 6.5,
        'scores' => ['task_response' => 6, 'coherence_cohesion' => 7, 'lexical_resource' => 6.5, 'grammatical_range_accuracy' => 6],
        'feedback' => '**Good** essay.',
    ]))], $history);

    expect(AiProvider::text())->toBeInstanceOf(ClaudeService::class);
    $json = json_decode(AiProvider::text()->evaluateEssay('Task 2', '<p>Question?</p>', 'My essay text.'), true);

    expect($json['overall'])->toBe(6.5)
        ->and($json['scores']['coherence_cohesion'])->toBe(7)
        ->and(claudeRequestBody($history)['messages'][0]['content'][0]['text'])->toContain('Essay: My essay text.');

    config(['services.ai.provider' => 'openai']);
    expect(AiProvider::text())->toBeInstanceOf(OpenAIService::class);
});

test('the default providers switch to Claude only when its key is set', function () {
    $services = fn () => require base_path('config/services.php');

    putenv('ANTHROPIC_API_KEY=');
    expect($services()['ai']['provider'])->toBe('openai');

    putenv('ANTHROPIC_API_KEY=sk-test');
    try {
        expect($services()['ai']['provider'])->toBe('claude')
            ->and($services()['mock_import']['provider'])->toBe('claude');
    } finally {
        putenv('ANTHROPIC_API_KEY');
    }
})->skip(fn () => getenv('MOCK_IMPORT_PROVIDER') !== false || getenv('AI_PROVIDER') !== false, 'provider overridden in the environment');

test('an empty Claude balance is remembered for the health check and cleared by the next success', function () {
    $low = new Psr7Response(400, ['Content-Type' => 'application/json'], json_encode(['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'Your credit balance is too low to access the Anthropic API.']]));

    claudeWith([$low]);
    expect(fn () => app(ClaudeService::class)->importJson([['type' => 'text', 'text' => 'x']], ['type' => 'object']))->toThrow(RuntimeException::class);
    expect(Cache::get(ClaudeService::BILLING_ERROR_KEY))->toContain('credit balance');

    claudeWith([claudeStream('{}')]);
    app(ClaudeService::class)->importJson([['type' => 'text', 'text' => 'x']], ['type' => 'object']);
    expect(Cache::has(ClaudeService::BILLING_ERROR_KEY))->toBeFalse();
});
