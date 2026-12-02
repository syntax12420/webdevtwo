<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('session.save_path', sys_get_temp_dir());
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/paymongo.php';
$checks = 0;
function payment_check(bool $value, string $label): void {
    global $checks;
    if (!$value) throw new RuntimeException('FAIL: ' . $label);
    ++$checks;
}
function payment_rejects(callable $call, string $label): void {
    $rejected = false;
    try { $call(); } catch (Throwable $error) { $rejected = true; }
    payment_check($rejected, $label);
}
// Synthetic values exercise the gate without making any provider request.
$config = ['paymongo_secret_key'=>'sk_test_fixtureonly12345678','paymongo_webhook_secret'=>'fixture-endpoint-secret-123',
    'app_base_url'=>'https://payments-fixture.company.net/webdevtwo','paymongo_live'=>false];
payment_check(wbdv_card_config_valid($config), 'Explicit matching configuration accepted');
payment_check(!wbdv_card_config_valid([]), 'Default configuration disables cards');
foreach (['http://payments-fixture.company.net','https://localhost','https://127.0.0.1','https://example.com',
    'https://payments.example.test','https://user:secret@payments-fixture.company.net','https://payments-fixture.company.net/?override=1'] as $base) {
    payment_check(!wbdv_card_config_valid(array_replace($config,['app_base_url'=>$base])), 'Untrusted/nonpublic base URL rejected');
}
payment_check(!wbdv_card_config_valid(array_replace($config,['paymongo_live'=>true])), 'Test key cannot enable live mode');
payment_check(!wbdv_card_config_valid(array_replace($config,['paymongo_webhook_secret'=>''])), 'Missing endpoint secret disables cards');
$payload = wbdv_card_payload(['order_ref'=>'CARD-EXAMPLE','total'=>'1350.50'],$config['app_base_url']);
$attributes = $payload['data']['attributes'];
payment_check($attributes['line_items'][0]['amount'] === 135050, 'Exact saved amount in centavos');
payment_check($attributes['line_items'][0]['currency'] === 'PHP', 'PHP currency');
payment_check($attributes['payment_method_types'] === ['card'], 'Hosted card method only');
payment_check($attributes['pass_on_fees'] === false, 'Customer total does not change');
payment_check($attributes['success_url'] === $attributes['cancel_url'], 'Both returns read saved receipt state');
payment_check(!str_contains(json_encode($payload), 'cvv'), 'No sensitive card fields in request');
foreach (['http://checkout.paymongo.com/x','https://checkout.paymongo.com.evil.net/x','https://user:pass@checkout.paymongo.com/x'] as $url) {
    payment_check(!wbdv_checkout_url_valid($url), 'Untrusted redirect rejected');
}
payment_check(wbdv_checkout_url_valid('https://checkout.paymongo.com/cs_fixture'), 'Official HTTPS checkout accepted');
$now = 1800000000; $secret = 'synthetic-test-endpoint-secret';
$event = ['id'=>'evt_fixture','type'=>'event','attributes'=>['type'=>'checkout_session.payment.paid','livemode'=>false,'data'=>['id'=>'cs_fixture']]];
$raw = json_encode(['data'=>$event], JSON_THROW_ON_ERROR);
$header = 't='.$now.',te='.hash_hmac('sha256',$now.'.'.$raw,$secret).',li=';
payment_check(wbdv_verify_card_webhook($raw,$header,$secret,false,$now)['id'] === 'evt_fixture', 'Canonical signed envelope');
payment_rejects(fn()=>wbdv_verify_card_webhook($raw.' ',$header,$secret,false,$now), 'Modified raw body rejected');
payment_rejects(fn()=>wbdv_verify_card_webhook($raw,$header,'wrong-secret',false,$now), 'Wrong secret rejected');
payment_rejects(fn()=>wbdv_verify_card_webhook($raw,$header,$secret,true,$now), 'Wrong mode rejected');
payment_rejects(fn()=>wbdv_verify_card_webhook($raw,$header,$secret,false,$now+301), 'Stale signature rejected');
payment_rejects(fn()=>wbdv_verify_card_webhook($raw,$header.',t='.$now,$secret,false,$now), 'Duplicate signature fields rejected');
$alternate = json_encode(['event_type'=>'send.webhook','data'=>$event['attributes']],JSON_THROW_ON_ERROR);
$alternateHeader = 't='.$now.',te='.hash_hmac('sha256',$now.'.'.$alternate,$secret);
payment_check(wbdv_verify_card_webhook($alternate,$alternateHeader,$secret,false,$now)['data']['id'] === 'cs_fixture', 'Documented alternate envelope');
session_destroy();
echo $checks, " payment helper checks passed. No database or provider calls.\n";
