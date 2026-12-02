<?php
declare(strict_types=1);
// Root runs this only against a disposable fixture. No provider HTTP is used.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('session.save_path',sys_get_temp_dir());
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/order_workflow.php';
require_once dirname(__DIR__) . '/includes/paymongo.php';
$database = $argv[1] ?? '';
if (!preg_match('/\Awbdv_verify_[0-9]{14}\z/',$database)) throw new RuntimeException('Supply an isolated fixture database name.');
$pdo = db();
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== $database
    || (int)$pdo->query('SELECT id FROM __wbdv_test_fixture WHERE id=918273')->fetchColumn() !== 918273) {
    throw new RuntimeException('Refusing to mutate a database other than the selected test fixture.');
}
$pdo->exec(file_get_contents(dirname(__DIR__).'/database/migrations/003_card_checkout.sql'));
$checks = 0;
function integration_check(bool $value,string $label): void {
    global $checks;
    if (!$value) throw new RuntimeException('FAIL: '.$label);
    ++$checks;
}
function integration_rejects(callable $call,string $label): void {
    $rejected=false;try{$call();}catch(Throwable $error){$rejected=true;}
    integration_check($rejected,$label);
}
function fixture_card_order(PDO $pdo): array {
    $reference='CARDTEST-'.strtoupper(bin2hex(random_bytes(9)));
    $pdo->prepare("INSERT INTO orders (order_ref,customer_name,customer_email,phone,address,barangay,city,zip_code,subtotal,shipping_fee,total,payment_method,payment_status) VALUES (?,'Payment Fixture','payment@example.test','09123456789','12 Fixture St.','Barangay 1','Manila','1000','1350.50','0.00','1350.50','card','pending')")->execute([$reference]);
    $id=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO payment_records (order_id,transaction_ref,payment_method,status,amount,safe_details_json) VALUES (?,?,'card','pending','1350.50','{}')")->execute([$id,'PAYTEST-'.bin2hex(random_bytes(9))]);
    return ['id'=>$id,'order_ref'=>$reference,'total'=>'1350.50'];
}
function fixture_session(array $order,string $id): array {
    return ['id'=>$id,'attributes'=>['checkout_url'=>'https://checkout.paymongo.com/'.$id,'status'=>'active','livemode'=>false,'reference_number'=>$order['order_ref'],'payments'=>[]]];
}
function fixture_event(array $order,string $sessionId,?string $paymentId=null,?string $eventId=null): array {
    return ['id'=>$eventId??'evt_'.bin2hex(random_bytes(9)),'type'=>'checkout_session.payment.paid','livemode'=>false,
        'data'=>['id'=>$sessionId,'attributes'=>['reference_number'=>$order['order_ref'],
            'payments'=>[['id'=>$paymentId??'pay_'.bin2hex(random_bytes(9)),'attributes'=>[
                'status'=>'paid','amount'=>135050,'currency'=>'PHP','source'=>['type'=>'card'],'livemode'=>false]]]]]];
}
function signed_fixture_event(array $event): array {
    $now=time();$secret='isolated-signature-fixture-secret';
    $raw=json_encode(['data'=>['id'=>$event['id'],'type'=>'event','attributes'=>array_diff_key($event,['id'=>true])]],JSON_THROW_ON_ERROR);
    return wbdv_verify_card_webhook($raw,'t='.$now.',te='.hash_hmac('sha256',$now.'.'.$raw,$secret),$secret,false,$now);
}
function fixture_order_state(PDO $pdo,int $id): array {
    $find=$pdo->prepare('SELECT payment_status,fulfillment_status FROM orders WHERE id=?');$find->execute([$id]);return $find->fetch();
}
$config=['app_base_url'=>'https://payments-fixture.company.net','paymongo_live'=>false];
$first=fixture_card_order($pdo);$sessionId='cs_'.bin2hex(random_bytes(9));$methods=[];$requestKeys=[];
$transport=function($method,$path,$payload,$key)use($first,$sessionId,&$methods,&$requestKeys){$methods[]=$method;if($key!==null)$requestKeys[]=$key;return fixture_session($first,$sessionId);};
$url=wbdv_open_card_checkout($pdo,$first['id'],$config,$transport);
integration_check($url==='https://checkout.paymongo.com/'.$sessionId,'Session created from saved order');
integration_check(wbdv_open_card_checkout($pdo,$first['id'],$config,$transport)===$url && $methods===['POST','GET'],'Resume retrieves one saved provider session');
integration_check(fixture_order_state($pdo,$first['id'])['payment_status']==='pending','Creating/retrieving session never approves payment');
$event=signed_fixture_event(fixture_event($first,$sessionId));
wbdv_confirm_card_payment($pdo,$event);
integration_check(fixture_order_state($pdo,$first['id'])['payment_status']==='approved','Signed matching event approves payment');
$auditCount=(int)$pdo->query("SELECT COUNT(*) FROM audit_logs WHERE event_key='payment.provider_confirmed'")->fetchColumn();
wbdv_confirm_card_payment($pdo,$event);
integration_check((int)$pdo->query("SELECT COUNT(*) FROM audit_logs WHERE event_key='payment.provider_confirmed'")->fetchColumn()===$auditCount,'Duplicate signed event is a no-op');
$metadata=json_decode($pdo->query('SELECT safe_details_json FROM payment_records WHERE order_id='.$first['id'])->fetchColumn(),true);
integration_check(($metadata['provider_confirmation']??false)===true && $metadata['livemode']===false,'Provider/test metadata persisted');
integration_check((bool)$pdo->query('SELECT verified_at FROM card_checkout_sessions WHERE order_id='.$first['id'])->fetchColumn(),'Confirmation timestamp saved');

$denied=fixture_card_order($pdo);$deniedSession='cs_'.bin2hex(random_bytes(9));
wbdv_open_card_checkout($pdo,$denied['id'],$config,fn()=>fixture_session($denied,$deniedSession));
foreach(['amount','currency','source','reference','mode','duplicate_event'] as $bad){
    $invalid=fixture_event($denied,$deniedSession);
    if($bad==='amount')$invalid['data']['attributes']['payments'][0]['attributes']['amount']=135051;
    if($bad==='currency')$invalid['data']['attributes']['payments'][0]['attributes']['currency']='USD';
    if($bad==='source')$invalid['data']['attributes']['payments'][0]['attributes']['source']['type']='gcash';
    if($bad==='reference')$invalid['data']['attributes']['reference_number']='WRONG-REF';
    if($bad==='mode')$invalid['livemode']=true;
    if($bad==='duplicate_event')$invalid['id']=$event['id'];
    integration_rejects(fn()=>wbdv_confirm_card_payment($pdo,$invalid),'Reject mismatched '.$bad);
    integration_check(fixture_order_state($pdo,$denied['id'])['payment_status']==='pending','Mismatch does not approve order');
}

$uncertain=fixture_card_order($pdo);$keys=[];
$fail=function($method,$path,$payload,$key)use(&$keys){$keys[]=$key;throw new RuntimeException('Synthetic unknown creation result');};
integration_rejects(fn()=>wbdv_open_card_checkout($pdo,$uncertain['id'],$config,$fail),'Uncertain creation stays saved');
integration_rejects(fn()=>wbdv_open_card_checkout($pdo,$uncertain['id'],$config,$fail),'Retry uncertain creation');
integration_check(count($keys)===2 && $keys[0]===$keys[1],'Uncertain retries use the same immutable idempotency key');
$pdo->exec('UPDATE card_checkout_sessions SET created_at=DATE_SUB(NOW(),INTERVAL 24 HOUR) WHERE order_id='.$uncertain['id']);
integration_rejects(fn()=>wbdv_open_card_checkout($pdo,$uncertain['id'],$config,$fail),'Old uncertain request requires reconciliation');
integration_check(count($keys)===2,'Old request makes no new provider call');

$expiredSession=fixture_session($denied,$deniedSession);$expiredSession['attributes']['status']='expired';
integration_rejects(fn()=>wbdv_open_card_checkout($pdo,$denied['id'],$config,fn()=>$expiredSession),'Expired session does not produce payable link');
$paidSession=fixture_session($denied,$deniedSession);$paidSession['attributes']['payments']=[['attributes'=>['status'=>'paid']]];
integration_rejects(fn()=>wbdv_open_card_checkout($pdo,$denied['id'],$config,fn()=>$paidSession),'Provider-paid retrieval awaits webhook without asking for another payment');
integration_check(fixture_order_state($pdo,$denied['id'])['payment_status']==='pending','Resume cannot approve from provider retrieval');

$cancelled=fixture_card_order($pdo);$cancelSession='cs_'.bin2hex(random_bytes(9));
$cancelTransport=function()use($pdo,$cancelled,$cancelSession){$pdo->beginTransaction();cancel_order_in_transaction($pdo,$cancelled['id'],null,'Fixture cancellation during session creation.');$pdo->commit();return fixture_session($cancelled,$cancelSession);};
integration_rejects(fn()=>wbdv_open_card_checkout($pdo,$cancelled['id'],$config,$cancelTransport),'Cancellation during creation never returns payable link');
integration_check($pdo->query('SELECT session_id FROM card_checkout_sessions WHERE order_id='.$cancelled['id'])->fetchColumn()===$cancelSession,'Cancelled association retained for late-payment reconciliation');
wbdv_confirm_card_payment($pdo,signed_fixture_event(fixture_event($cancelled,$cancelSession)));
$state=fixture_order_state($pdo,$cancelled['id']);
integration_check($state['fulfillment_status']==='Cancelled'&&$state['payment_status']==='approved','Late confirmed payment preserves cancellation');
integration_check((int)$pdo->query('SELECT COUNT(*) FROM refund_requests WHERE order_id='.$cancelled['id'])->fetchColumn()===1,'Late payment creates one refund review without transferring funds');

$trigger='payment_fixture_'.bin2hex(random_bytes(5));
$pdo->exec("CREATE TRIGGER $trigger BEFORE INSERT ON audit_logs FOR EACH ROW BEGIN IF NEW.event_key='payment.provider_confirmed' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Fixture rejects audit'; END IF; END");
try {
    integration_rejects(fn()=>wbdv_confirm_card_payment($pdo,signed_fixture_event(fixture_event($denied,$deniedSession))),'Audit failure rejects confirmation transaction');
    integration_check(fixture_order_state($pdo,$denied['id'])['payment_status']==='pending','Audit failure rolls back order approval');
    integration_check((int)$pdo->query('SELECT COUNT(*) FROM card_webhook_payments WHERE order_id='.$denied['id'])->fetchColumn()===0,'Audit failure rolls back deduplication insert');
} finally { $pdo->exec('DROP TRIGGER '.$trigger); }
session_destroy();
echo $checks," payment integration checks passed in isolated ",$database,". No provider requests were made.\n";
