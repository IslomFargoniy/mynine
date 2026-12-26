<?php

namespace App\Services;

/**
 * Which service does the text jobs (Writing evaluation, test document parser): Claude, Gemini or OpenAI
 * (config services.ai.provider; default Claude when ANTHROPIC_API_KEY is set).
 */
class AiProvider
{
    public static function name(): string
    {
        $provider = config('services.ai.provider');

        return in_array($provider, ['claude', 'gemini'], true) ? $provider : 'openai';
    }

    public static function text(): ClaudeService|GeminiService|OpenAIService
    {
        return match (self::name()) {
            'claude' => app(ClaudeService::class),
            'gemini' => app(GeminiService::class),
            default => app(OpenAIService::class),
        };
    }
}
