<?php

namespace App\Services;

use App\Services\Import\AiOutputTruncatedException;
use App\Services\Import\AiRateLimitException;
use App\Services\Import\ImportPrompts;
use App\Support\AiUsage;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * Google Gemini (generativelanguage REST API): the Mock Bank "Import from PDF", Writing evaluation and the
 * test document parser (when services.ai.provider is "gemini").
 *
 * The question paper and the answer key go to the model as PDF files (inline base64, or the Files API
 * for big files), so it sees the real layout: option lists, tables, gap-fill blocks and two-column
 * forms that plain text extraction breaks. The JSON it returns has the same shape as
 * OpenAIService::parseMockModule and goes through App\Services\Import\MockImportNormalizer.
 */
class GeminiService
{
    public const BASE_URL = 'https://generativelanguage.googleapis.com';

    /** Raw bytes above which a file is uploaded with the Files API (base64 grows 4/3, request limit 20 MB). */
    public const INLINE_LIMIT = 14 * 1024 * 1024;

    /** Waits (ms) before the in-request retries of a 5xx / connection error. */
    public const RETRY_DELAYS = [3000, 10000, 30000];

    public const QUESTION_TYPES = ['multiple_choice', 'multiple_response', 'true_false', 'yes_no', 'fill_blank', 'matching', 'complete_section', 'drag_and_drop'];

    public static function configured(): bool
    {
        return trim((string) config('services.gemini.key')) !== '';
    }

    public function model(): string
    {
        return (string) config('services.gemini.import_model', 'gemini-3.5-flash');
    }

    /**
     * Request part for a file: inline base64 data, or a Files API reference for big files.
     *
     * @return array<string, mixed>
     */
    public function filePart(string $path, string $mimeType = 'application/pdf'): array
    {
        $size = @filesize($path);
        if ($size === false) {
            throw new RuntimeException('The uploaded file could not be read.');
        }

        if ($size > self::INLINE_LIMIT) {
            return $this->uploadFile($path, $mimeType);
        }

        return ['inline_data' => ['mime_type' => $mimeType, 'data' => base64_encode((string) file_get_contents($path))]];
    }

    /**
     * Request part for plain text (a .docx / .txt upload after text extraction).
     *
     * @return array<string, mixed>
     */
    public function textPart(string $text): array
    {
        return ['text' => $text];
    }

    /**
     * Files API (resumable upload); the file is kept by Google for 48 hours.
     *
     * @return array<string, mixed>
     */
    public function uploadFile(string $path, string $mimeType = 'application/pdf'): array
    {
        $start = $this->http(120)
            ->withHeaders([
                'X-Goog-Upload-Protocol' => 'resumable',
                'X-Goog-Upload-Command' => 'start',
                'X-Goog-Upload-Header-Content-Length' => (string) filesize($path),
                'X-Goog-Upload-Header-Content-Type' => $mimeType,
            ])
            ->post(self::BASE_URL.'/upload/v1beta/files', ['file' => ['display_name' => basename($path)]]);
        $this->guard($start);

        $uploadUrl = $start->header('X-Goog-Upload-URL');
        if ($uploadUrl === '') {
            throw new RuntimeException('Gemini did not return an upload URL for the file.');
        }

        $done = $this->http(300)
            ->withHeaders(['X-Goog-Upload-Offset' => '0', 'X-Goog-Upload-Command' => 'upload, finalize'])
            ->withBody((string) file_get_contents($path), $mimeType)
            ->post($uploadUrl);
        $this->guard($done);

        $file = (array) $done->json('file');
        for ($i = 0; ($file['state'] ?? 'ACTIVE') === 'PROCESSING' && $i < 30; $i++) {
            Sleep::for(2)->seconds();
            $file = (array) $this->http(60)->get(self::BASE_URL.'/v1beta/'.$file['name'])->json();
        }

        if (($file['state'] ?? 'ACTIVE') !== 'ACTIVE' || empty($file['uri'])) {
            throw new RuntimeException('Gemini could not process the uploaded file ('.($file['state'] ?? 'no state').').');
        }

        return ['file_data' => ['mime_type' => $mimeType, 'file_uri' => $file['uri']]];
    }

    /**
     * Parse one Listening / Reading module (or one Reading passage, or only some question numbers).
     *
     * @param  array<int, array<string, mixed>>  $paper  request parts of the question paper (a PDF part, or a text part)
     * @param  array<int, array<string, mixed>>  $answerKey  request parts of the answer key ([] when none was uploaded)
     * @param  array<int, int>  $onlyNumbers  follow-up call: return only these question numbers
     * @return array<string, mixed> {"parts": [...], "answers": {"1": "..."}}
     */
    public function parseMockModule(string $module, array $paper, array $answerKey, string $scope, array $onlyNumbers = []): array
    {
        $parts = [['text' => "QUESTION PAPER ({$module}):"], ...$paper];
        if ($answerKey !== []) {
            $parts = [...$parts, ['text' => 'ANSWER KEY (may contain both Listening and Reading):'], ...$answerKey];
        }
        $parts[] = ['text' => $this->prompt($module, $scope, $answerKey !== [], $onlyNumbers)];

        $decoded = $this->generateJson($parts, self::moduleSchema());

        $decoded['answers'] = self::answersMap((array) ($decoded['answers'] ?? []));

        return $decoded;
    }

    /**
     * The schema returns answers as a list (JSON schema objects cannot have numeric keys); the normalizer wants a map.
     *
     * @param  array<int|string, mixed>  $list
     * @return array<string, string>
     */
    public static function answersMap(array $list): array
    {
        $answers = [];
        foreach ($list as $key => $entry) {
            if (is_array($entry) && isset($entry['number'])) {
                $answers[(string) (int) $entry['number']] = (string) ($entry['answer'] ?? '');
            } elseif (! is_array($entry)) {
                $answers[(string) $key] = (string) $entry;
            }
        }

        return $answers;
    }

    /**
     * Parse a Writing paper (Task 1 + Task 2). The response says where Task 1's picture is, so the
     * importer can cut it out of the PDF (MockTestPdfParser::parseWriting).
     *
     * @param  array<int, array<string, mixed>>  $paper  request parts of the question paper
     * @return array<string, mixed> {"tasks": [{number, page, minutes, min_words, prompt_html, visual_kind, visual_description, visual_box}]}
     */
    public function parseWritingPaper(array $paper): array
    {
        $prompt = ImportPrompts::writing();

        $decoded = $this->generateJson([['text' => 'QUESTION PAPER (Writing):'], ...$paper, ['text' => $prompt]], self::writingSchema());

        if (! isset($decoded['tasks']) || ! is_array($decoded['tasks'])) {
            throw new RuntimeException('The AI response has no "tasks" list.');
        }

        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    public static function writingSchema(): array
    {
        $task = [
            'type' => 'OBJECT',
            'properties' => [
                'number' => ['type' => 'INTEGER'],
                'page' => ['type' => 'INTEGER'],
                'minutes' => ['type' => 'INTEGER'],
                'min_words' => ['type' => 'INTEGER'],
                'prompt_html' => ['type' => 'STRING'],
                'visual_kind' => ['type' => 'STRING', 'enum' => ['line_graph', 'bar_chart', 'pie_chart', 'table', 'map', 'process_diagram', 'mixed', 'letter', 'other', 'none']],
                'visual_description' => ['type' => 'STRING'],
                'visual_box' => ['type' => 'ARRAY', 'items' => ['type' => 'NUMBER']],
            ],
            'required' => ['number', 'page', 'minutes', 'min_words', 'prompt_html', 'visual_kind', 'visual_description', 'visual_box'],
            'propertyOrdering' => ['number', 'page', 'minutes', 'min_words', 'prompt_html', 'visual_kind', 'visual_description', 'visual_box'],
        ];

        return [
            'type' => 'OBJECT',
            'properties' => ['tasks' => ['type' => 'ARRAY', 'items' => $task]],
            'required' => ['tasks'],
        ];
    }

    /**
     * IELTS Writing evaluation; returns the JSON string EvaluateEssayJob expects (same contract as ClaudeService).
     */
    public function evaluateEssay(string $taskPrompt, string $questionText, string $essayText): string
    {
        $band = ['type' => 'NUMBER'];
        $schema = [
            'type' => 'OBJECT',
            'properties' => [
                'overall' => $band,
                'scores' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'task_response' => $band,
                        'coherence_cohesion' => $band,
                        'lexical_resource' => $band,
                        'grammatical_range_accuracy' => $band,
                    ],
                    'required' => ['task_response', 'coherence_cohesion', 'lexical_resource', 'grammatical_range_accuracy'],
                ],
                'feedback' => ['type' => 'STRING'],
            ],
            'required' => ['overall', 'scores', 'feedback'],
        ];

        $result = $this->generateJson(
            [$this->textPart(OpenAIService::essayPrompt($taskPrompt, $questionText, $essayText))],
            $schema,
            'You are an IELTS writing examiner. You must return your evaluation in the requested JSON structure.',
            null,
        );

        return (string) json_encode($result, JSON_UNESCAPED_UNICODE);
    }

    /**
     * Legacy "Import test from document" parser. Same contract as OpenAIService::parseTestDocument.
     *
     * @return array<string, mixed>
     */
    public function parseTestDocument(string $rawText): array
    {
        $nullableString = ['type' => 'STRING', 'nullable' => true];
        $option = [
            'type' => 'OBJECT',
            'properties' => ['textarea' => ['type' => 'STRING'], 'is_correct' => ['type' => 'BOOLEAN']],
            'required' => ['textarea', 'is_correct'],
        ];
        $question = [
            'type' => 'OBJECT',
            'properties' => [
                'textarea' => ['type' => 'STRING'],
                'answer_text' => $nullableString,
                'options' => ['type' => 'ARRAY', 'items' => $option],
            ],
            'required' => ['textarea', 'answer_text', 'options'],
        ];
        $section = [
            'type' => 'OBJECT',
            'properties' => [
                'textarea' => ['type' => 'STRING'],
                'question_type' => ['type' => 'STRING', 'enum' => ['multiple_choice', 'multiple_response', 'true_false', 'yes_no', 'fill_blank', 'matching', 'essay', 'complete_section', 'drag_and_drop']],
                'from_option' => $nullableString,
                'to_option' => $nullableString,
                'options' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                'questions' => ['type' => 'ARRAY', 'items' => $question],
            ],
            'required' => ['textarea', 'question_type', 'from_option', 'to_option', 'options', 'questions'],
        ];
        $schema = [
            'type' => 'OBJECT',
            'properties' => ['sections' => ['type' => 'ARRAY', 'items' => $section]],
            'required' => ['sections'],
        ];

        try {
            return $this->generateJson(
                [$this->textPart(OpenAIService::testDocumentPrompt($rawText))],
                $schema,
                'You are a precise IELTS parser. You must parse the raw text and return your output as structured JSON matching the database schema.',
            );
        } catch (\Exception $e) {
            return ['sections' => [], 'error' => $e->getMessage()];
        }
    }

    /**
     * One generateContent call with JSON output.
     *
     * @param  array<int, array<string, mixed>>  $parts
     * @param  array<string, mixed>|null  $schema
     * @return array<string, mixed>
     */
    public function generateJson(array $parts, ?array $schema = null, ?string $system = null, int|float|null $temperature = 0): array
    {
        $generationConfig = array_filter([
            'temperature' => $temperature,
            'responseMimeType' => 'application/json',
            'responseSchema' => $schema,
            'maxOutputTokens' => (int) config('services.gemini.import_max_tokens', 65536),
        ], fn ($v) => $v !== null);

        if ($thinking = config('services.gemini.import_thinking')) {
            $generationConfig['thinkingConfig'] = ['thinkingLevel' => (string) $thinking];
        }

        $payload = [
            'systemInstruction' => ['parts' => [['text' => $system ?? 'You are a meticulous IELTS test digitiser. You copy content faithfully from the attached documents and return only valid JSON in the requested schema.']]],
            'contents' => [['role' => 'user', 'parts' => $parts]],
            'generationConfig' => $generationConfig,
        ];

        try {
            $response = $this->http((int) config('services.gemini.import_timeout', 300))
                ->retry(self::RETRY_DELAYS, when: fn ($e) => $e instanceof ConnectionException
                    || ($e instanceof RequestException && $e->response->serverError()), throw: false)
                ->post(self::BASE_URL.'/v1beta/models/'.rawurlencode($this->model()).':generateContent', $payload);
        } catch (ConnectionException $e) {
            throw new RuntimeException('Could not reach Google Gemini: '.$e->getMessage(), 0, $e);
        }

        $this->guard($response);
        $this->recordUsage($response);

        if ($blocked = $response->json('promptFeedback.blockReason')) {
            throw new RuntimeException("Gemini refused the document ({$blocked}).");
        }

        $candidate = (array) $response->json('candidates.0');
        $finish = (string) ($candidate['finishReason'] ?? '');
        if ($finish === 'MAX_TOKENS') {
            throw new AiOutputTruncatedException('The AI response was cut off (too long). Split the PDF into smaller files.');
        }
        if ($candidate === [] || ($finish !== 'STOP' && $finish !== '')) {
            throw new RuntimeException('Gemini stopped without a result (finish reason: '.($finish ?: 'none').
                ($finish === 'RECITATION' ? ' — it refused to copy the text verbatim; try again or use the OpenAI provider' : '').').');
        }

        $text = '';
        foreach ((array) ($candidate['content']['parts'] ?? []) as $part) {
            if (is_array($part) && empty($part['thought']) && isset($part['text'])) {
                $text .= $part['text'];
            }
        }

        $text = preg_replace('/^\s*```(?:json)?\s*|\s*```\s*$/', '', $text);
        $decoded = json_decode((string) $text, true);
        if (! is_array($decoded)) {
            throw new RuntimeException('The AI did not return valid JSON.');
        }

        return $decoded;
    }

    /**
     * Token counts of a (billed) generateContent response -> ai_usage_logs. Thinking tokens are billed as output.
     */
    private function recordUsage(Response $response): void
    {
        $usage = (array) $response->json('usageMetadata');

        app(AiUsage::class)->record(
            'gemini',
            (string) ($response->json('modelVersion') ?: $this->model()),
            (int) ($usage['promptTokenCount'] ?? 0),
            (int) ($usage['candidatesTokenCount'] ?? 0) + (int) ($usage['thoughtsTokenCount'] ?? 0),
        );
    }

    /**
     * Error responses -> exceptions; 429 (and a 5xx that outlived the retries) can be retried later by the job.
     */
    private function guard(Response $response): void
    {
        if ($response->successful()) {
            return;
        }

        $status = $response->status();
        $message = (string) ($response->json('error.message') ?? '');
        $reason = (string) ($response->json('error.status') ?? '');

        if ($status === 429 || $reason === 'RESOURCE_EXHAUSTED') {
            throw new AiRateLimitException('Gemini quota or rate limit hit (429 RESOURCE_EXHAUSTED)'.($message !== '' ? ': '.mb_substr($message, 0, 300) : '.'), 'gemini', 429);
        }

        if ($response->serverError()) {
            throw new AiRateLimitException("Gemini is unavailable or overloaded ({$status})".($message !== '' ? ': '.mb_substr($message, 0, 300) : '.'), 'gemini', $status);
        }

        throw new RuntimeException("Gemini API error {$status}".($reason !== '' ? " {$reason}" : '').($message !== '' ? ': '.mb_substr($message, 0, 300) : '.'));
    }

    private function http(int $timeout): PendingRequest
    {
        return Http::withHeaders(['x-goog-api-key' => (string) config('services.gemini.key')])
            ->acceptJson()
            ->connectTimeout(30)
            ->timeout($timeout);
    }

    /**
     * @param  array<int, int>  $onlyNumbers
     */
    private function prompt(string $module, string $scope, bool $hasKey, array $onlyNumbers): string
    {
        return ImportPrompts::module($module, $scope, $hasKey, $onlyNumbers);
    }

    /**
     * Gemini responseSchema (OpenAPI subset) of a module response.
     *
     * @return array<string, mixed>
     */
    public static function moduleSchema(): array
    {
        $strings = ['type' => 'ARRAY', 'items' => ['type' => 'STRING']];

        $question = [
            'type' => 'OBJECT',
            'properties' => [
                'numbers' => ['type' => 'ARRAY', 'items' => ['type' => 'INTEGER']],
                'text' => ['type' => 'STRING'],
                'options' => $strings,
            ],
            'required' => ['numbers', 'text', 'options'],
            'propertyOrdering' => ['numbers', 'text', 'options'],
        ];

        $section = [
            'type' => 'OBJECT',
            'properties' => [
                'question_type' => ['type' => 'STRING', 'enum' => self::QUESTION_TYPES],
                'instructions_html' => ['type' => 'STRING'],
                'content_html' => ['type' => 'STRING'],
                'from_option' => ['type' => 'STRING', 'nullable' => true],
                'to_option' => ['type' => 'STRING', 'nullable' => true],
                'options' => $strings,
                'questions' => ['type' => 'ARRAY', 'items' => $question],
            ],
            'required' => ['question_type', 'instructions_html', 'content_html', 'options', 'questions'],
            'propertyOrdering' => ['question_type', 'instructions_html', 'content_html', 'from_option', 'to_option', 'options', 'questions'],
        ];

        $part = [
            'type' => 'OBJECT',
            'properties' => [
                'name' => ['type' => 'STRING'],
                'passage_html' => ['type' => 'STRING'],
                'sections' => ['type' => 'ARRAY', 'items' => $section],
            ],
            'required' => ['name', 'passage_html', 'sections'],
            'propertyOrdering' => ['name', 'passage_html', 'sections'],
        ];

        return [
            'type' => 'OBJECT',
            'properties' => [
                'answers' => ['type' => 'ARRAY', 'items' => [
                    'type' => 'OBJECT',
                    'properties' => ['number' => ['type' => 'INTEGER'], 'answer' => ['type' => 'STRING']],
                    'required' => ['number', 'answer'],
                    'propertyOrdering' => ['number', 'answer'],
                ]],
                'parts' => ['type' => 'ARRAY', 'items' => $part],
            ],
            'required' => ['answers', 'parts'],
            'propertyOrdering' => ['answers', 'parts'],
        ];
    }
}
