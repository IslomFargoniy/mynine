<?php

namespace App\Services;

/**
 * Which service does the text jobs (Writing evaluation, test document parser): Claude, Gemini or OpenAI
 * (Settings → AI, else config services.ai.provider; see AiSettings).
 */
class AiProvider
{
    public static function name(): string
    {
        return \App\Support\AiSettings::textProvider();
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
