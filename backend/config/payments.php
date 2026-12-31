<?php

return [
    'driver' => env('PAYMENT_DRIVER', 'disabled'),
    'currency' => env('APP_CURRENCY', 'MAD'),
    'shipping_per_seller_centimes' => (int) env('SHIPPING_PER_SELLER_CENTIMES', 3000),
    'sandbox' => [
        'adapter' => env('PAYMENT_SANDBOX_ADAPTER', 'cmi_payzone_sandbox'),
    ],
];
