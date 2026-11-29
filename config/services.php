<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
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

    'pakasir' => [
        'base_url' => env('PAKASIR_BASE_URL', 'https://app.pakasir.com'),
        'slug' => env('PAKASIR_SLUG', 'avanahr'),
        'api_key' => env('PAKASIR_API_KEY'),
    ],

    // Speech-to-text for the meeting recorder. The project key belongs here
    // rather than in code: it is read as a fallback when no key has been saved
    // in Pengaturan AI, and it never reaches the phone — the app is handed a
    // short-lived grant minted from it. See App\Services\MeetingTranscriber.
    'deepgram' => [
        'api_key' => env('DEEPGRAM_API_KEY'),
    ],

    'firebase' => [
        // Path to the FCM service-account JSON (Firebase → Project settings →
        // Service accounts → Generate new private key). Defaults to the
        // git-ignored storage path; push is a no-op until the file exists.
        'credentials' => env('FIREBASE_CREDENTIALS', storage_path('app/firebase/service-account.json')),
        'project_id' => env('FIREBASE_PROJECT_ID', 'febrinogen-learn'),
    ],

    'face_recognition' => [
        // Internal-only FastAPI service. The API key stays on Laravel and must
        // never be shipped in the Flutter application.
        'url' => env('FACE_SERVICE_URL', 'http://127.0.0.1:8000'),
        'api_key' => env('FACE_SERVICE_API_KEY'),
        'model_version' => env('FACE_SERVICE_MODEL_VERSION', 'sface-2021dec-v1'),
        'duplicate_threshold' => (float) env('FACE_DUPLICATE_THRESHOLD', 0.6),
        'connect_timeout' => (int) env('FACE_SERVICE_CONNECT_TIMEOUT', 3),
        'timeout' => (int) env('FACE_SERVICE_TIMEOUT', 20),
    ],

    // Sends a hashed email and phone to Meta when a company registers. Off by
    // default: the published privacy policy has to cover ad matching first.
    'meta_pixel' => [
        // Also written in app.blade.php and app.tsx; MetaPixelTest keeps the
        // three in step.
        'id' => '1141111195442941',
        'advanced_matching' => (bool) env('META_PIXEL_ADVANCED_MATCHING', false),

        // Conversions API. Server-side events stay off until a token is set,
        // so only production should have one.
        'capi_access_token' => env('META_CAPI_ACCESS_TOKEN'),
        'capi_test_event_code' => env('META_CAPI_TEST_EVENT_CODE'),
        'graph_version' => env('META_GRAPH_VERSION', 'v24.0'),
    ],

];
