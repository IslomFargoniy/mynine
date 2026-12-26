<?php

namespace App\Support;

use App\Models\Setting;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * AI provider choice and API keys set by the SuperAdmin on Settings → AI. A value saved there wins over the
 * .env one (config/services.php); an empty one falls back to .env. Keys are stored encrypted (APP_KEY) in the
 * settings table and never sent back to the browser, only a masked hint.
 */
class AiSettings
{
    public const PROVIDERS = ['claude', 'gemini', 'openai'];

    /** provider => [settings key of its API key, config path of the .env key] */
    public const KEYS = [
        'openai' => ['ai_key_openai', 'services.openai.key'],
        'claude' => ['ai_key_anthropic', 'services.anthropic.key'],
        'gemini' => ['ai_key_gemini', 'services.gemini.key'],
    ];

    public const TEXT_PROVIDER = 'ai_provider';

    public const IMPORT_PROVIDER = 'ai_mock_import_provider';

    private const CACHE_KEY = 'ai-settings:v1';

    /** Writing evaluation + test document parser. */
    public static function textProvider(): string
    {
        return self::normalize(self::stored(self::TEXT_PROVIDER) ?? config('services.ai.provider'));
    }

    /** Mock Bank PDF import. */
    public static function importProvider(): string
    {
        return self::normalize(self::stored(self::IMPORT_PROVIDER) ?? config('services.mock_import.provider'));
    }

    /** API key of a provider: the one saved on Settings → AI, else the .env one. */
    public static function key(string $provider): string
    {
        [$settingKey, $configPath] = self::KEYS[$provider];
        $stored = self::stored($settingKey);
        if ($stored !== null && $stored !== '') {
            try {
                return Crypt::decryptString($stored);
            } catch (DecryptException) {
                // APP_KEY changed: fall back to .env.
            }
        }

        return trim((string) config($configPath));
    }

    /** Where a provider's key comes from: "settings", "env" or null (none). */
    public static function keySource(string $provider): ?string
    {
        $stored = self::stored(self::KEYS[$provider][0]);
        if ($stored !== null && $stored !== '') {
            return 'settings';
        }

        return trim((string) config(self::KEYS[$provider][1])) !== '' ? 'env' : null;
    }

    /** "…abcd" for the UI; never the key itself. */
    public static function keyHint(string $provider): ?string
    {
        $key = self::key($provider);

        return $key === '' ? null : '…'.mb_substr($key, -4);
    }

    /**
     * @param  array{text_provider?: ?string, import_provider?: ?string, keys?: array<string, ?string>, clear?: array<int, string>}  $data
     */
    public static function save(array $data): void
    {
        if (array_key_exists('text_provider', $data)) {
            Setting::set(self::TEXT_PROVIDER, $data['text_provider'] ? self::normalize($data['text_provider']) : null);
        }
        if (array_key_exists('import_provider', $data)) {
            Setting::set(self::IMPORT_PROVIDER, $data['import_provider'] ? self::normalize($data['import_provider']) : null);
        }
        foreach ($data['clear'] ?? [] as $provider) {
            if (isset(self::KEYS[$provider])) {
                Setting::set(self::KEYS[$provider][0], null);
            }
        }
        foreach ($data['keys'] ?? [] as $provider => $key) {
            $key = trim((string) $key);
            if ($key !== '' && isset(self::KEYS[$provider])) {
                Setting::set(self::KEYS[$provider][0], Crypt::encryptString($key));
            }
        }

        self::flush();
    }

    public static function flush(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    private static function normalize(mixed $provider): string
    {
        return in_array($provider, ['claude', 'gemini'], true) ? $provider : 'openai';
    }

    private static function stored(string $key): ?string
    {
        try {
            $values = Cache::rememberForever(self::CACHE_KEY, fn () => Setting::query()
                ->whereIn('key', [self::TEXT_PROVIDER, self::IMPORT_PROVIDER, ...array_column(self::KEYS, 0)])
                ->pluck('value', 'key')
                ->all());
        } catch (Throwable) {
            return null; // no database yet (install, build): .env only
        }

        $value = $values[$key] ?? null;

        return $value === null || $value === '' ? null : $value;
    }
}
