<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('session.save_path', sys_get_temp_dir());
require_once dirname(__DIR__) . '/includes/order-maintenance.php';
require_once dirname(__DIR__) . '/includes/payment-reconciliation.php';
require_once dirname(__DIR__) . '/includes/sales.php';
$pdo=db(); $database=$argv[1] ?? '';
if (!preg_match('/\Awbdv_verify_[0-9]{14}\z/', $database) || $pdo->query('SELECT DATABASE()')->fetchColumn() !== $database
    || (int)$pdo->query('SELECT id FROM __wbdv_test_fixture')->fetchColumn() !== 918273) throw new RuntimeException('Refusing a nonfixture database.');
$checks=0;
$pdo->exec('UPDATE products SET stock_qty=1000 WHERE id=1');
function ops_check(bool $condition, string $label): void { global $checks; if (!$condition) throw new RuntimeException('FAIL: ' . $label); ++$checks; }
function ops_reject(callable $call, string $label): void { $failed=false; try { $call(); } catch (Throwable $e) { $failed=true; } ops_check($failed, $label); }
function ops_stock(PDO $pdo): int { return (int)$pdo->query('SELECT stock_qty FROM products WHERE id=1')->fetchColumn(); }
function ops_state(PDO $pdo, int $id): array { $s=$pdo->prepare('SELECT payment_status,fulfillment_status FROM orders WHERE id=?'); $s->execute([$id]); return $s->fetch(); }
function ops_order(PDO $pdo, string $method='gcash', string $status='pending', int $age=25, bool $history=true): int {
    $pdo->prepare("INSERT INTO orders(order_ref,customer_name,customer_email,phone,address,barangay,city,zip_code,subtotal,shipping_fee,total,payment_method,payment_status,created_at) VALUES (?,'Fixture Customer','ops@example.test','09123456789','12 Fixture St','Barangay 1','Manila','1000',100,0,100,?,?,DATE_SUB(NOW(),INTERVAL ? HOUR))")
        ->execute(['OPS-'.bin2hex(random_bytes(8)), $method, $status, $age]);
    $id=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO payment_records(order_id,transaction_ref,payment_method,status,amount,safe_details_json) VALUES (?,?,?,?,100,'{}')")
        ->execute([$id, 'OPSPAY-'.bin2hex(random_bytes(8)), $method, $status]);
    $pdo->prepare("INSERT INTO order_items(order_id,product_id,product_slug,product_name,image_path,unit_price,quantity,line_total) VALUES (?,1,'fixture','Fixture','images/fixture.jpg',50,2,100)")->execute([$id]);
    $pdo->exec('UPDATE products SET stock_qty=stock_qty-2 WHERE id=1');
    if ($history) $pdo->prepare("INSERT INTO order_status_history(order_id,status,note) VALUES (?,'Order Received','Order placed; inventory reserved.')")->execute([$id]);
    return $id;
}
function ops_receipt(PDO $pdo, int $id): void {
    $pdo->prepare("INSERT INTO payment_receipts(order_id,storage_path,original_name,mime_type,file_size_bytes) VALUES (?,'private-fixture','proof.png','image/png',8)")->execute([$id]);
}
function ops_failure(PDO $pdo, bool $enable): void {
    $pdo->exec('DROP TRIGGER IF EXISTS ops_audit_failure');
    if ($enable) $pdo->exec("CREATE TRIGGER ops_audit_failure BEFORE INSERT ON audit_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='OPS_INTERNAL_SQL_SENTINEL'");
}

// Exact record reconciliation, including audit rollback and the optional SQL path.
$pdo->exec("INSERT INTO orders(id,order_ref,customer_name,customer_email,phone,address,barangay,city,zip_code,subtotal,shipping_fee,total,payment_method,payment_status,fulfillment_status) VALUES (8,'OPS-LEGACY8','Fixture','legacy@example.test','09123456789','12 Fixture St','Barangay 1','Manila','1000',1020,70,1090,'gcash','succeeded','Delivered')");
$pdo->exec("INSERT INTO payment_records(order_id,transaction_ref,payment_method,status,amount,safe_details_json) VALUES (8,'OPS-LEGACY-PAY8','gcash','pending',1090,'{}')");
ops_check(legacy_gcash_order8_snapshot($pdo)['eligible'], 'Legacy target identified');
$stock=ops_stock($pdo);
ops_reject(fn()=>reconcile_legacy_gcash_order8($pdo,false,'Verified fixture receipt'), 'Unverified collection rejected');
ops_reject(fn()=>reconcile_legacy_gcash_order8($pdo,true,''), 'Missing evidence rejected');
$pdo->exec('UPDATE orders SET total=1091 WHERE id=8');
ops_reject(fn()=>reconcile_legacy_gcash_order8($pdo,true,'Verified fixture receipt'), 'Wrong amount rejected');
$pdo->exec('UPDATE orders SET total=1090 WHERE id=8');
ops_failure($pdo,true);
ops_reject(fn()=>reconcile_legacy_gcash_order8($pdo,true,'Verified fixture receipt'), 'Failed correction audit rejected');
ops_check(legacy_gcash_order8_snapshot($pdo)['eligible'] && (int)$pdo->query('SELECT COUNT(*) FROM payment_review_events WHERE order_id=8')->fetchColumn()===0, 'Correction audit failure rolls back payment and review');
ops_failure($pdo,false);
ops_check(reconcile_legacy_gcash_order8($pdo,true,'Verified fixture receipt')['changed'], 'Verified correction commits');
ops_check(legacy_gcash_order8_snapshot($pdo)['already_reconciled'], 'Both statuses, review, audit and metadata agree');
ops_check((int)$pdo->query('SELECT COUNT(*) FROM orders o WHERE o.id=8 AND '.recognized_payment_sql('o'))->fetchColumn()===1, 'Corrected GCash is recognized in sales');
ops_check(ops_stock($pdo)===$stock && ops_state($pdo,8)['fulfillment_status']==='Delivered', 'Correction preserves inventory and delivery');
ops_check(!reconcile_legacy_gcash_order8($pdo,true,'Verified fixture receipt')['changed'], 'Correction is idempotent');
// Rewind only this fixture record to exercise the shipped SQL equivalent.
$reset=function()use($pdo){$pdo->exec("DELETE FROM payment_review_events WHERE order_id=8");$pdo->exec("DELETE FROM audit_logs WHERE event_key='payment.legacy_gcash_reconciled'");$pdo->exec("UPDATE orders SET payment_status='succeeded' WHERE id=8");$pdo->exec("UPDATE payment_records SET status='pending',safe_details_json='{}' WHERE order_id=8");};
$reset();
$sql=file_get_contents(dirname(__DIR__).'/database/reconcile_order8.sql');
$start=strpos($sql,'CREATE PROCEDURE');$end=strpos($sql,'END$$',$start);
$pdo->exec(substr($sql,$start,$end-$start+3));
$call=function(bool $verified)use($pdo){$q=$pdo->prepare('CALL reconcile_verified_gcash_order8(?,?)');try{$q->execute([$verified?1:0,'Verified SQL fixture collection']);return $q->fetchColumn();}finally{$q->closeCursor();}};
ops_reject(fn()=>$call(false), 'SQL requires collection verification');
ops_failure($pdo,true);ops_reject(fn()=>$call(true), 'SQL requires successful audit');ops_failure($pdo,false);
ops_check(legacy_gcash_order8_snapshot($pdo)['eligible'], 'SQL rollback preserves source state');
ops_check($call(true)==='reconciled' && legacy_gcash_order8_snapshot($pdo)['already_reconciled'], 'SQL correction matches PHP and recognized sales');
ops_check($call(true)==='already_reconciled', 'SQL repeat is idempotent');

// Reservations: untouched evidence and ambiguous history must remain held.
$eligible=[ops_order($pdo),ops_order($pdo,'gcash','rejected')];
$young=ops_order($pdo,'gcash','pending',23);
$shipped=ops_order($pdo);$pdo->exec("UPDATE orders SET fulfillment_status='Shipped' WHERE id=$shipped");
$approved=ops_order($pdo,'gcash','approved');
$receipt=ops_order($pdo);ops_receipt($pdo,$receipt);
$amount=ops_order($pdo);$pdo->exec("UPDATE payment_records SET amount=101 WHERE order_id=$amount");
$noHistory=ops_order($pdo,'gcash','pending',25,false);
$array=ops_order($pdo);$pdo->exec("UPDATE payment_records SET safe_details_json='[]' WHERE order_id=$array");
$null=ops_order($pdo);$pdo->exec("UPDATE payment_records SET safe_details_json='null' WHERE order_id=$null");
$past=ops_order($pdo);$pdo->prepare("INSERT INTO payment_records(order_id,transaction_ref,payment_method,status,amount,safe_details_json) VALUES (?,?,'gcash','pending',100,'{}')")->execute([$past,'LATER-'.bin2hex(random_bytes(8))]);
$pdo->exec("UPDATE payment_records SET status='approved' WHERE order_id=$past ORDER BY id ASC LIMIT 1");
$historyArray=ops_order($pdo);$pdo->prepare("INSERT INTO payment_records(order_id,transaction_ref,payment_method,status,amount,safe_details_json) VALUES (?,?,'gcash','pending',100,'{}')")->execute([$historyArray,'LATER-'.bin2hex(random_bytes(8))]);
$pdo->exec("UPDATE payment_records SET safe_details_json='[]' WHERE order_id=$historyArray ORDER BY id ASC LIMIT 1");
$review=ops_order($pdo);$pdo->exec("INSERT INTO payment_review_events(order_id,to_status,action_key) VALUES ($review,'approved','prior_approval')");
$stock=ops_stock($pdo);$audits=(int)$pdo->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn();
$preview=expire_unpaid_gcash_orders($pdo,100);
ops_check($preview['eligible']===$eligible && !$preview['expired'], 'Preview identifies exactly the two safe reservations');
ops_check(ops_stock($pdo)===$stock && (int)$pdo->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn()===$audits, 'Preview changes neither stock nor audit');
$applied=expire_unpaid_gcash_orders($pdo,100,true);
ops_check($applied['expired']===$eligible && !$applied['errors'], 'Eligible reservations expire');
ops_check(ops_stock($pdo)===$stock+4, 'Reserved quantities restored exactly');
foreach ($eligible as $id) ops_check(ops_state($pdo,$id)['fulfillment_status']==='Cancelled', 'Expired order is cancelled');
foreach ([$young,$shipped,$approved,$receipt,$amount,$noHistory,$array,$null,$past,$historyArray,$review] as $id) ops_check(ops_state($pdo,$id)['fulfillment_status']!=='Cancelled', 'Protected or ambiguous order is not cancelled');
ops_check((int)$pdo->query("SELECT COUNT(*) FROM audit_logs WHERE event_key='order.gcash_reservation_expired'")->fetchColumn()===2, 'Each expiry has a strict audit');
$stock=ops_stock($pdo);ops_check(!expire_unpaid_gcash_orders($pdo,100,true)['expired'] && ops_stock($pdo)===$stock, 'Repeated expiry cannot double-release stock');
$fail=ops_order($pdo);$stock=ops_stock($pdo);ops_failure($pdo,true);
ops_check(count(expire_unpaid_gcash_orders($pdo,100,true)['errors'])===1, 'Per-order expiry failure is reported');
ops_check(ops_state($pdo,$fail)['fulfillment_status']==='Order Received' && ops_stock($pdo)===$stock, 'Audit failure rolls back cancellation and stock');
ops_failure($pdo,false);ops_check(expire_unpaid_gcash_orders($pdo,100,true)['expired']===[$fail], 'Expiry retries after transient audit failure');
$last=ops_order($pdo);$page=expire_unpaid_gcash_orders($pdo,1,false);
ops_check($page['more'] && count($page['held'])===1, 'Bounded first page may hold an old order');
ops_check(expire_unpaid_gcash_orders($pdo,100,false,$historyArray)['eligible']===[$last], 'Keyset cursor reaches later eligible orders');
ops_reject(fn()=>expire_unpaid_gcash_orders($pdo,0), 'Zero batch size rejected');
ops_reject(fn()=>expire_unpaid_gcash_orders($pdo,101), 'Oversize batch rejected');

// Browser-independent confirmation. Every provider response is a local fixture.
$config=['paymongo_secret_key'=>'sk_test_fixtureonly12345678','paymongo_public_key'=>'pk_test_fixtureonly12345678',
    'paymongo_live'=>false,'paymongo_confirmation_mode'=>'api','paymongo_auto_processing'=>true,'local_card_test_mode'=>false,
    'app_base_url'=>'https://payments-fixture.company.net'];
$intents=[];$outcomes=[];
for($n=0;$n<3;$n++){
    $id=ops_order($pdo,'card');$intentId='pi_'.bin2hex(random_bytes(8));$ref=$pdo->query("SELECT order_ref FROM orders WHERE id=$id")->fetchColumn();
    $intent=['id'=>$intentId,'type'=>'payment_intent','attributes'=>['amount'=>10000,'currency'=>'PHP','payment_method_allowed'=>['card'],
        'capture_type'=>'automatic','livemode'=>false,'status'=>'awaiting_payment_method','client_key'=>$intentId.'_client_'.str_repeat('x',25),'metadata'=>['order_ref'=>$ref]]];
    wbdv_open_card_intent($pdo,$id,$config,fn()=>$intent);
    $intents[$intentId]=$intent;$outcomes[$id]=$intentId;
}
$ids=array_keys($outcomes);$calls=[];$transport=function($method,$path,$payload,$key)use(&$calls,$pdo,$intents,$outcomes,$ids){
    ops_check(!$pdo->inTransaction(), 'Background provider request holds no DB lock');
    ops_check($method==='GET' && $payload===null && $key===null, 'Background job can only retrieve existing attempts');
    $calls[]=$path;
    if(str_starts_with($path,'/v1/payments/')){
        $paymentId=basename($path);$intentId='pi_'.substr($paymentId,4);
        return ['id'=>$paymentId,'type'=>'payment','attributes'=>['payment_intent_id'=>$intentId,'status'=>'paid','amount'=>10000,'currency'=>'PHP','livemode'=>false,'source'=>['type'=>'card','last4'=>'4242']]];
    }
    $intentId=basename($path);
    if($intentId===$outcomes[$ids[0]])throw new RuntimeException('Fixture transient provider timeout');
    $intent=$intents[$intentId];
    if($intentId===$outcomes[$ids[1]]){$intent['attributes']['status']='succeeded';$intent['attributes']['payments']=[['id'=>'pay_'.substr($intentId,3),'attributes'=>['status'=>'paid']]];}
    return $intent;
};
$calls=[];$preview=reconcile_pending_card_orders($pdo,100,false,0,$config,$transport);
ops_check($preview['eligible']===$ids && !$calls, 'Card preview makes no provider request');
$result=reconcile_pending_card_orders($pdo,100,true,0,$config,$transport);
ops_check($result['confirmed']===[$ids[1]] && $result['pending']===[$ids[2]] && count($result['errors'])===1, 'One provider failure does not block later confirmations');
ops_check(ops_state($pdo,$ids[1])===['payment_status'=>'approved','fulfillment_status'=>'Processing'], 'Verified payment and processing commit independently of browser');
ops_check(ops_state($pdo,$ids[0])['payment_status']==='pending' && ops_state($pdo,$ids[2])['payment_status']==='pending', 'Timeout and unpaid intents stay pending');
$details=json_decode($pdo->query("SELECT safe_details_json FROM payment_records WHERE order_id={$ids[1]} ORDER BY id DESC LIMIT 1")->fetchColumn(),true);
ops_check($details['provider_confirmation']===true && $details['confirmation_source']==='server_api' && $details['livemode']===false, 'Saved confirmation retains verified source and sandbox identity');
$repeat=reconcile_pending_card_orders($pdo,100,true,0,$config,$transport);
ops_check(!$repeat['confirmed'], 'Already confirmed orders are not processed again');
$local=$config;$local['local_card_test_mode']=true;
ops_check(reconcile_pending_card_orders($pdo,100,true,0,$local,$transport)['reason']==='local_simulation_enabled', 'Simulation is not reconciled as processor payment');
$webhook=$config;$webhook['paymongo_confirmation_mode']='webhook';
ops_check(reconcile_pending_card_orders($pdo,100,true,0,$webhook,$transport)['reason']==='api_confirmation_mode_required', 'Existing webhook mode is not silently changed');
echo $checks," backend reservation/reconciliation checks passed.\n";
