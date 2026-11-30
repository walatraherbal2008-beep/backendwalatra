<?php

return [

    'company' => [
        'whatsapp_url' => env('COMPANY_WHATSAPP_URL'),
    ],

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
    'otp' => [
        'expose_code' => env('OTP_EXPOSE_CODE', false),
    ],
    'maxchat' => [
        'enabled' => env('MAXCHAT_ENABLED', false),
        'base_url' => env('MAXCHAT_BASE_URL', 'https://core.maxchat.id/walatra-herbal'),
        'api_token' => env('MAXCHAT_API_TOKEN'),
        'timeout' => (int) env('MAXCHAT_TIMEOUT', 30),
        'connect_timeout' => (int) env('MAXCHAT_CONNECT_TIMEOUT', 5),
    ],
    'midtrans' => [
        'server_key' => env('MIDTRANS_SERVER_KEY'),
        'client_key' => env('MIDTRANS_CLIENT_KEY'),
        'is_production' => (bool) env('MIDTRANS_IS_PRODUCTION', false),
        'base_url' => rtrim((string) env(
            'MIDTRANS_BASE_URL',
            env('MIDTRANS_IS_PRODUCTION', false) ? 'https://api.midtrans.com' : 'https://api.sandbox.midtrans.com',
        ), '/'),
        'qr_allowed_hosts' => array_values(array_filter(array_map(
            static fn (string $host): string => strtolower(trim($host)),
            explode(',', (string) env(
                'MIDTRANS_QR_ALLOWED_HOSTS',
                env('MIDTRANS_IS_PRODUCTION', false) ? 'merchants-app.midtrans.com' : 'merchants-app.sbx.midtrans.com',
            )),
        ))),
        'timeout' => (int) env('MIDTRANS_TIMEOUT', 10),
        'methods' => array_filter(array_map('trim', explode(',', (string) env('MIDTRANS_PAYMENT_METHODS', 'bca_va,bni_va,bri_va,mandiri_bill,permata_va,qris')))),
        'qris_acquirer' => env('MIDTRANS_QRIS_ACQUIRER', 'gopay'),
        'va_expiry_minutes' => (int) env('MIDTRANS_VA_EXPIRY_MINUTES', 1440),
        'qris_expiry_minutes' => (int) env('MIDTRANS_QRIS_EXPIRY_MINUTES', 15),
        'order_ttl_hours' => (int) env('MIDTRANS_ORDER_TTL_HOURS', 24),
    ],
    'warehouse' => [
        'enabled' => (bool) env('WAREHOUSE_STOCK_ENABLED', false),
        'base_url' => env('WAREHOUSE_STOCK_BASE_URL'),
        'token' => env('WAREHOUSE_STOCK_TOKEN'),
        'timeout' => (int) env('WAREHOUSE_STOCK_TIMEOUT', 10),
        'paths' => [
            'check' => env('WAREHOUSE_STOCK_CHECK_PATH', '/stock/check'),
            'reserve' => env('WAREHOUSE_STOCK_RESERVE_PATH', '/stock/reserve'),
            'confirm' => env('WAREHOUSE_STOCK_CONFIRM_PATH', '/stock/confirm'),
            'release' => env('WAREHOUSE_STOCK_RELEASE_PATH', '/stock/release'),
        ],
    ],
    'product_directory' => [
        'enabled' => (bool) env('PRODUCT_DIRECTORY_ENABLED', false),
        'base_url' => env('PRODUCT_DIRECTORY_BASE_URL', 'https://originalwalatraherbal.com'),
        'path' => env('PRODUCT_DIRECTORY_PATH', '/index.php?procs=produk.list'),
        'timeout' => (int) env('PRODUCT_DIRECTORY_TIMEOUT', 10),
    ],
    'warehouse_remaining_stock' => [
        'enabled' => (bool) env('WAREHOUSE_REMAINING_STOCK_ENABLED', false),
        'base_url' => env('WAREHOUSE_REMAINING_STOCK_BASE_URL', 'https://originalwalatraherbal.com'),
        'path' => env('WAREHOUSE_REMAINING_STOCK_PATH', '/index.php?procs=gudang.stok.sisa'),
        'timeout' => (float) env('WAREHOUSE_REMAINING_STOCK_TIMEOUT', 3),
    ],
    'warehouse_directory' => [
        'enabled' => (bool) env('WAREHOUSE_DIRECTORY_ENABLED', false),
        'base_url' => env('WAREHOUSE_DIRECTORY_BASE_URL', 'https://originalwalatraherbal.com'),
        'path' => env('WAREHOUSE_DIRECTORY_PATH', '/index.php?procs=gudang.list'),
        'detail_path' => env('WAREHOUSE_DIRECTORY_DETAIL_PATH', '/index.php?procs=gudang.detail'),
        'timeout' => (int) env('WAREHOUSE_DIRECTORY_TIMEOUT', 10),
    ],
    'shipping' => [
        'enabled' => (bool) env('SHIPPING_RATE_ENABLED', false),
        'base_url' => env('SHIPPING_RATE_BASE_URL'),
        'token' => env('SHIPPING_RATE_TOKEN'),
        'timeout' => (int) env('SHIPPING_RATE_TIMEOUT', 10),
        'quote_path' => env('SHIPPING_RATE_QUOTE_PATH', '/shipping/quote'),
    ],
    'everpro' => [
        'enabled' => (bool) env('EVERPRO_ENABLED', false),
        'base_url' => env('EVERPRO_BASE_URL', 'https://client-api-sandbox.everpro.id'),
        'client_key' => env('EVERPRO_CLIENT_KEY'),
        'client_secret' => env('EVERPRO_CLIENT_SECRET'),
        'timeout' => (int) env('EVERPRO_TIMEOUT', 10),
        'token_path' => env('EVERPRO_TOKEN_PATH', '/auth/v1/token'),
        'paths' => [
            'provinces' => env('EVERPRO_PROVINCES_PATH', '/location/v1/provinces'),
            'cities' => env('EVERPRO_CITIES_PATH', '/location/v1/cities'),
            'districts' => env('EVERPRO_DISTRICTS_PATH', '/location/v1/districts'),
            'sub_districts' => env('EVERPRO_SUB_DISTRICTS_PATH', '/location/v1/sub-districts'),
            'resolve' => env('EVERPRO_LOCATION_RESOLVE_PATH', '/location/v1/postalcode'),
        ],
    ],

];
