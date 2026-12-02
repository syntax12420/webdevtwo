<?php
declare(strict_types=1);
// Install this file as config.local.php on InfinityFree, beside index.php.
// Fill the private values below on the host; never share your completed copy.
return [
    'db_host' => getenv('WBDV_DB_HOST') ?: 'REPLACE_WITH_INFINITYFREE_MYSQL_HOST',
    'db_port' => getenv('WBDV_DB_PORT') ?: '3306',
    'db_name' => getenv('WBDV_DB_NAME') ?: 'REPLACE_WITH_HOST_DATABASE_NAME',
    'db_user' => getenv('WBDV_DB_USER') ?: 'REPLACE_WITH_HOST_DATABASE_USERNAME',
    'db_pass' => getenv('WBDV_DB_PASS') ?: 'REPLACE_WITH_HOST_DATABASE_PASSWORD',
    'app_key' => getenv('WBDV_APP_KEY') ?: 'REPLACE_WITH_NEW_RANDOM_64_CHARACTER_SECRET',
    'app_base_url' => 'https://babiesproducts.great-site.net',
    'local_card_test_mode' => false,
    // Live credentials accept genuine cards only. A dummy 4242 card cannot pay.
    // For a provider sandbox rehearsal use matching test keys and set this false;
    // sandbox confirmations remain labeled and excluded from real revenue.
    'paymongo_live' => true,
    'paymongo_public_key' => getenv('WBDV_PAYMONGO_PUBLIC_KEY') ?: '', // Your pk_live_... key.
    'paymongo_secret_key' => getenv('WBDV_PAYMONGO_SECRET_KEY') ?: '', // Your sk_live_... key.
    'paymongo_confirmation_mode' => 'api',
    'paymongo_auto_processing' => true,
    // Optional when API confirmation is selected. Signed webhook support remains.
    'paymongo_webhook_secret' => getenv('WBDV_PAYMONGO_WEBHOOK_SECRET') ?: '',
    'flash_sale_starts_at' => '2026-12-02T00:00:00+08:00',
    'flash_sale_ends_at' => '2026-12-12T23:59:00+08:00',
    'flash_sale_label' => 'Flash Sale! Get up to 30% OFF on all premium Baby Essentials. Limited time only!',
];
