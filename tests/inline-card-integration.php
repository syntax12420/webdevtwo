<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('session.save_path',sys_get_temp_dir());
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/order_workflow.php';
require_once dirname(__DIR__).'/includes/paymongo-inline.php';
$database=$argv[1]??'';
if(!preg_match('/\Awbdv_verify_[0-9]{14}\z/',$database))throw new RuntimeException('Supply a marked disposable fixture database.');
$pdo=db();
if($pdo->query('SELECT DATABASE()')->fetchColumn()!==$database
    ||(int)$pdo->query('SELECT id FROM __wbdv_test_fixture WHERE id=918273')->fetchColumn()!==918273){
    throw new RuntimeException('Refusing to mutate another database.');
}
$pdo->exec(file_get_contents(dirname(__DIR__).'/database/migrations/004_inline_cards.sql'));
$checks=0;
function inline_db_check(bool $condition,string $label): void {
    global $checks;if(!$condition)throw new RuntimeException('FAIL: '.$label);++$checks;
}
function inline_db_rejects(callable $call,string $label): void {
    $rejected=false;try{$call();}catch(Throwable $error){$rejected=true;}inline_db_check($rejected,$label);
}
function inline_fixture_order(PDO $pdo): array {
    $ref='INLINETEST-'.strtoupper(bin2hex(random_bytes(9)));
    $pdo->prepare("INSERT INTO orders(order_ref,customer_name,customer_email,phone,address,barangay,city,zip_code,subtotal,shipping_fee,total,payment_method,payment_status) VALUES (?,'Inline Fixture','inline@example.test','09123456789','12 Fixture St','Barangay 1','Manila','1000','2400.00','70.00','2470.00','card','pending')")->execute([$ref]);
    $id=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO payment_records(order_id,transaction_ref,payment_method,status,amount,safe_details_json) VALUES (?,?,'card','pending','2470.00','{}')")->execute([$id,'INLINEPAY-'.bin2hex(random_bytes(9))]);
    return ['id'=>$id,'order_ref'=>$ref,'total'=>'2470.00'];
}
function inline_fixture_intent(array $order,string $intentId,string $status='awaiting_payment_method'): array {
    return ['id'=>$intentId,'type'=>'payment_intent','attributes'=>[
        'amount'=>247000,'currency'=>'PHP','payment_method_allowed'=>['card'],'capture_type'=>'automatic',
        'livemode'=>false,'metadata'=>['order_ref'=>$order['order_ref']],
        'status'=>$status,'client_key'=>$intentId.'_client_'.str_repeat('x',25),
    ]];
}
function inline_fixture_event(string $intentId,?string $paymentId=null,?string $eventId=null): array {
    $event=['id'=>$eventId??'evt_'.bin2hex(random_bytes(9)),'type'=>'payment.paid','livemode'=>false,
        'data'=>['id'=>$paymentId??'pay_'.bin2hex(random_bytes(9)),'type'=>'payment','attributes'=>[
            'payment_intent_id'=>$intentId,'status'=>'paid','amount'=>247000,'currency'=>'PHP',
            'livemode'=>false,'source'=>['type'=>'card','last4'=>'4345'],
        ]]];
    $raw=json_encode(['data'=>['id'=>$event['id'],'type'=>'event','attributes'=>array_diff_key($event,['id'=>true])]],JSON_THROW_ON_ERROR);
    $t=time();$secret='inline-fixture-signing-secret';
    return wbdv_verify_card_webhook($raw,'t='.$t.',te='.hash_hmac('sha256',$t.'.'.$raw,$secret),$secret,false,$t);
}
function inline_fixture_state(PDO $pdo,int $id): array {
    $q=$pdo->prepare('SELECT payment_status,fulfillment_status FROM orders WHERE id=?');$q->execute([$id]);return $q->fetch();
}
$config=['paymongo_secret_key'=>'sk_test_fixtureonly12345678','paymongo_public_key'=>'pk_test_fixtureonly12345678',
    'paymongo_webhook_secret'=>'inline-fixture-webhook-secret','app_base_url'=>'https://payments-fixture.company.net','paymongo_live'=>false];
$first=inline_fixture_order($pdo);$intentId='pi_'.bin2hex(random_bytes(9));$calls=[];$payloads=[];$keys=[];
$transport=function($method,$path,$payload,$key)use($pdo,$first,$intentId,&$calls,&$payloads,&$keys){
    inline_db_check(!$pdo->inTransaction(),'Provider HTTP never holds SQL transaction');
    $calls[]=$method;$payloads[]=$payload;if($key!==null)$keys[]=$key;
    return inline_fixture_intent($first,$intentId);
};
$response=wbdv_open_card_intent($pdo,$first['id'],$config,$transport);
inline_db_check($response['intent_id']===$intentId&&$response['payment_confirmed']===false,'Prepare returns one pending intent');
inline_db_check($payloads[0]['data']['attributes']['amount']===247000,'Amount includes stored shipping');
inline_db_check($response['return_url']==='https://payments-fixture.company.net/receipt.php?ref='.$first['order_ref'],'Return is saved order receipt');
wbdv_open_card_intent($pdo,$first['id'],$config,$transport);
inline_db_check($calls===['POST','GET'],'Retry retrieves same intent instead of creating another');
inline_db_check(inline_fixture_state($pdo,$first['id'])['payment_status']==='pending','Preparation/retrieval cannot approve payment');
$processing=wbdv_open_card_intent($pdo,$first['id'],$config,fn()=>inline_fixture_intent($first,$intentId,'processing'),false);
inline_db_check($processing['status']==='processing'&&!$processing['payment_confirmed'],'Processing remains pending locally');
$succeeded=wbdv_open_card_intent($pdo,$first['id'],$config,fn()=>inline_fixture_intent($first,$intentId,'succeeded'),false);
inline_db_check(!$succeeded['payment_confirmed']&&inline_fixture_state($pdo,$first['id'])['payment_status']==='pending','Provider retrieval success waits for signed webhook');
$event=inline_fixture_event($intentId);
wbdv_confirm_inline_card_payment($pdo,$event);
inline_db_check(inline_fixture_state($pdo,$first['id'])['payment_status']==='approved','Signed exact paid event approves');
$audit=(int)$pdo->query("SELECT COUNT(*) FROM audit_logs WHERE event_key='payment.provider_confirmed'")->fetchColumn();
wbdv_confirm_inline_card_payment($pdo,$event);
inline_db_check((int)$pdo->query("SELECT COUNT(*) FROM audit_logs WHERE event_key='payment.provider_confirmed'")->fetchColumn()===$audit,'Duplicate signed payment is no-op');
$paid=wbdv_open_card_intent($pdo,$first['id'],$config,fn()=>throw new RuntimeException('No provider request expected'),false);
inline_db_check($paid['status']==='succeeded'&&$paid['payment_confirmed']&&$paid['client_key']==='','Canonical confirmation can be polled without another provider call');
$safe=json_decode($pdo->query('SELECT safe_details_json FROM payment_records WHERE order_id='.$first['id'])->fetchColumn(),true);
inline_db_check($safe['provider_confirmation']===true&&$safe['livemode']===false&&$safe['payment_intent_id']===$intentId,'Verified mode and intent metadata saved without card details');
$unstarted=inline_fixture_order($pdo);
inline_db_rejects(fn()=>wbdv_open_card_intent($pdo,$unstarted['id'],$config,fn()=>throw new LogicException('Unexpected network'),false),'Status cannot start an attempt');
inline_db_check((int)$pdo->query('SELECT COUNT(*) FROM card_payment_intents WHERE order_id='.$unstarted['id'])->fetchColumn()===0,'Status creates no mapping');

$denied=inline_fixture_order($pdo);$deniedId='pi_'.bin2hex(random_bytes(9));
wbdv_open_card_intent($pdo,$denied['id'],$config,fn()=>inline_fixture_intent($denied,$deniedId));
foreach(['amount','currency','mode','intent','event_reuse'] as $bad){
    $invalid=inline_fixture_event($deniedId);
    if($bad==='amount')$invalid['data']['attributes']['amount']=247001;
    if($bad==='currency')$invalid['data']['attributes']['currency']='USD';
    if($bad==='mode')$invalid['livemode']=true;
    if($bad==='intent')$invalid['data']['attributes']['payment_intent_id']='pi_unmappedfixture';
    if($bad==='event_reuse')$invalid['id']=$event['id'];
    inline_db_rejects(fn()=>wbdv_confirm_inline_card_payment($pdo,$invalid),'Reject mismatched '.$bad);
    inline_db_check(inline_fixture_state($pdo,$denied['id'])['payment_status']==='pending','Mismatch preserves pending state');
}
$wallet=inline_fixture_event($deniedId);$wallet['data']['attributes']['source']['type']='gcash';
wbdv_confirm_inline_card_payment($pdo,$wallet);
inline_db_check(inline_fixture_state($pdo,$denied['id'])['payment_status']==='pending','Unrelated wallet event ignored');

$uncertain=inline_fixture_order($pdo);$uncertainKeys=[];$uncertainPayloads=[];
$failure=function($method,$path,$payload,$key)use(&$uncertainKeys,&$uncertainPayloads){$uncertainKeys[]=$key;$uncertainPayloads[]=$payload;throw new RuntimeException('Synthetic network timeout');};
inline_db_rejects(fn()=>wbdv_open_card_intent($pdo,$uncertain['id'],$config,$failure),'Unknown network result remains pending');
inline_db_rejects(fn()=>wbdv_open_card_intent($pdo,$uncertain['id'],$config,$failure),'Unknown network result can retry');
inline_db_check($uncertainKeys[0]===$uncertainKeys[1]&&$uncertainPayloads[0]===$uncertainPayloads[1],'Unknown retries use same immutable key and payload');
$differentMerchant=array_replace($config,['paymongo_secret_key'=>'sk_test_differentmerchant123']);
inline_db_rejects(fn()=>wbdv_open_card_intent($pdo,$uncertain['id'],$differentMerchant,$failure),'Changing merchant key cannot create another uncertain charge');
$pdo->exec('UPDATE card_payment_intents SET created_at=DATE_SUB(NOW(),INTERVAL 24 HOUR) WHERE order_id='.$uncertain['id']);
inline_db_rejects(fn()=>wbdv_open_card_intent($pdo,$uncertain['id'],$config,$failure),'Old unknown attempt requires reconciliation');
inline_db_check(count($uncertainKeys)===2,'Expired/mismatched retries make no HTTP');

$hosted=inline_fixture_order($pdo);
$pdo->prepare('INSERT INTO card_checkout_sessions(order_id,request_key,request_json,expected_amount,livemode) VALUES (?,?,?,247000,0)')->execute([$hosted['id'],bin2hex(random_bytes(32)),'{}']);
inline_db_rejects(fn()=>wbdv_open_card_intent($pdo,$hosted['id'],$config,$failure),'Inline flow cannot duplicate an uncertain hosted attempt');
$hostedCalls=0;
$reverseTransport=function()use(&$hostedCalls){++$hostedCalls;throw new RuntimeException('Unexpected hosted provider request');};
inline_db_rejects(fn()=>wbdv_open_card_checkout($pdo,$denied['id'],$config,$reverseTransport),'Hosted flow cannot duplicate an inline attempt');
inline_db_check($hostedCalls===0,'Reverse exclusion rejects before contacting the provider');

$badResponse=inline_fixture_order($pdo);$badId='pi_'.bin2hex(random_bytes(9));
$wrong=function()use($badResponse,$badId){$response=inline_fixture_intent($badResponse,$badId);$response['attributes']['amount']=1;return $response;};
inline_db_rejects(fn()=>wbdv_open_card_intent($pdo,$badResponse['id'],$config,$wrong),'Mismatched provider response is not exposed');
inline_db_check(!$pdo->query('SELECT intent_id FROM card_payment_intents WHERE order_id='.$badResponse['id'])->fetchColumn(),'Mismatched response remains unmapped');

$cancelled=inline_fixture_order($pdo);$cancelId='pi_'.bin2hex(random_bytes(9));
$cancelTransport=function()use($pdo,$cancelled,$cancelId){
    $pdo->beginTransaction();cancel_order_in_transaction($pdo,$cancelled['id'],null,'Fixture cancellation during intent HTTP');$pdo->commit();
    return inline_fixture_intent($cancelled,$cancelId);
};
inline_db_rejects(fn()=>wbdv_open_card_intent($pdo,$cancelled['id'],$config,$cancelTransport),'Cancellation during network blocks card attachment');
inline_db_check($pdo->query('SELECT intent_id FROM card_payment_intents WHERE order_id='.$cancelled['id'])->fetchColumn()===$cancelId,'Cancelled association retained for late webhook');
wbdv_confirm_inline_card_payment($pdo,inline_fixture_event($cancelId));
$state=inline_fixture_state($pdo,$cancelled['id']);
inline_db_check($state['fulfillment_status']==='Cancelled'&&$state['payment_status']==='approved','Late paid webhook preserves cancellation');
inline_db_check((int)$pdo->query('SELECT COUNT(*) FROM refund_requests WHERE order_id='.$cancelled['id'])->fetchColumn()===1,'Late payment opens refund review without transfer');

$trigger='inline_fixture_'.bin2hex(random_bytes(5));
$pdo->exec("CREATE TRIGGER $trigger BEFORE INSERT ON audit_logs FOR EACH ROW BEGIN IF NEW.event_key='payment.provider_confirmed' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Fixture rejects audit'; END IF; END");
try{
    inline_db_rejects(fn()=>wbdv_confirm_inline_card_payment($pdo,inline_fixture_event($deniedId)),'Audit failure rejects whole confirmation');
    inline_db_check(inline_fixture_state($pdo,$denied['id'])['payment_status']==='pending','Audit failure rolls back order approval');
    inline_db_check((int)$pdo->query('SELECT COUNT(*) FROM card_webhook_payments WHERE order_id='.$denied['id'])->fetchColumn()===0,'Audit failure rolls back deduplication row');
    inline_db_check(!$pdo->query('SELECT verified_at FROM card_payment_intents WHERE order_id='.$denied['id'])->fetchColumn(),'Audit failure rolls back verified timestamp');
}finally{$pdo->exec('DROP TRIGGER '.$trigger);}
// Genuine provider retrieval: no synthetic webhook or public transport override.
$apiConfig=array_replace($config,['paymongo_confirmation_mode'=>'api','paymongo_webhook_secret'=>'','paymongo_auto_processing'=>true]);
function api_fixture_paid_intent(array $order,string $intentId,string $paymentId,bool $live=false): array {
    $intent=inline_fixture_intent($order,$intentId,'succeeded');
    $intent['attributes']['livemode']=$live;
    $intent['attributes']['payments']=[['id'=>$paymentId,'type'=>'payment','attributes'=>['status'=>'paid']]];
    return $intent;
}
function api_fixture_payment(string $intentId,string $paymentId,bool $live=false): array {
    return ['id'=>$paymentId,'type'=>'payment','attributes'=>['status'=>'paid','payment_intent_id'=>$intentId,
        'amount'=>247000,'currency'=>'PHP','livemode'=>$live,'source'=>['type'=>'card'],'refunds'=>[],'disputed'=>false]];
}
function api_fixture_prepare(PDO $pdo,array $cfg): array {
    $order=inline_fixture_order($pdo);$intentId='pi_'.bin2hex(random_bytes(9));$paymentId='pay_'.bin2hex(random_bytes(9));
    $result=wbdv_open_card_intent($pdo,$order['id'],$cfg,static function()use($order,$intentId,$cfg){
        $intent=inline_fixture_intent($order,$intentId);$intent['attributes']['livemode']=$cfg['paymongo_live'];return $intent;
    });
    inline_db_check(!$result['payment_confirmed']&&inline_fixture_state($pdo,$order['id'])['payment_status']==='pending','API-mode preparation stays unpaid');
    return [$order,$intentId,$paymentId];
}
[$apiOrder,$apiId,$apiPaymentId]=api_fixture_prepare($pdo,$apiConfig);$apiCalls=[];
$apiTransport=function($method,$path)use($pdo,$apiOrder,$apiId,$apiPaymentId,&$apiCalls){
    inline_db_check(!$pdo->inTransaction(),'Secret-key provider retrieval holds no SQL transaction');
    $apiCalls[]=$path;
    return str_starts_with($path,'/v1/payments/')?api_fixture_payment($apiId,$apiPaymentId):api_fixture_paid_intent($apiOrder,$apiId,$apiPaymentId);
};
$result=wbdv_open_card_intent($pdo,$apiOrder['id'],$apiConfig,$apiTransport,false);
inline_db_check($apiCalls===['/v1/payment_intents/'.$apiId,'/v1/payments/'.$apiPaymentId],'Both intent and associated payment are retrieved by fixed IDs');
inline_db_check($result['payment_confirmed']&&$result['order_status']==='Processing'&&$result['client_key']==='','Verified API payment approves and starts processing');
$safe=json_decode($pdo->query('SELECT safe_details_json FROM payment_records WHERE order_id='.$apiOrder['id'])->fetchColumn(),true);
inline_db_check($safe['provider']==='paymongo'&&$safe['provider_confirmation']===true&&$safe['confirmation_source']==='server_api'&&$safe['livemode']===false,'API source and provider mode saved without inventing a webhook');
$recorded=$pdo->query('SELECT event_id,payment_id FROM card_webhook_payments WHERE order_id='.$apiOrder['id'])->fetch();
inline_db_check($recorded['event_id']===null&&$recorded['payment_id']===$apiPaymentId,'Deduplication stores actual payment ID and no invented event ID');
$review=$pdo->query('SELECT from_status,to_status FROM payment_review_events WHERE order_id='.$apiOrder['id'])->fetch();
inline_db_check($review['from_status']==='pending'&&$review['to_status']==='approved','Review retains the original payment state');
inline_db_check((int)$pdo->query("SELECT COUNT(*) FROM order_status_history WHERE order_id=".$apiOrder['id']." AND status='Processing'")->fetchColumn()===1,'Processing history is saved once');
$before=(int)$pdo->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn();
wbdv_open_card_intent($pdo,$apiOrder['id'],$apiConfig,fn()=>throw new RuntimeException('No repeat provider call'),false);
wbdv_confirm_inline_card_payment($pdo,inline_fixture_event($apiId,$apiPaymentId));
inline_db_check((int)$pdo->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn()===$before,'Polling plus later signed webhook cannot double-confirm or auto-process');
$differentMerchant=array_replace($apiConfig,['paymongo_secret_key'=>'sk_test_anothermerchant123']);
inline_db_rejects(fn()=>wbdv_open_card_intent($pdo,$apiOrder['id'],$differentMerchant,$apiTransport,false),'Paid mapping remains bound to the original merchant key');
foreach(['id','type','intent','amount','currency','mode','status','source','refunded','disputed'] as $bad){
    [$case,$caseId,$casePay]=api_fixture_prepare($pdo,$apiConfig);
    $transport=function($method,$path)use($case,$caseId,$casePay,$bad){
        if(str_starts_with($path,'/v1/payment_intents/'))return api_fixture_paid_intent($case,$caseId,$casePay);
        $payment=api_fixture_payment($caseId,$casePay);
        if($bad==='id')$payment['id']='pay_wrong';
        if($bad==='type')$payment['type']='payment_method';
        if($bad==='intent')$payment['attributes']['payment_intent_id']='pi_wrong';
        if($bad==='amount')$payment['attributes']['amount']=247001;
        if($bad==='currency')$payment['attributes']['currency']='USD';
        if($bad==='mode')$payment['attributes']['livemode']=true;
        if($bad==='status')$payment['attributes']['status']='failed';
        if($bad==='source')$payment['attributes']['source']['type']='gcash';
        if($bad==='refunded')$payment['attributes']['refunds']=[['status'=>'succeeded']];
        if($bad==='disputed')$payment['attributes']['disputed']=true;
        return $payment;
    };
    inline_db_rejects(fn()=>wbdv_open_card_intent($pdo,$case['id'],$apiConfig,$transport,false),'API rejects mismatched/refunded/disputed '.$bad);
    inline_db_check(inline_fixture_state($pdo,$case['id'])===['payment_status'=>'pending','fulfillment_status'=>'Order Received'],'Rejected payment never approves or processes order');
}
foreach(['missing','multiple','wrong_intent','wrong_amount','wrong_mode','unsafe_payment_id'] as $bad){
    [$case,$caseId,$casePay]=api_fixture_prepare($pdo,$apiConfig);$paymentCalls=0;
    $transport=function($method,$path)use($case,$caseId,$casePay,$bad,&$paymentCalls){
        if(str_starts_with($path,'/v1/payments/')){++$paymentCalls;throw new LogicException('Invalid intent must fail first');}
        $intent=api_fixture_paid_intent($case,$caseId,$casePay);
        if($bad==='missing')$intent['attributes']['payments']=[];
        if($bad==='multiple')$intent['attributes']['payments'][]=['id'=>'pay_another','attributes'=>['status'=>'paid']];
        if($bad==='wrong_intent')$intent['id']='pi_wrong';
        if($bad==='wrong_amount')$intent['attributes']['amount']=1;
        if($bad==='wrong_mode')$intent['attributes']['livemode']=true;
        if($bad==='unsafe_payment_id')$intent['attributes']['payments'][0]['id']='pay_wrong/../../private';
        return $intent;
    };
    inline_db_rejects(fn()=>wbdv_open_card_intent($pdo,$case['id'],$apiConfig,$transport,false),'API rejects invalid intent '.$bad);
    inline_db_check($paymentCalls===0&&inline_fixture_state($pdo,$case['id'])['payment_status']==='pending','Invalid intent makes no payment lookup or approval');
}
[$case,$caseId,$casePay]=api_fixture_prepare($pdo,$apiConfig);
inline_db_rejects(fn()=>wbdv_open_card_intent($pdo,$case['id'],$apiConfig,fn()=>throw new RuntimeException('Fixture provider timeout'),false),'Provider outage does not approve payment');
inline_db_check(inline_fixture_state($pdo,$case['id'])['payment_status']==='pending','API timeout keeps the saved order pending');
$pending=wbdv_open_card_intent($pdo,$case['id'],$apiConfig,fn()=>inline_fixture_intent($case,$caseId,'processing'),false);
inline_db_check(!$pending['payment_confirmed'],'Provider processing state is not paid');
$cancelTransport=function($method,$path)use($pdo,$case,$caseId,$casePay){
    if(str_starts_with($path,'/v1/payment_intents/'))return api_fixture_paid_intent($case,$caseId,$casePay);
    $pdo->beginTransaction();cancel_order_in_transaction($pdo,$case['id'],null,'Cancellation during API payment lookup');$pdo->commit();
    return api_fixture_payment($caseId,$casePay);
};
wbdv_open_card_intent($pdo,$case['id'],$apiConfig,$cancelTransport,false);
inline_db_check(inline_fixture_state($pdo,$case['id'])===['payment_status'=>'approved','fulfillment_status'=>'Cancelled'],'Paid API lookup preserves concurrent cancellation');
inline_db_check((int)$pdo->query('SELECT COUNT(*) FROM refund_requests WHERE order_id='.$case['id'])->fetchColumn()===1,'Late API payment opens a refund review');
[$case,$caseId,$casePay]=api_fixture_prepare($pdo,$apiConfig);
$transport=fn($method,$path)=>str_starts_with($path,'/v1/payments/')?api_fixture_payment($caseId,$casePay):api_fixture_paid_intent($case,$caseId,$casePay);
$trigger='api_fixture_'.bin2hex(random_bytes(5));
$pdo->exec("CREATE TRIGGER $trigger BEFORE INSERT ON audit_logs FOR EACH ROW BEGIN IF NEW.event_key='order.payment_processing_started' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Fixture rejects processing audit'; END IF; END");
try{
    inline_db_rejects(fn()=>wbdv_open_card_intent($pdo,$case['id'],$apiConfig,$transport,false),'Processing audit failure rejects entire payment transaction');
    inline_db_check(inline_fixture_state($pdo,$case['id'])===['payment_status'=>'pending','fulfillment_status'=>'Order Received'],'Processing audit failure rolls back payment and fulfillment');
    inline_db_check((int)$pdo->query('SELECT COUNT(*) FROM card_webhook_payments WHERE order_id='.$case['id'])->fetchColumn()===0,'Processing audit failure rolls back deduplication');
}finally{$pdo->exec('DROP TRIGGER '.$trigger);}
$retry=wbdv_open_card_intent($pdo,$case['id'],$apiConfig,$transport,false);
inline_db_check($retry['payment_confirmed']&&$retry['order_status']==='Processing','Rollback can be retried for the same immutable attempt');
$liveApiConfig=array_replace($apiConfig,['paymongo_live'=>true,'paymongo_secret_key'=>'sk_live_fixtureonly12345678','paymongo_public_key'=>'pk_live_fixtureonly12345678']);
[$case,$caseId,$casePay]=api_fixture_prepare($pdo,$liveApiConfig);
$transport=fn($method,$path)=>str_starts_with($path,'/v1/payments/')?api_fixture_payment($caseId,$casePay,true):api_fixture_paid_intent($case,$caseId,$casePay,true);
$verified=wbdv_open_card_intent($pdo,$case['id'],$liveApiConfig,$transport,false);
inline_db_check($verified['payment_confirmed']&&$verified['order_status']==='Processing','Verified live-mode provider record starts processing');
require_once dirname(__DIR__).'/includes/sales.php';$recognized=recognized_payment_sql('o');
inline_db_check((int)$pdo->query('SELECT COUNT(*) FROM orders o WHERE o.id='.$case['id'].' AND '.$recognized)->fetchColumn()===1,'Verified live API payment follows the existing recognized revenue rule');
inline_db_check((int)$pdo->query('SELECT COUNT(*) FROM orders o WHERE o.id='.$apiOrder['id'].' AND '.$recognized)->fetchColumn()===0,'Sandbox API confirmations remain excluded from real revenue');
session_destroy();
echo $checks," inline card integration checks passed in isolated ",$database,". No provider HTTP was used.\n";
