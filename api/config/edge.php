<?php

// Edge Functions ported to PHP: slug => handler class (served at /functions/v1/{slug}).
return [
    'functions' => [
        'create-order-secure' => \App\Edge\Fns\CreateOrderSecure::class,
        'checkout-guard' => \App\Edge\Fns\CheckoutGuard::class,
        'spin-result' => \App\Edge\Fns\SpinResult::class,
        'track-order' => \App\Edge\Fns\TrackOrder::class,
        'log-access-event' => \App\Edge\Fns\LogAccessEvent::class,
        'customer-auth' => \App\Edge\Fns\CustomerAuth::class,
        'check-courier-history' => \App\Edge\Fns\CheckCourierHistory::class,
    ],
];
