<?php

namespace App\Services;

use Anthropic\Beta\Messages\BetaMessage;
use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\InternalServerException;
use Anthropic\Core\Exceptions\RateLimitException;
use Anthropic\Lib\Streaming\MessageAccumulator;
use App\Services\Import\AiOutputTruncatedException;
use App\Services\Import\AiRateLimitException;
use App\Services\Import\ImportPrompts;
use App\Support\AiUsage;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Anthropic Claude for every AI job of the platform:
 *  - Mock Bank "Import from PDF": the question paper and the answer key go to the model as PDF documents,
 *    so it sees the real layout (same prompts and JSON shape as GeminiService, see ImportPrompts);
 *  - Writing evaluation (same JSON as OpenAIService::evaluateEssay);
 *  - the legacy test document parser (same JSON as OpenAIService::parseTestDocument).
 *
 * Answers are constrained to a JSON schema (structured outputs) and streamed, so long imports do not hit
 * HTTP timeouts. Every call is recorded in ai_usage_logs (App\Support\AiUsage).
 */
class ClaudeService
{
    /** Raw PDF bytes we send inline (base64 grows 4/3; the API takes 32 MB per request). */
    public const INLINE_LIMIT = 22 * 1024 * 1024;

    /** Server-side fallback when the model declines a request (another Claude model answers instead). */
    public const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    /** Cache key set while the account has no credit (read by the hourly health:check, which mails the owner). */
    public const BILLING_ERROR_KEY = 'claude:billing-error';

    private ?Client $client = null;

    public static function configured(): bool
    {
        return trim((string) config('services.anthropic.key')) !== '';
    }

    /** Tests: a client with a faked transport. */
    public function usingClient(Client $client): static
    {
        $this->client = $client;

        return $this;
    }

    public function model(): string
    {
        return (string) config('services.anthropic.model', 'claude-sonnet-5-5');
    }

    /**
     * Content block for a PDF file.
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
            throw new RuntimeException('The PDF is larger than 22 MB. Split it into smaller files (for example one per module).');
        }

        return [
            'type' => 'document',
            'source' => ['type' => 'base64', 'media_type' => $mimeType, 'data' => base64_encode((string) file_get_contents($path))],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function textPart(string $text): array
    {
        return ['type' => 'text', 'text' => $text];
    }

    /**
     * Parse one Listening / Reading module (or one Reading passage, or only some question numbers).
     * Same contract as GeminiService::parseMockModule.
     *
     * @param  array<int, array<string, mixed>>  $paper
     * @param  array<int, array<string, mixed>>  $answerKey
     * @param  array<int, int>  $onlyNumbers
     * @return array<string, mixed>
     */
    public function parseMockModule(string $module, array $paper, array $answerKey, string $scope, array $onlyNumbers = []): array
    {
        $content = [$this->textPart("QUESTION PAPER ({$module}):"), ...$paper];
        if ($answerKey !== []) {
            $content = [...$content, $this->textPart('ANSWER KEY (may contain both Listening and Reading):'), ...$answerKey];
        }
        $content[] = $this->textPart(ImportPrompts::module($module, $scope, $answerKey !== [], $onlyNumbers));

        $decoded = $this->importJson($content, self::jsonSchema(GeminiService::moduleSchema()));
        $decoded['answers'] = GeminiService::answersMap((array) ($decoded['answers'] ?? []));

        return $decoded;
    }

    /**
     * Writing paper (Task 1 + Task 2). Same contract as GeminiService::parseWritingPaper.
     *
     * @param  array<int, array<string, mixed>>  $paper
     * @return array<string, mixed>
     */
    public function parseWritingPaper(array $paper): array
    {
        $content = [$this->textPart('QUESTION PAPER (Writing):'), ...$paper, $this->textPart(ImportPrompts::writing())];
        $decoded = $this->importJson($content, self::jsonSchema(GeminiService::writingSchema()));

        if (! isset($decoded['tasks']) || ! is_array($decoded['tasks'])) {
            throw new RuntimeException('The AI response has no "tasks" list.');
        }

        return $decoded;
    }

    /**
     * IELTS Writing evaluation; returns the JSON string EvaluateEssayJob expects.
     */
    public function evaluateEssay(string $taskPrompt, string $questionText, string $essayText): string
    {
        $band = ['type' => 'number'];
        $schema = [
            'type' => 'object',
            'properties' => [
                'overall' => $band,
                'scores' => [
                    'type' => 'object',
                    'properties' => [
                        'task_response' => $band,
                        'coherence_cohesion' => $band,
                        'lexical_resource' => $band,
                        'grammatical_range_accuracy' => $band,
                    ],
                    'required' => ['task_response', 'coherence_cohesion', 'lexical_resource', 'grammatical_range_accuracy'],
                    'additionalProperties' => false,
                ],
                'feedback' => ['type' => 'string'],
            ],
            'required' => ['overall', 'scores', 'feedback'],
            'additionalProperties' => false,
        ];

        $message = $this->send(
            'You are an IELTS writing examiner. You must return your evaluation in the requested JSON structure.',
            [$this->textPart(OpenAIService::essayPrompt($taskPrompt, $questionText, $essayText))],
            $schema,
            (int) config('services.anthropic.essay_max_tokens', 16000),
            (string) config('services.anthropic.essay_effort', 'medium'),
        );

        return $this->text($message);
    }

    /**
     * Legacy "Import test from document" parser. Same contract as OpenAIService::parseTestDocument.
     *
     * @return array<string, mixed>
     */
    public function parseTestDocument(string $rawText): array
    {
        $nullableString = ['type' => ['string', 'null']];
        $option = [
            'type' => 'object',
            'properties' => ['textarea' => ['type' => 'string'], 'is_correct' => ['type' => 'boolean']],
            'required' => ['textarea', 'is_correct'],
            'additionalProperties' => false,
        ];
        $question = [
            'type' => 'object',
            'properties' => [
                'textarea' => ['type' => 'string'],
                'answer_text' => $nullableString,
                'options' => ['type' => 'array', 'items' => $option],
            ],
            'required' => ['textarea', 'answer_text', 'options'],
            'additionalProperties' => false,
        ];
        $section = [
            'type' => 'object',
            'properties' => [
                'textarea' => ['type' => 'string'],
                'question_type' => ['type' => 'string', 'enum' => ['multiple_choice', 'multiple_response', 'true_false', 'yes_no', 'fill_blank', 'matching', 'essay', 'complete_section', 'drag_and_drop']],
                'from_option' => $nullableString,
                'to_option' => $nullableString,
                'options' => ['type' => 'array', 'items' => ['type' => 'string']],
                'questions' => ['type' => 'array', 'items' => $question],
            ],
            'required' => ['textarea', 'question_type', 'from_option', 'to_option', 'options', 'questions'],
            'additionalProperties' => false,
        ];
        $schema = [
            'type' => 'object',
            'properties' => ['sections' => ['type' => 'array', 'items' => $section]],
            'required' => ['sections'],
            'additionalProperties' => false,
        ];

        try {
            $message = $this->send(
                'You are a precise IELTS parser. You must parse the raw text and return your output as structured JSON matching the database schema.',
                [$this->textPart(OpenAIService::testDocumentPrompt($rawText))],
                $schema,
                (int) config('services.anthropic.import_max_tokens', 64000),
                (string) config('services.anthropic.import_effort', 'medium'),
            );

            return json_decode($this->text($message), true) ?? ['sections' => []];
        } catch (\Exception $e) {
            return ['sections' => [], 'error' => $e->getMessage()];
        }
    }

    /**
     * One import call: the documents + instructions -> decoded JSON in the given schema.
     *
     * @param  array<int, array<string, mixed>>  $content
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    public function importJson(array $content, array $schema): array
    {
        $message = $this->send(
            'You are a meticulous IELTS test digitiser. You copy content faithfully from the attached documents and return only valid JSON in the requested schema.',
            $content,
            $schema,
            (int) config('services.anthropic.import_max_tokens', 64000),
            (string) config('services.anthropic.import_effort', 'medium'),
        );

        $decoded = json_decode($this->text($message), true);
        if (! is_array($decoded)) {
            throw new RuntimeException('The AI did not return valid JSON.');
        }

        return $decoded;
    }

    /**
     * Streamed Messages call with a JSON schema output; errors become the importer's exceptions.
     *
     * @param  array<int, array<string, mixed>>  $content
     * @param  array<string, mixed>  $schema
     */
    private function send(string $system, array $content, array $schema, int $maxTokens, string $effort): BetaMessage
    {
        $outputConfig = ['format' => ['type' => 'json_schema', 'schema' => $schema]];
        if ($effort !== '') {
            $outputConfig['effort'] = $effort;
        }

        try {
            $stream = $this->client()->beta->messages->createStream(
                model: $this->model(),
                maxTokens: $maxTokens,
                system: $system,
                messages: [['role' => 'user', 'content' => $content]],
                outputConfig: $outputConfig,
                fallbacks: 'default',
                betas: [self::FALLBACK_BETA],
            );

            $accumulator = MessageAccumulator::forBetaMessages();
            foreach ($stream as $event) {
                $accumulator->accumulate($event);
            }
            /** @var BetaMessage $message */
            $message = $accumulator->message();
        } catch (RateLimitException $e) {
            throw new AiRateLimitException('Claude rate limit hit (429): '.mb_substr($e->getMessage(), 0, 300), 'claude', 429);
        } catch (InternalServerException $e) {
            throw new AiRateLimitException('Claude is overloaded or unavailable: '.mb_substr($e->getMessage(), 0, 300), 'claude', 529);
        } catch (APIStatusException $e) {
            if ($e->status === 402 || preg_match('/credit balance|billing|spend limit/i', $e->getMessage())) {
                Cache::put(self::BILLING_ERROR_KEY, mb_substr($e->getMessage(), 0, 300), now()->addDay());
            }
            throw new RuntimeException('Claude API error: '.mb_substr($e->getMessage(), 0, 300), 0, $e);
        } catch (APIConnectionException $e) {
            throw new RuntimeException('Could not reach Claude: '.$e->getMessage(), 0, $e);
        }

        Cache::forget(self::BILLING_ERROR_KEY);

        app(AiUsage::class)->record(
            'claude',
            $message->model !== '' ? $message->model : $this->model(),
            $message->usage->inputTokens + (int) $message->usage->cacheReadInputTokens + (int) $message->usage->cacheCreationInputTokens,
            $message->usage->outputTokens,
        );

        $stop = $message->stopReason;
        if ($stop === 'max_tokens') {
            throw new AiOutputTruncatedException('The AI response was cut off (too long). Split the PDF into smaller files.');
        }
        if ($stop === 'refusal') {
            throw new RuntimeException('Claude declined the document'.($message->stopDetails?->category ? ' ('.$message->stopDetails->category.')' : '').'.');
        }
        if ($stop !== 'end_turn' && $stop !== null) {
            throw new RuntimeException("Claude stopped without a result (stop reason: {$stop}).");
        }

        return $message;
    }

    private function text(BetaMessage $message): string
    {
        $text = '';
        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $text .= $block->text;
            }
        }

        return $text;
    }

    private function client(): Client
    {
        if ($this->client !== null) {
            return $this->client;
        }
        if (! self::configured()) {
            throw new RuntimeException('Claude is not configured: set ANTHROPIC_API_KEY.');
        }

        return $this->client = new Client(
            apiKey: (string) config('services.anthropic.key'),
            requestOptions: [
                'timeout' => (float) config('services.anthropic.timeout', 600),
                'streamIdleTimeout' => 300.0,
                'maxRetries' => 3,
            ],
        );
    }

    /**
     * Gemini responseSchema (OpenAPI subset, upper-case types) -> JSON Schema for structured outputs.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    public static function jsonSchema(array $schema): array
    {
        $out = [];
        $type = strtolower((string) ($schema['type'] ?? ''));
        if ($type !== '') {
            $out['type'] = ! empty($schema['nullable']) ? [$type, 'null'] : $type;
        }
        if (isset($schema['enum'])) {
            $out['enum'] = $schema['enum'];
        }
        if (isset($schema['items'])) {
            $out['items'] = self::jsonSchema($schema['items']);
        }
        if (isset($schema['properties'])) {
            $out['properties'] = array_map(fn ($p) => self::jsonSchema($p), $schema['properties']);
            $out['required'] = array_values($schema['required'] ?? []);
            $out['additionalProperties'] = false;
        }

        return $out;
    }
}
