<?php

namespace App\Services;

/**
 * Which service does the text jobs (Writing evaluation, test document parser): Claude or OpenAI
 * (config services.ai.provider, default Claude when ANTHROPIC_API_KEY is set).
 */
class AiProvider
{
    public static function name(): string
    {
        return config('services.ai.provider') === 'claude' ? 'claude' : 'openai';
    }

    public static function text(): ClaudeService|OpenAIService
    {
        return self::name() === 'claude' ? app(ClaudeService::class) : app(OpenAIService::class);
    }
}
