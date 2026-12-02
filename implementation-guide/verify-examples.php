<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// XAMPP's normal C:\xampp\tmp is outside this task's writable workspace.
ini_set('session.save_path', sys_get_temp_dir());
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/snippets/validation.php';
require_once __DIR__ . '/snippets/turnaround.php';
require_once __DIR__ . '/snippets/paymongo.php';
$checks = 0;
function check(bool $result, string $label): void {
    global $checks;
    if (!$result) throw new RuntimeException('FAIL: ' . $label);
    ++$checks;
}
check(wbdv_name_is_valid("Pe\u{00F1}a"), 'Unicode name');
check(wbdv_name_is_valid('Maria Clara'), 'Multiword name');
foreach (['Juan123', '<script>', "O'Neil", 'Anne-Marie', "Juan\nCruz", str_repeat('a',81)] as $name) {
    check(!wbdv_name_is_valid($name), 'Rejected name');
}
$structuredRejected = false;
try { wbdv_text_field(['name'=>[]], 'name'); }
catch (RuntimeException $e) { $structuredRejected = true; }
check($structuredRejected, 'Array rejected');
check(money_to_cents('1350.50') === 135050, 'Exact cents');
$range = wbdv_delivery_estimate('2026-11-27 12:00:00',3,5);
check($range['earliest']->format('Y-m-d') === '2026-12-02', 'Friday plus 3 weekdays');
check($range['latest']->format('Y-m-d') === '2026-12-04', 'Friday plus 5 weekdays');
try { wbdv_delivery_estimate('2026-11-27',5,3); check(false, 'Range rejected'); }
catch (InvalidArgumentException $e) { check(true, 'Range rejected'); }
$payload = wbdv_card_payload(['order_ref'=>'TEST-1','total'=>'1350.50'], 'https://example.test/webdevtwo');
check($payload['data']['attributes']['line_items'][0]['amount'] === 135050, 'Provider amount');
check($payload['data']['attributes']['payment_method_types'] === ['card'], 'Card hosted only');
check($payload['data']['attributes']['pass_on_fees'] === false, 'No changed customer total');
$now = 1800000000;
$secret = 'unit-test-endpoint-secret';
$body = json_encode(['data'=>['id'=>'evt_test','type'=>'event','attributes'=>[
    'type'=>'checkout_session.payment.paid','livemode'=>false,'data'=>['id'=>'cs_test']
]]], JSON_THROW_ON_ERROR);
$signature = hash_hmac('sha256', $now . '.' . $body, $secret);
$header = 't=' . $now . ',te=' . $signature . ',li=';
$event = wbdv_verify_card_webhook($body,$header,$secret,false,$now);
check($event['id'] === 'evt_test', 'Valid test event');
foreach ([
    [$body . ' ', $header, false, $now],
    [$body, $header, true, $now],
    [$body, $header, false, $now + 301],
] as [$raw, $sig, $live, $clock]) {
    $rejected = false;
    try { wbdv_verify_card_webhook($raw,$sig,$secret,$live,$clock); }
    catch (Throwable $e) { $rejected = true; }
    check($rejected, 'Forged, wrong-mode or stale event rejected');
}
$alternate = json_encode(['event_type'=>'send.webhook','data'=>[
    'type'=>'checkout_session.payment.paid','livemode'=>false,'data'=>['id'=>'cs_test']
]], JSON_THROW_ON_ERROR);
$alternateHeader = 't=' . $now . ',te=' . hash_hmac('sha256',$now . '.' . $alternate,$secret);
check(wbdv_verify_card_webhook($alternate,$alternateHeader,$secret,false,$now)['data']['id'] === 'cs_test',
    'Alternate documented envelope');
session_destroy();
echo $checks, " helper checks passed. No database writes or provider calls were made.\n";
