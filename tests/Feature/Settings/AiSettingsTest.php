<?php

use App\Models\Setting;
use App\Services\AiProvider;
use App\Services\ClaudeService;
use App\Services\GeminiService;
use App\Services\Import\MockTestPdfParser;
use App\Services\OpenAIService;
use App\Support\AiSettings;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'services.ai.provider' => 'claude',
        'services.mock_import.provider' => 'claude',
        'services.anthropic.key' => 'env-anthropic-key',
        'services.openai.key' => '',
        'services.gemini.key' => '',
    ]);
});

test('only the SuperAdmin can open and save Settings → AI', function () {
    $admin = makeUser('Admin');

    $this->actingAs($admin)->get('/settings/ai')->assertForbidden();
    $this->actingAs($admin)->put('/settings/ai', ['text_provider' => 'openai', 'import_provider' => 'openai'])->assertForbidden();
    $this->actingAs($admin)->postJson('/settings/ai/test', ['provider' => 'openai'])->assertForbidden();

    expect(AiProvider::name())->toBe('claude');
});

test('the page shows providers and masked keys, never the key itself', function () {
    AiSettings::save(['keys' => ['openai' => 'sk-secret-openai-1234']]);

    $this->actingAs(makeSuperAdmin())->get('/settings/ai')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('settings/ai')
            ->where('textProvider', 'claude')
            ->where('providers.openai.source', 'settings')
            ->where('providers.openai.hint', '…1234')
            ->where('providers.claude.source', 'env')
            ->where('providers.gemini.source', null))
        ->assertDontSee('sk-secret-openai-1234');
});

test('saving switches the providers and stores keys encrypted; they override .env', function () {
    $this->actingAs(makeSuperAdmin())->put('/settings/ai', [
        'text_provider' => 'openai',
        'import_provider' => 'gemini',
        'keys' => ['openai' => ' sk-new-openai ', 'gemini' => 'AIza-gemini', 'claude' => ''],
    ])->assertRedirect('/settings/ai');

    expect(AiProvider::name())->toBe('openai')
        ->and(AiProvider::text())->toBeInstanceOf(OpenAIService::class)
        ->and(MockTestPdfParser::provider())->toBe('gemini')
        ->and(AiSettings::key('openai'))->toBe('sk-new-openai')
        ->and(AiSettings::key('gemini'))->toBe('AIza-gemini')
        ->and(GeminiService::configured())->toBeTrue()
        // empty field: the .env key stays
        ->and(AiSettings::key('claude'))->toBe('env-anthropic-key')
        ->and(Setting::get('ai_key_openai'))->not->toContain('sk-new-openai');
});

test('an empty field keeps the saved key; "clear" falls back to .env', function () {
    $superAdmin = makeSuperAdmin();
    AiSettings::save(['keys' => ['claude' => 'saved-anthropic-key']]);

    $this->actingAs($superAdmin)->put('/settings/ai', [
        'text_provider' => 'claude', 'import_provider' => 'claude', 'keys' => ['claude' => ''],
    ]);
    expect(AiSettings::key('claude'))->toBe('saved-anthropic-key');

    $this->actingAs($superAdmin)->put('/settings/ai', [
        'text_provider' => 'claude', 'import_provider' => 'claude', 'clear' => ['claude'],
    ]);
    expect(AiSettings::key('claude'))->toBe('env-anthropic-key')
        ->and(ClaudeService::configured())->toBeTrue();
});

test('an unknown provider is rejected', function () {
    $this->actingAs(makeSuperAdmin())->put('/settings/ai', ['text_provider' => 'llama', 'import_provider' => 'claude'])
        ->assertSessionHasErrors('text_provider');

    expect(AiProvider::name())->toBe('claude');
});

test('"Test" sends a one-token request with the saved key and reports the provider error', function () {
    AiSettings::save(['keys' => ['gemini' => 'AIza-gemini']]);
    Http::fake([
        'generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'Your prepayment credits are depleted.']], 429),
        'api.openai.com/*' => Http::response(['choices' => []]),
    ]);
    $superAdmin = makeSuperAdmin();

    $this->actingAs($superAdmin)->postJson('/settings/ai/test', ['provider' => 'gemini'])
        ->assertOk()->assertJson(['ok' => false, 'message' => '429: Your prepayment credits are depleted.']);
    Http::assertSent(fn (Request $r) => $r->hasHeader('x-goog-api-key', 'AIza-gemini'));

    // OpenAI has no key at all
    $this->actingAs($superAdmin)->postJson('/settings/ai/test', ['provider' => 'openai'])
        ->assertJson(['ok' => false]);

    // a key typed but not saved yet is tested as is
    $this->actingAs($superAdmin)->postJson('/settings/ai/test', ['provider' => 'openai', 'key' => 'sk-typed'])
        ->assertJson(['ok' => true]);
    Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer sk-typed'));
    expect(AiSettings::keySource('openai'))->toBeNull();

    AiSettings::save(['keys' => ['openai' => 'sk-ok']]);
    $this->actingAs($superAdmin)->postJson('/settings/ai/test', ['provider' => 'openai'])
        ->assertJson(['ok' => true]);
});
