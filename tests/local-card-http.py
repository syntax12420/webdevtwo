"""Local card simulator security/workflow checks on an owned fixture.

Run: python tests/local-card-http.py
Optional: WBDV_LOCAL_CARD_BROWSER_CHECK points to a private workspace .mjs script.
Never submits to the live store or makes payment-provider requests.
"""
from pathlib import Path
from datetime import datetime
import html
import http.cookiejar
import json
import os
import re
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request

ROOT = Path(__file__).resolve().parents[1]
PHP = r"C:\xampp\php\php.exe"
DATABASE = "wbdv_verify_" + datetime.now().strftime("%Y%m%d%H%M%S")
ENV = {**os.environ, "WBDV_DB_NAME": DATABASE,
       "WBDV_PAYMONGO_PUBLIC_KEY": "", "WBDV_PAYMONGO_SECRET_KEY": "",
       "WBDV_PAYMONGO_WEBHOOK_SECRET": "", "WBDV_APP_BASE_URL": "http://localhost/webdevtwo"}
BASE = ""
checks = 0
prepared = False
server = None
log = tempfile.TemporaryFile()


def check(condition, message):
    global checks
    if not condition:
        raise AssertionError(message)
    checks += 1


def fixture(action):
    subprocess.run([PHP, str(ROOT / "tests/fixture-database.php"), action, DATABASE],
                   cwd=ROOT, env=ENV, capture_output=True, text=True, check=True)


def sql(code):
    guard = """
    ini_set('session.save_path',sys_get_temp_dir());require 'includes/bootstrap.php';$p=db();
    if(!preg_match('/^wbdv_verify_[0-9]{14}$/',$p->query('SELECT DATABASE()')->fetchColumn())
      ||(int)$p->query('SELECT id FROM __wbdv_test_fixture')->fetchColumn()!==918273)exit(2);
    """
    result = subprocess.run([PHP, "-r", guard + code], cwd=ROOT, env=ENV,
                            capture_output=True, text=True, check=True)
    return json.loads(result.stdout) if result.stdout.strip() else None


class Client:
    def __init__(self):
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.token = ""

    def request(self, path, form=None, payload=None, csrf=True, extra_headers=None):
        headers = {}
        body = None
        if payload is not None:
            body = json.dumps(payload).encode()
            headers = {"Content-Type": "application/json", "Accept": "application/json"}
            if csrf:
                headers["X-CSRF-Token"] = self.token
        elif form is not None:
            body = urllib.parse.urlencode(form).encode()
        headers.update(extra_headers or {})
        try:
            response = self.opener.open(urllib.request.Request(BASE + path, data=body, headers=headers), timeout=20)
        except urllib.error.HTTPError as error:
            response = error
        data = response.read()
        return response.code, data.decode("utf-8", errors="replace"), response.headers

    def page(self, path):
        status, source, headers = self.request(path)
        token = re.search(r'<meta\b[^>]*name="csrf-token"[^>]*content="([^"]+)"', source)
        if token:
            self.token = html.unescape(token[1])
        return status, source, headers

    def login(self, email, password="fixture-password-123"):
        _, page, _ = self.page("/login.php")
        token = html.unescape(re.search(r'name="_csrf" value="([^"]+)"', page)[1])
        status, source, _ = self.request("/login.php", form={"_csrf": token, "email": email,
                                                           "password": password, "next": "shop.php"})
        check(status == 200 and "Invalid email or password" not in source, "Fixture customer/admin sign-in")
        self.page("/shop.php")

    def wishlist(self, payload=None, csrf=True):
        status, body, _ = self.request("/wishlist-api.php", payload=payload, csrf=csrf)
        try:
            data = json.loads(body)
        except json.JSONDecodeError as error:
            raise AssertionError("Wishlist response must be JSON, HTTP " + str(status)) from error
        return status, data


ENV['WBDV_LOCAL_CARD_TEST_MODE']='true'
ENV['WBDV_PAYMONGO_LIVE']='false'

try:
    fixture('prepare');prepared=True;fixture('users')
    sql("$p->exec('UPDATE products SET available=1,stock_qty=100 WHERE id=1');")
    with socket.socket() as sock:
        sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
    BASE=f'http://127.0.0.1:{port}'
    ENV['WBDV_APP_BASE_URL']=BASE
    server=subprocess.Popen([PHP,'-d','session.save_path='+tempfile.gettempdir(),'-d','disable_functions=curl_exec',
        '-S',f'127.0.0.1:{port}','-t',str(ROOT)],cwd=ROOT,env=ENV,stdout=log,stderr=log)
    customer=Client()
    for _ in range(60):
        try:
            if customer.request('/health.php')[0]==200:break
        except OSError:pass
        time.sleep(.1)
    customer.login('customer-one@example.test')
    _,page,_=customer.page('/checkout.php')
    check('Demo mode &mdash; no real charge' in page and '"localTest":true' in page and '"enabled":true' in page,'Checkout has a compact demo indicator without processor keys')
    check('LOCAL SIMULATOR' not in page and '4242 4242' not in page,'Checkout removes the yellow simulator instructions')
    barangays=json.loads((ROOT/'data/metro-manila-barangays.json').read_text(encoding='utf-8'))
    fields={'first_name':'Local','last_name':'Tester','email':'customer-one@example.test','phone':'09123456789',
        'address':'12 Test Street','city':'Manila','barangay':barangays['cities']['Manila'][0],
        'zip':'1000','payment_method':'card','items':[{'slug':'baby-pillow-blue','quantity':1}]}
    def create(client=customer,method='card'):
        if client is customer:
            status,_,_=client.request('/api.php?action=cart_add',payload={'slug':'baby-pillow-blue','quantity':1})
            check(status==200,'Fixture account cart receives in-stock product')
        status,body,_=client.request('/api.php?action=checkout_create',payload={**fields,'payment_method':method,'submission_key':os.urandom(24).hex()})
        check(status==200,'Local checkout creates saved order: '+body[:120])
        return json.loads(body)['order']
    def payment(order,action='local_test_pay',client=customer,csrf=True,extra=None):
        status,body,_=client.request('/paymongo-intent.php',payload={'order_ref':order['order_ref'],'action':action,**(extra or {})},csrf=csrf)
        return status,json.loads(body)
    def state(order):
        return sql("$s=$p->prepare('SELECT payment_status,fulfillment_status FROM orders WHERE id=?');$s->execute(["+str(order['id'])+"]);echo json_encode($s->fetch());")
    order=create()
    check(order['payment_status']=='pending','Saving order alone cannot mark paid')
    stock=sql("echo json_encode($p->query('SELECT stock_qty FROM products WHERE id=1')->fetchColumn());")
    for action in ['prepare','status']:
        status,data=payment(order,action)
        check(status==200 and data['intent']['local_test'] and not data['intent']['payment_confirmed'],'Preparation/status remains unpaid')
    check(state(order)['payment_status']=='pending','Read-only preparation/status preserves pending order')
    check(payment(order,csrf=False)[0]==403,'CSRF required for local test approval')
    check(payment(order,extra={'card_number':'4242424242424242'})[0]==422,'Raw card payload cannot enter application endpoint')
    stranger=Client();stranger.login('customer-two@example.test')
    check(payment(order,client=stranger)[0]==403,'Other account cannot simulate this order')
    guest=Client();guest.page('/checkout.php')
    check(payment(order,client=guest)[0]==403,'Unverified guest cannot simulate an account order')
    status,data=payment(order)
    check(status==200 and data['intent']['local_test'] and data['intent']['payment_confirmed'],'Explicit local action returns TEST PAID result')
    check(state(order)=={'payment_status':'approved','fulfillment_status':'Order Received'},'Simulation updates payment only; never auto-delivers')
    saved=sql("$s=$p->prepare('SELECT status,safe_details_json FROM payment_records WHERE order_id=?');$s->execute(["+str(order['id'])+"]);echo json_encode($s->fetch());")
    metadata=json.loads(saved['safe_details_json'])
    check(saved['status']=='approved' and metadata['provider']=='local_simulator' and metadata['simulation'] is True,'Payment record has explicit simulator identity')
    check(metadata['livemode'] is False and metadata['provider_confirmation'] is False,'Local record cannot assert real/provider confirmation')
    check('4242' not in saved['safe_details_json'],'No card number stored in payment metadata')
    check(sql("echo json_encode($p->query('SELECT stock_qty FROM products WHERE id=1')->fetchColumn());")==stock,'Payment confirmation never decrements stock twice')
    audit_before=sql("echo json_encode($p->query(\"SELECT COUNT(*) FROM audit_logs WHERE event_key='payment.local_test_paid'\")->fetchColumn());")
    check(payment(order)[1]['intent']['payment_confirmed'],'Repeated payment returns same saved result')
    check(sql("echo json_encode($p->query(\"SELECT COUNT(*) FROM audit_logs WHERE event_key='payment.local_test_paid'\")->fetchColumn());")==audit_before,'Repeated simulation adds no duplicate audit/review')
    check(sql("echo json_encode($p->query('SELECT COUNT(*) FROM card_webhook_payments')->fetchColumn());")==0,'Simulation creates no fabricated provider payment IDs')
    recognized=sql("require 'includes/sales.php';$condition=recognized_payment_sql('o');echo json_encode((int)$p->query(\"SELECT COUNT(*) FROM orders o WHERE $condition\")->fetchColumn());")
    check(recognized==0,'Local TEST PAID orders are excluded from recognized sales')
    _,receipt,_=customer.page('/receipt.php?ref='+order['order_ref'])
    check('Demo mode &mdash; no real charge' in receipt and 'Payment Approved' in receipt and 'Credit/Debit Card' in receipt,'Receipt has clean method/status and a persistent demo indication')
    _,account,_=customer.page('/account.php')
    check('Payment Approved' in account and 'Demo mode &mdash; no real charge' in account,'Account history has clean status and a demo indication')
    _,tracking,_=customer.page('/track.php?'+urllib.parse.urlencode({'ref':order['order_ref'],'email':fields['email']}))
    check('Payment Approved' in tracking and 'Demo mode &mdash; no real charge' in tracking,'Tracking has clean status and a demo indication')
    admin=Client();admin.login('admin@example.com','admin123')
    _,dashboard,_=admin.page('/admin.php')
    check('Digital Gateway Summary' in dashboard and 'Cleared Card Transactions:' in dashboard
          and 'Settled Merchant Gross:' in dashboard and 'Live settlement reports from online banking gateways. Aggregated balances reflect authorized and batch-cleared funds.' in dashboard,
          'Dashboard renders requested summary wording over the existing local fixture totals')
    _,orders,_=admin.page('/admin.php?tab=orders')
    check('Payment Approved' in orders and 'Demo mode &mdash; no real charge' not in orders,'Admin Orders has an approved badge without the removed subtext')
    def transition(order,status,client=admin,csrf=True,headers=None,**shipment):
        return client.request('/admin.php?tab=orders',form={'_csrf':client.token if csrf else '',
            'action':'order_status','order_id':order['id'],'status':status,**shipment},extra_headers=headers)
    check(transition(order,'Processing',csrf=False)[0]==403 and state(order)['fulfillment_status']=='Order Received','Demo fulfillment still requires CSRF')
    check(transition(order,'Processing',client=customer)[0]==403 and state(order)['fulfillment_status']=='Order Received','Customer cannot change fulfillment')
    staff=Client();staff.login('staff@example.test')
    check(transition(order,'Processing',client=staff)[0]==403 and state(order)['fulfillment_status']=='Order Received','Orders-view permission cannot manage demo fulfillment')
    transition(order,'Processing')
    check(state(order)['fulfillment_status']=='Processing','Admin can begin processing a paid demo order')
    denied=transition(order,'Preparing for Shipment',headers={'Host':'public.company.net'})
    check(state(order)['fulfillment_status']=='Processing' and 'verified processor confirmation' in denied[1],'Public Host cannot activate the local fulfillment exception')
    histories=sql('echo json_encode((int)$p->query("SELECT COUNT(*) FROM order_status_history WHERE order_id='+str(order['id'])+'")->fetchColumn());')
    sql("$p->exec(\"CREATE TRIGGER local_fulfillment_audit_failure BEFORE INSERT ON audit_logs FOR EACH ROW BEGIN IF NEW.event_key='order.status_changed' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Fixture audit failure'; END IF; END\");")
    transition(order,'Preparing for Shipment')
    check(state(order)['fulfillment_status']=='Processing','Demo fulfillment audit failure rolls the status change back')
    check(sql('echo json_encode((int)$p->query("SELECT COUNT(*) FROM order_status_history WHERE order_id='+str(order['id'])+'")->fetchColumn());')==histories,'Failed fulfillment adds no timeline history')
    sql("$p->exec('DROP TRIGGER local_fulfillment_audit_failure');")
    original=metadata.copy()
    for bad in [dict(original,simulation=False),dict(original,provider='paymongo'),dict(original,livemode=True),dict(original,provider_confirmation=True)]:
        sql("$p->prepare('UPDATE payment_records SET safe_details_json=? WHERE order_id=?')->execute(["+json.dumps(json.dumps(bad))+","+str(order['id'])+"]);")
        transition(order,'Preparing for Shipment')
        check(state(order)['fulfillment_status']=='Processing','Incorrect simulation metadata cannot authorize fulfillment')
    sql("$p->prepare('UPDATE payment_records SET safe_details_json=?,amount=0 WHERE order_id=?')->execute(["+json.dumps(json.dumps(original))+","+str(order['id'])+"]);")
    transition(order,'Preparing for Shipment')
    check(state(order)['fulfillment_status']=='Processing','Wrong saved amount cannot use local fulfillment exception')
    sql("$p->prepare('UPDATE payment_records SET amount=? WHERE order_id=?')->execute(["+json.dumps(str(order['total']))+","+str(order['id'])+"]);")
    for overrides in [{'WBDV_LOCAL_CARD_TEST_MODE':'false'},{'WBDV_PAYMONGO_LIVE':'true'},
                      {'WBDV_PAYMONGO_SECRET_KEY':'sk_live_fixture_only_denied'}]:
        guard="""
        ini_set('session.save_path',sys_get_temp_dir());require 'includes/order_workflow.php';$p=db();
        if(!preg_match('/^wbdv_verify_[0-9]{14}$/',$p->query('SELECT DATABASE()')->fetchColumn())
            ||(int)$p->query('SELECT id FROM __wbdv_test_fixture')->fetchColumn()!==918273)exit(2);
        $_SERVER['REMOTE_ADDR']='127.0.0.1';$_SERVER['SERVER_ADDR']='127.0.0.1';
        """+"$_SERVER['HTTP_HOST']="+json.dumps(urllib.parse.urlsplit(BASE).netloc)+";"+"""
        $actor=(int)$p->query("SELECT id FROM users WHERE email='admin@example.com'")->fetchColumn();
        $p->beginTransaction();$denied=false;
        try{transition_order_in_transaction($p,"""+str(order['id'])+""",'Preparing for Shipment',$actor);}
        catch(RuntimeException $error){$denied=str_contains($error->getMessage(),'verified processor confirmation');}
        finally{if($p->inTransaction())$p->rollBack();}
        echo json_encode($denied);
        """
        result=subprocess.run([PHP,'-r',guard],cwd=ROOT,env={**ENV,**overrides},capture_output=True,text=True,check=True)
        check(json.loads(result.stdout) is True,'Disabled mode/live mode/live keys cannot permit demo fulfillment')
    for stage in ['Preparing for Shipment','Waiting for Courier Pickup']:
        response=transition(order,stage)
        check(state(order)['fulfillment_status']==stage and 'Order fulfillment status saved.' in response[1],'Admin demo fulfillment succeeds: '+stage)
    transition(order,'Shipped')
    check(state(order)['fulfillment_status']=='Waiting for Courier Pickup','Courier details are still required before shipping')
    for stage in ['Shipped','In Transit','Delivered']:
        response=transition(order,stage,courier_name='Demo Courier',courier_tracking_number='DEMO-LOCAL-001')
        check(state(order)['fulfillment_status']==stage and 'Order fulfillment status saved.' in response[1],'Admin demo fulfillment succeeds: '+stage)
    audits=sql('echo json_encode((int)$p->query("SELECT COUNT(*) FROM audit_logs WHERE event_key=\'order.status_changed\' AND JSON_EXTRACT(details_json,\'$.order_id\')='+str(order['id'])+'")->fetchColumn());')
    check(audits==6,'All six fulfillment changes commit their audit records')
    pending=create()
    transition(pending,'Processing');transition(pending,'Preparing for Shipment')
    check(state(pending)['fulfillment_status']=='Processing' and state(pending)['payment_status']=='pending','Mode alone cannot fulfill an unpaid order')
    cancelled=create();sql("$p->exec(\"UPDATE orders SET fulfillment_status='Cancelled' WHERE id="+str(cancelled['id'])+"\");")
    check(payment(cancelled)[0]==503 and state(cancelled)['payment_status']=='pending','Cancelled order cannot be paid by simulator')
    cod=create(method='cod')
    check(payment(cod)[0]==503 and state(cod)['payment_status']=='cod_pending','Simulator cannot approve a COD order')
    attempted=create()
    sql("$p->prepare('INSERT INTO card_payment_intents(order_id,request_key,request_json,expected_amount,livemode,merchant_key_hash) VALUES (?,?,?,1,0,?)')->execute(["+str(attempted['id'])+",str_repeat('a',64),'{}',str_repeat('b',64)]);")
    check(payment(attempted)[0]==503 and state(attempted)['payment_status']=='pending','Existing processor attempt cannot become a simulated payment')
    failure=create()
    sql("$p->exec(\"CREATE TRIGGER local_test_audit_failure BEFORE INSERT ON audit_logs FOR EACH ROW BEGIN IF NEW.event_key='payment.local_test_paid' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Fixture audit failure'; END IF; END\");")
    check(payment(failure)[0]==503 and state(failure)['payment_status']=='pending','Audit failure rolls payment approval back')
    sql("$p->exec('DROP TRIGGER local_test_audit_failure');")
    check(payment(failure)[0]==200,'Failed local payment can be retried after rollback')
    guest_order=create(client=guest)
    check(payment(guest_order,client=guest)[0]==200,'Checkout guest grant permits its own local simulation')
    response=customer.opener.open(BASE+'/invoice.php?ref='+order['order_ref'],timeout=20)
    pdf=response.read()
    check(response.headers.get_content_type()=='application/pdf' and pdf.startswith(b'%PDF-'),'Simulated completed order can download invoice')
    import sys,io
    sys.path.insert(0,str(ROOT/'storage/private/deployment/pdf-verification'))
    try:
        from pypdf import PdfReader
    except ImportError:
        PdfReader=None
    if PdfReader:
        text='\n'.join(page.extract_text() for page in PdfReader(io.BytesIO(pdf),strict=True).pages)
        check('Demo mode - no real charge' in text and 'Payment Approved' in text and 'Credit/Debit Card' in text,'PDF has clean payment labels and a persistent demo indication')
    # Do not permit a Host header or remote-site URL to activate local behavior.
    request=urllib.request.Request(BASE+'/paymongo-intent.php',data=json.dumps({'order_ref':order['order_ref'],'action':'local_test_pay'}).encode(),headers={'Host':'public.company.net','Content-Type':'application/json','X-CSRF-Token':customer.token})
    try: response=customer.opener.open(request,timeout=20)
    except urllib.error.HTTPError as error: response=error
    check(response.status in [403,503],'Public Host cannot use the local payment path')
    hook=os.environ.get('WBDV_LOCAL_CARD_BROWSER_CHECK','')
    if hook:
        script=Path(hook).resolve(strict=True)
        assert script.is_relative_to((ROOT/'storage/private/deployment').resolve()) and script.suffix=='.mjs'
        subprocess.run(['node',str(script),BASE],cwd=ROOT,env=ENV,check=True)
    print(f'{checks} local simulator HTTP/database/PDF checks passed in isolated {DATABASE}. No provider calls.')
finally:
    if server is not None:server.terminate();server.wait(timeout=10)
    log.seek(0);content=log.read();log.close()
    if prepared:fixture('drop')
    if b'PHP Fatal error' in content or b'PHP Warning' in content:raise AssertionError('PHP warning/fatal error in fixture server')
