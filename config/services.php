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

    'pusher' => [
        'key'     => env('PUSHER_APP_KEY'),
        'secret'  => env('PUSHER_APP_SECRET'),
        'app_id'  => env('PUSHER_APP_ID'),
        'cluster' => env('PUSHER_APP_CLUSTER', 'ap1'),
    ],

    'giphy' => [
        'key'    => env('GIPHY_API_KEY'),
        'rating' => env('GIPHY_RATING', 'pg'),   // g | pg | pg-13  (workplace-safe)
    ],

    'ai' => [
        'provider' => env('AI_PROVIDER', 'openai'),   // openai | anthropic
        'key'      => env('AI_API_KEY'),
        'model'    => env('AI_MODEL'), // empty   gpt-4o-mini (openai) / claude-haiku-4-5-20251001 (anthropic)
    ],
    'billing' => ['added_by_ca_id' => env('BILLING_ADDED_BY_CAID')],

    // Sign in with Google / Facebook (SocialAuthController)
    'google' => [
        'client_id'     => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect'      => env('GOOGLE_REDIRECT_URI'),
    ],

    'facebook' => [
        'client_id'     => env('FACEBOOK_CLIENT_ID'),
        'client_secret' => env('FACEBOOK_CLIENT_SECRET'),
        'redirect'      => env('FACEBOOK_REDIRECT_URI'),
    ],
    'azure_di' => [
        'endpoint' => env('AZURE_DI_ENDPOINT'),
        'key'      => env('AZURE_DI_KEY'),
        'model'    => env('AZURE_DI_MODEL', 'prebuilt-invoice'),
    ],
    // where Google / Facebook send the browser back to (the React site)
    'frontend_url' => env('FRONTEND_URL'),

];