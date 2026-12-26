<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
    ],
    'github' => [
        'client_id' => env('GITHUB_CLIENT_ID'),
        'client_secret' => env('GITHUB_CLIENT_SECRET'),
        'redirect' => env('GITHUB_REDIRECT_URL'),
    ],
    'openai' => [
        'key' => env('OPENAI_API_KEY'),
        // Mock Bank "Import from PDF" (App\Services\OpenAIService::parseMockModule)
        'import_model' => env('OPENAI_IMPORT_MODEL', 'gpt-4o'),
        'import_timeout' => (int) env('OPENAI_IMPORT_TIMEOUT', 300),
    ],
    'gemini' => [
        'key' => env('GEMINI_API_KEY'),
        // Mock Bank "Import from PDF" reads the PDFs natively (App\Services\GeminiService::parseMockModule)
        'import_model' => env('GEMINI_IMPORT_MODEL', 'gemini-3.5-flash'),
        'import_timeout' => (int) env('GEMINI_IMPORT_TIMEOUT', 300),
        'import_max_tokens' => (int) env('GEMINI_IMPORT_MAX_TOKENS', 65536),
        // Optional thinking level for Gemini 3 models ("minimal", "low", "medium", "high"); empty = model default
        'import_thinking' => env('GEMINI_IMPORT_THINKING'),
    ],
    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        // App\Services\ClaudeService: PDF import, Writing evaluation, test document parser
        'model' => env('ANTHROPIC_MODEL', 'claude-sonnet-5-5'),
        'timeout' => (float) env('ANTHROPIC_TIMEOUT', 600),
        'import_max_tokens' => (int) env('ANTHROPIC_IMPORT_MAX_TOKENS', 64000),
        // low | medium | high | xhigh | max ("" = model default)
        'import_effort' => env('ANTHROPIC_IMPORT_EFFORT', 'medium'),
        'essay_max_tokens' => (int) env('ANTHROPIC_ESSAY_MAX_TOKENS', 16000),
        'essay_effort' => env('ANTHROPIC_ESSAY_EFFORT', 'medium'),
    ],
    'ai' => [
        // Writing evaluation + test document parser: "claude", "gemini" or "openai"
        'provider' => env('AI_PROVIDER', env('ANTHROPIC_API_KEY') ? 'claude' : 'openai'),
    ],
    'health' => [
        // health:check (hourly) mails the SuperAdmin when the server PHP tuning was reset; "" = skip the check
        'fpm_pool_file' => env('HEALTH_FPM_POOL_FILE', '/opt/php83/etc/php-fpm.d/mynine.uz.conf'),
        'min_fpm_children' => (int) env('HEALTH_MIN_FPM_CHILDREN', 6),
        'opcache_ini' => env('HEALTH_OPCACHE_INI', '/opt/php83/conf.d/opcache.ini'),
        'min_opcache_mb' => (int) env('HEALTH_MIN_OPCACHE_MB', 256),
    ],
    'mock_import' => [
        // "claude" / "gemini" (PDF read directly) or "openai" (text extracted with smalot/pdfparser, then gpt-4o)
        'provider' => env('MOCK_IMPORT_PROVIDER', env('ANTHROPIC_API_KEY') ? 'claude' : (env('GEMINI_API_KEY') ? 'gemini' : 'openai')),
        // Ghostscript renders a Writing Task 1 page when its chart is drawn as vectors (no embedded image).
        'ghostscript' => env('GHOSTSCRIPT_BINARY', 'gs'),
    ],
    'telegram' => [
        // Legacy bot that only redirects users to @MynineUzBot
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        // Main bot: WebApp login, Login Widget, result delivery
        'mynine_bot_token' => env('MynineUzBot_TOKEN'),
        'mynine_bot_username' => env('MynineUzBot_USERNAME', 'MynineUzBot'),
        // secret_token given to setWebhook; checked on every webhook request (empty: not checked)
        'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
    ],

];
