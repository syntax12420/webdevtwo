<?php
// Copy to config.local.php for local development. Never commit production credentials.
return [
    'db_host' => '127.0.0.1',
    'db_port' => '3307',
    'db_name' => 'wbdv_db',
    'db_user' => 'root',
    'db_pass' => '',
    'app_key' => 'replace-with-a-long-random-local-secret',
    // Set WBDV_APP_BASE_URL to your canonical HTTPS URL on the production host.
    // Keep localhost only for local development. Never derive this from HTTP_HOST.
    'app_base_url' => getenv('WBDV_APP_BASE_URL') ?: 'http://localhost/webdevtwo',
    'paymongo_secret_key' => getenv('WBDV_PAYMONGO_SECRET_KEY') ?: '',
    // Matching pk_live_... for production, pk_test_... during provider testing.
    'paymongo_public_key' => getenv('WBDV_PAYMONGO_PUBLIC_KEY') ?: '',
    'paymongo_webhook_secret' => getenv('WBDV_PAYMONGO_WEBHOOK_SECRET') ?: '',
    'paymongo_live' => filter_var(getenv('WBDV_PAYMONGO_LIVE') ?: 'false', FILTER_VALIDATE_BOOLEAN),
    // Explicit loopback-only simulator. Never enable this on a public deployment.
    // Demo payments retain a no-real-charge indication and are excluded from real sales.
    'local_card_test_mode' => false,
    // 'api' confirms via secret-key provider retrieval when inbound webhooks cannot arrive.
    'paymongo_confirmation_mode' => getenv('WBDV_PAYMONGO_CONFIRMATION_MODE') ?: 'webhook',
    'paymongo_auto_processing' => filter_var(getenv('WBDV_PAYMONGO_AUTO_PROCESSING') ?: 'false', FILTER_VALIDATE_BOOLEAN),
    // Set fixed campaign start/end timestamps with timezone.
    // Optional start: count down to opening, then to the end, without a reload.
    // Empty end means Coming soon. This display does not change checkout prices.
    'flash_sale_starts_at' => getenv('WBDV_FLASH_SALE_STARTS_AT') ?: '',
    'flash_sale_ends_at' => getenv('WBDV_FLASH_SALE_ENDS_AT') ?: '',
    'flash_sale_label' => getenv('WBDV_FLASH_SALE_LABEL') ?: 'Flash Sale',
    // Optional navbar artwork choices, not stored gender assignments.
    // Names extend/override includes/user-avatar.php's exact first-name map.
    'navbar_avatar_name_map' => ['elton' => 'male', 'maria' => 'female'],
    'navbar_avatar_default' => 'male',
];
