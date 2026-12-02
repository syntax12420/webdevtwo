<?php
declare(strict_types=1);

/** Explicit local simulation only. These records never assert provider confirmation. */
function local_card_test_config_valid(array $config): bool
{
    if (($config['local_card_test_mode'] ?? false) !== true
        || ($config['paymongo_live'] ?? null) !== false) return false;
    foreach (['paymongo_public_key'=>'pk_test_', 'paymongo_secret_key'=>'sk_test_'] as $key=>$prefix) {
        $value=$config[$key]??'';
        if (!is_string($value) || ($value!=='' && !str_starts_with($value,$prefix))) return false;
    }
    $base=$config['app_base_url']??null;
    if (!is_string($base) || !filter_var($base,FILTER_VALIDATE_URL)) return false;
    $url=parse_url($base);
    return in_array($url['scheme']??'', ['http','https'],true)
        && in_array(strtolower($url['host']??''), ['localhost','127.0.0.1','[::1]'],true)
        && !isset($url['user']) && !isset($url['pass']) && !isset($url['query']) && !isset($url['fragment'])
        && !str_contains(rawurldecode($url['path']??''),'..')
        && !preg_match('/[\x00-\x20\x7f]/',$base);
}

function local_card_test_enabled(?array $config=null, ?array $server=null): bool
{
    $config??=app_config();$server??=$_SERVER;
    if (!local_card_test_config_valid($config)) return false;
    $loopback=['127.0.0.1','::1'];
    if (!in_array($server['REMOTE_ADDR']??'', $loopback,true)) return false;
    if (isset($server['SERVER_ADDR']) && !in_array($server['SERVER_ADDR'],$loopback,true)) return false;
    // Do not trust Forwarded/X-Forwarded-For to enable a development payment path.
    $authority=$server['HTTP_HOST']??'';
    $base=parse_url($config['app_base_url']);
    $expected=strtolower($base['host']).(isset($base['port'])?':'.$base['port']:'');
    return is_string($authority) && strtolower($authority)===$expected;
}

function local_card_simulation_metadata(mixed $details): bool
{
    return is_array($details) && ($details['provider']??'')==='local_simulator'
        && ($details['simulation']??false)===true && ($details['livemode']??null)===false
        && ($details['provider_confirmation']??null)===false;
}

/** Batch saved-state labels; no extra per-order query when drawing order lists. */
function local_card_test_order_ids(PDO $pdo,array $ids): array
{
    $ids=array_values(array_unique(array_filter(array_map('intval',$ids),fn($id)=>$id>0)));
    if (!$ids) return [];
    $marks=implode(',',array_fill(0,count($ids),'?'));
    $query=$pdo->prepare("SELECT pr.order_id,pr.safe_details_json FROM payment_records pr
        JOIN orders o ON o.id=pr.order_id AND o.payment_method='card' AND o.payment_status='approved'
        WHERE pr.order_id IN ($marks) AND pr.payment_method='card' AND pr.status='approved'
        AND pr.id=(SELECT MAX(p2.id) FROM payment_records p2 WHERE p2.order_id=pr.order_id AND p2.payment_method='card')");
    $query->execute($ids);$result=[];
    foreach($query as $row) {
        if(local_card_simulation_metadata(json_decode((string)$row['safe_details_json'],true)))$result[(int)$row['order_id']]=true;
    }
    return $result;
}

function local_card_test_dashboard(PDO $pdo): array
{
    $query=$pdo->query("SELECT o.id,o.total,pr.safe_details_json FROM orders o
        JOIN payment_records pr ON pr.order_id=o.id AND pr.payment_method='card'
        AND pr.id=(SELECT MAX(p2.id) FROM payment_records p2 WHERE p2.order_id=o.id AND p2.payment_method='card')
        WHERE o.payment_method='card' AND o.payment_status='approved' AND pr.status='approved'
        AND o.fulfillment_status<>'Cancelled'");
    $count=0;$cents=0;
    foreach($query as $row) {
        if(local_card_simulation_metadata(json_decode((string)$row['safe_details_json'],true))) {
            ++$count;$cents+=money_to_cents((string)$row['total']);
        }
    }
    return ['count'=>$count,'total_cents'=>$cents];
}

/** Called only after CSRF + saved-order ownership checks in paymongo-intent.php. */
function local_card_test_intent(PDO $pdo,int $orderId,bool $pay,?int $actorId=null): array
{
    if(!local_card_test_enabled())throw new RuntimeException('Local card simulation is unavailable on this request.');
    $pdo->beginTransaction();
    try {
        $find=$pdo->prepare('SELECT * FROM orders WHERE id=? FOR UPDATE');$find->execute([$orderId]);$order=$find->fetch();
        if(!$order || $order['payment_method']!=='card' || $order['fulfillment_status']==='Cancelled') {
            throw new RuntimeException('This saved order cannot receive a local test payment.');
        }
        foreach(['card_payment_intents','card_checkout_sessions'] as $table) {
            $attempt=$pdo->prepare('SELECT order_id FROM '.$table.' WHERE order_id=? LIMIT 1 FOR UPDATE');$attempt->execute([$orderId]);
            if($attempt->fetchColumn())throw new RuntimeException('This order already has a processor attempt. Start a new local test order.');
        }
        $find=$pdo->prepare("SELECT * FROM payment_records WHERE order_id=? AND payment_method='card' ORDER BY id DESC LIMIT 1 FOR UPDATE");
        $find->execute([$orderId]);$record=$find->fetch();
        if(!$record || money_to_cents((string)$record['amount'])!==money_to_cents((string)$order['total'])) {
            throw new RuntimeException('The saved payment amount does not match this order.');
        }
        $paid=$order['payment_status']==='approved' && $record['status']==='approved'
            && local_card_simulation_metadata(json_decode((string)$record['safe_details_json'],true));
        if(!$paid && !in_array($order['payment_status'],['pending','awaiting_verification'],true)) {
            throw new RuntimeException('This order is not awaiting a local test payment.');
        }
        if($pay && !$paid) {
            $safe=['provider'=>'local_simulator','simulation'=>true,'provider_confirmation'=>false,
                'livemode'=>false,'local_test_id'=>'localtest_'.$orderId];
            $pdo->prepare("UPDATE orders SET payment_status='approved',updated_at=NOW() WHERE id=?")->execute([$orderId]);
            $pdo->prepare("UPDATE payment_records SET status='approved',safe_details_json=?,updated_at=NOW() WHERE id=?")
                ->execute([json_encode($safe,JSON_THROW_ON_ERROR),(int)$record['id']]);
            $pdo->prepare("INSERT INTO payment_review_events(order_id,payment_record_id,from_status,to_status,action_key,actor_user_id)
                VALUES (?,?,?,'approved','local_test_paid',?)")->execute([$orderId,(int)$record['id'],$order['payment_status'],$actorId]);
            insert_audit_in_transaction($pdo,$actorId,'payment.local_test_paid',!empty($order['user_id'])?(int)$order['user_id']:null,
                ['order_id'=>$orderId,'amount'=>(string)$order['total']]+$safe);
            if(!empty($order['user_id']))create_customer_notification($pdo,(int)$order['user_id'],'local_test_payment',
                'Payment Approved','Order '.$order['order_ref'].' is ready for processing. Demo mode - no real charge.',
                'order',$orderId,$order['order_ref'],'local-test-paid:'.$orderId);
            $paid=true;
        }
        $pdo->commit();
        return ['local_test'=>true,'intent_id'=>'localtest_'.$orderId,'status'=>$paid?'succeeded':'awaiting_payment_method',
            'payment_confirmed'=>$paid,'order_status'=>$order['fulfillment_status'],'public_key'=>'','client_key'=>''];
    } catch(Throwable $error) {
        if($pdo->inTransaction())$pdo->rollBack();throw $error;
    }
}
