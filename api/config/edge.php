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
        'manage-user-roles' => \App\Edge\Fns\ManageUserRoles::class,
        'manage-team' => \App\Edge\Fns\ManageTeam::class,
        'abandoned-checkout' => \App\Edge\Fns\AbandonedCheckout::class,
        'send-sms' => \App\Edge\Fns\SendSms::class,
        'sms-retry' => \App\Edge\Fns\SmsRetry::class,
        'meta-capi' => \App\Edge\Fns\MetaCapi::class,
        'tiktok-events-api' => \App\Edge\Fns\TiktokEventsApi::class,
        'order-status-notification' => \App\Edge\Fns\OrderStatusNotification::class,
        'courier' => \App\Edge\Fns\Courier::class,
        'ga4-mp' => \App\Edge\Fns\Ga4Mp::class,
        'courier-webhook' => \App\Edge\Fns\CourierWebhook::class,
        'pathao-webhook' => \App\Edge\Fns\PathaoWebhook::class,
        'sync-courier-status' => \App\Edge\Fns\SyncCourierStatus::class,
        'pathao-admin' => \App\Edge\Fns\PathaoAdmin::class,
    ],
];
