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
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'ollama' => [
        'url' => env('OLLAMA_URL', 'http://ollama:11434'),
        'chat_model' => env('OLLAMA_CHAT_MODEL', 'qwen2.5:3b'),
        'embed_model' => env('OLLAMA_EMBED_MODEL', 'nomic-embed-text'),
        'timeout' => (int) env('OLLAMA_TIMEOUT', 120),
        // One categorization answers in seconds; a short timeout keeps a stuck call from eating the batch.
        'categorize_timeout' => (int) env('OLLAMA_CATEGORIZE_TIMEOUT', 30),
        // Per request. A question makes up to AskQuestion::MAX_STEPS requests and must end within
        // AskQuestion::DEADLINE_SECONDS (120 s): a value above 120 / 4 = 30 is capped to 30.
        'chat_timeout' => (int) env('OLLAMA_CHAT_TIMEOUT', 30),
    ],

];
