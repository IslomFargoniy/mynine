<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Services\ClaudeService;
use App\Support\AiSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Settings → AI (SuperAdmin): which provider does Writing evaluation / the test parser and the Mock Bank
 * import, and the API key of each provider. Keys are write-only: the page only sees a masked hint.
 */
class AiSettingsController extends Controller
{
    public function edit(): Response
    {
        $providers = [];
        foreach (AiSettings::PROVIDERS as $provider) {
            $providers[$provider] = [
                'source' => AiSettings::keySource($provider),
                'hint' => AiSettings::keyHint($provider),
            ];
        }

        return Inertia::render('settings/ai', [
            'textProvider' => AiSettings::textProvider(),
            'importProvider' => AiSettings::importProvider(),
            'providers' => $providers,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'text_provider' => ['required', Rule::in(AiSettings::PROVIDERS)],
            'import_provider' => ['required', Rule::in(AiSettings::PROVIDERS)],
            'keys' => ['array'],
            'keys.*' => ['nullable', 'string', 'max:500'],
            'clear' => ['array'],
            'clear.*' => [Rule::in(AiSettings::PROVIDERS)],
        ]);

        AiSettings::save([
            'text_provider' => $validated['text_provider'],
            'import_provider' => $validated['import_provider'],
            'keys' => array_intersect_key($validated['keys'] ?? [], array_flip(AiSettings::PROVIDERS)),
            'clear' => $validated['clear'] ?? [],
        ]);

        return to_route('ai-settings.edit');
    }

    /**
     * A one-token request with the typed (or saved) key: shows whether the key works and the account has credit.
     */
    public function test(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'provider' => ['required', Rule::in(AiSettings::PROVIDERS)],
            'key' => ['nullable', 'string', 'max:500'],
        ]);
        $provider = $validated['provider'];
        // A key typed in the field but not saved yet is tested as is; otherwise the saved / .env one.
        $key = trim((string) ($validated['key'] ?? '')) ?: AiSettings::key($provider);
        if ($key === '') {
            return response()->json(['ok' => false, 'message' => 'No API key.']);
        }

        try {
            $response = match ($provider) {
                'openai' => Http::withToken($key)->timeout(30)->post('https://api.openai.com/v1/chat/completions', [
                    'model' => 'gpt-4o-mini',
                    'max_tokens' => 1,
                    'messages' => [['role' => 'user', 'content' => 'Hi']],
                ]),
                'claude' => Http::withHeaders(['x-api-key' => $key, 'anthropic-version' => '2023-06-01'])
                    ->timeout(30)->post('https://api.anthropic.com/v1/messages', [
                        'model' => app(ClaudeService::class)->model(),
                        'max_tokens' => 1,
                        'messages' => [['role' => 'user', 'content' => 'Hi']],
                    ]),
                'gemini' => Http::withHeaders(['x-goog-api-key' => $key])->timeout(60)->post(
                    'https://generativelanguage.googleapis.com/v1beta/models/'.config('services.gemini.import_model', 'gemini-3.5-flash').':generateContent',
                    ['contents' => [['parts' => [['text' => 'Hi']]]], 'generationConfig' => ['maxOutputTokens' => 16]],
                ),
            };
        } catch (Throwable $e) {
            return response()->json(['ok' => false, 'message' => mb_substr($e->getMessage(), 0, 300)]);
        }

        if ($response->successful()) {
            if ($provider === 'claude') {
                cache()->forget(ClaudeService::BILLING_ERROR_KEY);
            }

            return response()->json(['ok' => true, 'message' => 'OK']);
        }

        $message = $response->json('error.message') ?? $response->json('0.error.message') ?? $response->body();

        return response()->json([
            'ok' => false,
            'message' => $response->status().': '.mb_substr((string) $message, 0, 300),
        ]);
    }
}
