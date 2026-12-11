<?php

// Edge Functions ported to PHP: slug => handler class (served at /functions/v1/{slug}).
return [
    'functions' => [
        'create-order-secure' => \App\Edge\Fns\CreateOrderSecure::class,
    ],
];
