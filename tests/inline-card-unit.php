<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('session.save_path',sys_get_temp_dir());
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/paymongo-inline.php';
$checks=0;
function inline_check(bool $condition,string $label): void {
    global $checks;if(!$condition)throw new RuntimeException('FAIL: '.$label);++$checks;
}
function inline_rejects(callable $call,string $label): void {
    $rejected=false;try{$call();}catch(Throwable $error){$rejected=true;}inline_check($rejected,$label);
}
$config=['paymongo_secret_key'=>'sk_test_fixtureonly12345678','paymongo_public_key'=>'pk_test_fixtureonly12345678',
    'paymongo_webhook_secret'=>'inline-fixture-webhook-secret','app_base_url'=>'https://payments-fixture.company.net','paymongo_live'=>false];
inline_check(inline_card_config_valid($config),'Matching explicit test keys and HTTPS accepted');
foreach(['','sk_test_wrongtype123','pk_live_wrongmode123'] as $key){
    inline_check(!inline_card_config_valid(array_replace($config,['paymongo_public_key'=>$key])),'Missing/wrong public key rejected');
}
inline_check(!inline_card_config_valid(array_replace($config,['app_base_url'=>'http://localhost/webdevtwo'])),'Insecure public return URL rejected');
$live=array_replace($config,['paymongo_live'=>true,'paymongo_secret_key'=>'sk_live_fixtureonly123','paymongo_public_key'=>'pk_live_fixtureonly123']);
inline_check(inline_card_config_valid($live),'Matching live key pair accepted');
inline_check(!inline_card_config_valid(array_replace($live,['paymongo_secret_key'=>'sk_test_wrongmode123'])),'Live/public vs test/secret mismatch rejected');
$api=array_replace($config,['paymongo_confirmation_mode'=>'api','paymongo_webhook_secret'=>'']);
inline_check(inline_card_config_valid($api),'Secret-key API confirmation does not require webhook delivery');
inline_check(!wbdv_card_config_valid($api),'Legacy hosted checkout still requires its webhook secret');
inline_check(!inline_card_config_valid(array_replace($api,['paymongo_confirmation_mode'=>'bypass'])),'Unknown confirmation mode fails closed');
inline_check(!inline_card_config_valid(array_replace($api,['app_base_url'=>'http://localhost/webdevtwo'])),'API confirmation still requires a public HTTPS return URL');
inline_check(!inline_card_config_valid(array_replace($api,['paymongo_secret_key'=>'sk_live_wrongmode123'])),'API confirmation still requires matching key modes');
$payload=wbdv_inline_payload(['total'=>'2470.00','order_ref'=>'INLINE-TEST-ORDER']);
$attrs=$payload['data']['attributes'];
inline_check($attrs['amount']===247000 && $attrs['currency']==='PHP','Stored total uses exact centavos including shipping');
inline_check($attrs['payment_method_allowed']===['card'] && $attrs['capture_type']==='automatic','Only automatic card intents created');
inline_check($attrs['metadata']['order_ref']==='INLINE-TEST-ORDER','Intent has saved order metadata');
inline_check(!preg_match('/card_number|cvc|cvv|expiry|cardholder/',json_encode($payload)),'Server payload contains no raw card fields');
inline_rejects(fn()=>wbdv_inline_payload(['total'=>'0.99','order_ref'=>'INLINE-LOW']),'Card minimum enforced');
inline_rejects(fn()=>wbdv_inline_payload(['total'=>'10000000.00','order_ref'=>'INLINE-HIGH']),'Card maximum enforced');
foreach(['http://test-sources.paymongo.com/authorize','https://user:secret@bank.company.net/authorize','https://127.0.0.1/authorize','https://bank.example.test/authorize'] as $url){
    inline_rejects(fn()=>wbdv_inline_next_action(['status'=>'awaiting_next_action','next_action'=>['type'=>'redirect','redirect'=>['url'=>$url]]]),'Unsafe 3DS destination rejected');
}
$action=wbdv_inline_next_action(['status'=>'awaiting_next_action','next_action'=>['type'=>'redirect','redirect'=>['url'=>'https://test-sources.paymongo.com/authorizations/fixture']]]);
inline_check($action['redirect']['url']==='https://test-sources.paymongo.com/authorizations/fixture','Provider test authentication URL accepted');
inline_check(wbdv_inline_next_action(['status'=>'processing'])===null,'Processing has no fabricated redirect');
session_destroy();
echo $checks," inline card unit checks passed. No database or provider requests.\n";
