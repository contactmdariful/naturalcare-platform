<?php

return [
    // HS256 secret for the JWTs this backend issues (auth sessions, service key).
    'jwt_secret' => env('SUPA_JWT_SECRET'),
    // Access-token lifetime in seconds (GoTrue default: 3600).
    'jwt_exp' => (int) env('SUPA_JWT_EXP', 3600),
    // Supabase project kept as a read-only fallback during the transition (storage URLs etc.).
    'supabase_url' => env('SUPABASE_URL'),
];
