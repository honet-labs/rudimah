<?php

return [
    'name' => env('APP_NAME', 'RUDIMAH'),
    'tagline' => 'Ruang Digital Manajemen Harian',
    'locale' => 'id_ID',
    'timezone' => env('APP_TIMEZONE', 'Asia/Jakarta'),

    'modules' => [
        'pekan' => [
            'key' => 'pekan',
            'slug' => 'pekan',
            'name' => 'PEKAN',
            'description' => 'Pengelolaan keuangan harian, transaksi, dan anggaran',
            'enabled' => true,
        ],
        'app1' => [
            'key' => 'app1',
            'slug' => 'app1',
            'name' => 'Catatan Harian',
            'description' => 'Log harian dan agenda tugas',
            'enabled' => false,
        ],
        'app2' => [
            'key' => 'app2',
            'slug' => 'app2',
            'name' => 'Inventaris Rumah',
            'description' => 'Pencatatan aset dan garansi barang',
            'enabled' => false,
        ],
    ],

    'mfa' => [
        'privileged_roles' => ['owner', 'admin'],
        'required_methods' => ['passkey', 'totp'],
        'allowed_low_assurance_channels' => ['email', 'whatsapp', 'telegram'],
        'otp_ttl_seconds' => 300,
        'otp_resend_cooldown_seconds' => 60,
        'max_attempts' => 5,
    ],

    'ai' => [
        // Daftar transaksi panjang butuh keluaran lebih besar dari 2048 token.
        'max_output_tokens' => (int) env('AI_MAX_OUTPUT_TOKENS', 8192),
        'default_provider' => env('AI_DEFAULT_PROVIDER', 'gemini'),
        'gemini_key' => env('GEMINI_API_KEY', ''),
        'gemini_endpoint' => env('GEMINI_API_ENDPOINT', 'https://generativelanguage.googleapis.com'),
        'gemini_model' => env('GEMINI_MODEL', 'gemini-1.5-flash'),
        'openai_key' => env('OPENAI_API_KEY', ''),
        'openai_endpoint' => env('OPENAI_API_ENDPOINT', 'https://api.openai.com/v1'),
        'openai_model' => env('OPENAI_MODEL', 'gpt-4o-mini'),
        'claude_key' => env('CLAUDE_API_KEY', ''),
        'claude_endpoint' => env('CLAUDE_API_ENDPOINT', 'https://api.anthropic.com/v1'),
        'claude_model' => env('CLAUDE_MODEL', 'claude-3-5-sonnet-20241022'),
        'ninerouter_key' => env('NINEROUTER_API_KEY', ''),
        'ninerouter_endpoint' => env('NINEROUTER_API_ENDPOINT', 'https://api.9router.com/v1'),
        'ninerouter_model' => env('NINEROUTER_MODEL', 'high-models-agent'),
        'hermes_key' => env('HERMES_API_KEY', ''),
        'hermes_endpoint' => env('HERMES_API_ENDPOINT', 'http://localhost:11434/v1'),
        'hermes_model' => env('HERMES_MODEL', 'hermes-3-llama-3.1-8b'),
        'openclaw_key' => env('OPENCLAW_API_KEY', ''),
        'openclaw_endpoint' => env('OPENCLAW_API_ENDPOINT', 'http://localhost:8080/v1'),
        'openclaw_model' => env('OPENCLAW_MODEL', 'openclaw-agent-v1'),
        'enforce_strict_tenant_isolation' => true,
    ],

    'ocr' => [
        'provider' => env('OCR_PROVIDER', env('AI_DEFAULT_PROVIDER', 'gemini')),
        'model' => env('OCR_MODEL', ''),
        'max_file_size_bytes' => 10 * 1024 * 1024,
        'allowed_mimes' => ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'],
        'auto_commit' => false,
    ],

    'notifications' => [
        'mail' => [
            'enabled' => !empty(env('MAIL_HOST')) && env('MAIL_MAILER', 'smtp') !== 'log',
            'host' => env('MAIL_HOST', ''),
            'port' => (int) env('MAIL_PORT', 587),
            'from_address' => env('MAIL_FROM_ADDRESS', 'noreply@rudimah.id'),
        ],
        'telegram' => [
            'enabled' => !empty(env('TELEGRAM_BOT_TOKEN')),
            'bot_token' => env('TELEGRAM_BOT_TOKEN', ''),
            'bot_username' => env('TELEGRAM_BOT_USERNAME', ''),
        ],
        'whatsapp' => [
            'enabled' => !empty(env('WAHA_API_URL')) || !empty(env('WHATSAPP_API_URL')),
            'waha_api_url' => env('WAHA_API_URL', env('WHATSAPP_API_URL', '')),
            'waha_api_key' => env('WAHA_API_KEY', env('WHATSAPP_API_KEY', '')),
            'waha_session' => env('WAHA_SESSION', 'default'),
        ],
    ],

    'webhooks' => [
        'whatsapp_secret' => env('WAHA_WEBHOOK_SECRET', ''),
        'telegram_secret' => env('TELEGRAM_WEBHOOK_SECRET', ''),
    ],
];
