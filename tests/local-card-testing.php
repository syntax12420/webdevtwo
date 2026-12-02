<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/local-card-testing.php';
$checks=0;
function local_test_check(bool $ok,string $label): void {
    global $checks;if(!$ok)throw new RuntimeException($label);++$checks;
}
$config=['local_card_test_mode'=>true,'paymongo_live'=>false,'app_base_url'=>'http://localhost/webdevtwo',
    'paymongo_public_key'=>'','paymongo_secret_key'=>''];
$server=['REMOTE_ADDR'=>'127.0.0.1','SERVER_ADDR'=>'127.0.0.1','HTTP_HOST'=>'localhost'];
local_test_check(local_card_test_enabled($config,$server),'Explicit loopback simulator accepted without processor credentials');
foreach([
    ['local_card_test_mode'=>false],['local_card_test_mode'=>'true'],['paymongo_live'=>true],
    ['paymongo_secret_key'=>'sk_live_neverallowed'],['paymongo_public_key'=>'pk_live_neverallowed'],
    ['app_base_url'=>'https://shop.company.net'],['app_base_url'=>'http://localhost.evil.net'],
    ['app_base_url'=>'http://user:password@localhost/webdevtwo'],['app_base_url'=>'http://localhost/webdevtwo?x=1'],
    ['app_base_url'=>'http://localhost/webdevtwo#x'],['app_base_url'=>'http://localhost/%2e%2e/private'],
] as $bad)local_test_check(!local_card_test_enabled(array_replace($config,$bad),$server),'Unsafe configuration denied');
foreach([
    ['REMOTE_ADDR'=>'203.0.113.20','HTTP_X_FORWARDED_FOR'=>'127.0.0.1'],
    ['SERVER_ADDR'=>'203.0.113.20'],['HTTP_HOST'=>'shop.company.net'],['HTTP_HOST'=>'localhost.evil.net'],
    ['HTTP_HOST'=>'127.0.0.1'],['REMOTE_ADDR'=>''],
] as $bad)local_test_check(!local_card_test_enabled($config,array_replace($server,$bad)),'Nonlocal or mismatched request denied');
$ipv6=array_replace($config,['app_base_url'=>'http://[::1]/webdevtwo']);
local_test_check(local_card_test_enabled($ipv6,['REMOTE_ADDR'=>'::1','SERVER_ADDR'=>'::1','HTTP_HOST'=>'[::1]']),'IPv6 loopback supported');
$metadata=['provider'=>'local_simulator','simulation'=>true,'livemode'=>false,'provider_confirmation'=>false];
local_test_check(local_card_simulation_metadata($metadata),'Explicit simulation metadata recognized');
foreach([null,[],array_replace($metadata,['provider'=>'paymongo']),array_replace($metadata,['livemode'=>true]),
    array_replace($metadata,['provider_confirmation'=>true]),array_replace($metadata,['simulation'=>'true'])] as $bad) {
    local_test_check(!local_card_simulation_metadata($bad),'Other payment metadata cannot masquerade as local simulation');
}
echo $checks," local card guard checks passed; no database/session/network access.\n";
