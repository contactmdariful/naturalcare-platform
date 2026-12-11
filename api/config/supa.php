<?php

return [
    // HS256 secret for the JWTs this backend issues (auth sessions, service key).
    'jwt_secret' => env('SUPA_JWT_SECRET'),
    // Access-token lifetime in seconds (GoTrue default: 3600).
    'jwt_exp' => (int) env('SUPA_JWT_EXP', 3600),
    // Supabase project kept as a read-only fallback during the transition (storage URLs etc.).
    'supabase_url' => env('SUPABASE_URL'),
    // Storage buckets (same ids/limits as the Supabase project). All six hold site content that was already
    // reachable through long-lived signed URLs, so they are served anonymously on /object/public/.
    'storage' => [
        'buckets' => [
            'branding' => ['limit' => null],
            'customer-reviews' => ['limit' => 5242880],
            'landing-images' => ['limit' => null],
            'product-images' => ['limit' => null],
            'site-assets' => ['limit' => null],
            'team-avatars' => ['limit' => null],
        ],
        'public_buckets' => ['branding', 'customer-reviews', 'landing-images', 'product-images', 'site-assets', 'team-avatars'],
    ],
];
