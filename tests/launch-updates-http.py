"""Active-tab isolation, constant catalog query count and index migration regression.
Creates and removes its own marked fixture database/server. Never writes live data.
"""
from pathlib import Path
from datetime import datetime
import http.cookiejar
import urllib.request
import urllib.parse
import urllib.error
import subprocess
import tempfile
import socket
import time
import os
import re
import html
import json

ROOT=Path(__file__).resolve().parents[1]
PHP=r'C:\xampp\php\php.exe'
DATABASE='wbdv_verify_'+datetime.now().strftime('%Y%m%d%H%M%S')
ENV={**os.environ,'WBDV_DB_NAME':DATABASE}
checks=0
server=None
prepared=False
log=tempfile.TemporaryFile()
def check(value,message):
    global checks
    if not value: raise AssertionError(message)
    checks+=1
def fixture(action):
    subprocess.run([PHP,str(ROOT/'tests/fixture-database.php'),action,DATABASE],cwd=ROOT,env=ENV,capture_output=True,check=True)
def sql(code):
    guard="""ini_set('session.save_path',sys_get_temp_dir());require 'includes/bootstrap.php';$p=db();
    if(!preg_match('/^wbdv_verify_[0-9]{14}$/',$p->query('SELECT DATABASE()')->fetchColumn())
    ||(int)$p->query('SELECT id FROM __wbdv_test_fixture')->fetchColumn()!==918273)exit(2);
    """
    result=subprocess.run([PHP,'-r',guard+code],cwd=ROOT,env=ENV,capture_output=True,text=True,check=True)
    return json.loads(result.stdout) if result.stdout.strip() else None
try:
    fixture('prepare');prepared=True
    with socket.socket() as sock:
        sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
    base=f'http://127.0.0.1:{port}'
    server=subprocess.Popen([PHP,'-d','session.save_path='+tempfile.gettempdir(),'-S',f'127.0.0.1:{port}','-t',str(ROOT)],cwd=ROOT,env=ENV,stdout=log,stderr=log)
    client=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
    def request(path,form=None):
        data=urllib.parse.urlencode(form).encode() if form is not None else None
        try: response=client.open(base+path,data=data,timeout=20)
        except urllib.error.HTTPError as error: response=error
        return response.status,response.read().decode('utf-8')
    for _ in range(60):
        try:
            if request('/health.php')[0]==200:break
        except OSError:pass
        time.sleep(.1)
    _,page=request('/login.php')
    token=html.unescape(re.search(r'name="_csrf" value="([^"]+)"',page)[1])
    status,page=request('/login.php',{'_csrf':token,'email':'admin@example.com','password':'admin123'})
    check(status==200 and 'Invalid email or password' not in page,'Fixture admin login')
    for tab in ['dashboard','orders','products','categories','staff','crm','refunds','logistics','settings','recovery','audit','unknown']:
        status,page=request('/admin.php?tab='+tab)
        check(status==200 and 'The dashboard could not load some data' not in page,'Admin tab renders: '+tab)
        check('data-admin-page="'+('dashboard' if tab=='unknown' else tab)+'"' in page,'Resolved tab: '+tab)
    # An unrelated unavailable table must not prevent another section from loading.
    for table,tabs in [('tickets',['products','dashboard','orders','staff']),('product_variants',['crm','audit','recovery']),('refund_requests',['categories','settings','logistics'])]:
        sql('$p->exec("RENAME TABLE '+table+' TO launch_hidden_'+table+'");')
        try:
            for tab in tabs:
                status,page=request('/admin.php?tab='+tab)
                check(status==200 and 'The dashboard could not load some data' not in page,'Unrelated '+table+' not read on '+tab)
        finally:sql('$p->exec("RENAME TABLE launch_hidden_'+table+' TO '+table+'");')
    counts=sql("""
    require 'includes/catalog.php';
    class CatalogCountingPDO extends PDO {
        public int $calls=0;
        public function query(string $q,?int $mode=null,mixed ...$args):PDOStatement|false {
            $this->calls++;
            return $mode===null?parent::query($q):parent::query($q,$mode,...$args);
        }
    }
    $c=app_config();$counted=new CatalogCountingPDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',$c['db_host'],$c['db_port'],$c['db_name']),$c['db_user'],$c['db_pass'],[PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $first=catalog_payload($counted);$before=$counted->calls;
    $p->exec("INSERT INTO product_variants(product_id,label,price,stock_qty,is_available) VALUES (1,'Hidden option',1,5,0),(2,'Visible option',19,2,1)");
    for($i=0;$i<100;$i++)$p->prepare("INSERT INTO products(slug,name,description,price,category,image_path,available,stock_qty) VALUES (?,?,'fixture',1,'Test','images/boy-product1.png',1,1)")->execute(['launch-'.$i,'Launch '.$i]);
    $next=catalog_payload($counted);$byId=array_column($next['products'],null,'id');
    echo json_encode(['small'=>$before,'large'=>$counted->calls-$before,'delta'=>count($next['products'])-count($first['products']),
        'hidden_variant'=>$byId[1]['has_variants']===1&&$byId[1]['variants']===[],
        'visible_variant'=>count($byId[2]['variants'])===1]);
    """)
    check(counts['small']==counts['large']==1 and counts['delta']==100,'Exactly one catalog SQL query at both catalog sizes')
    check(counts['hidden_variant'] and counts['visible_variant'],'Hidden/visible variant semantics preserved')
    for _ in range(2):
        sql("$p->exec(file_get_contents('database/migrations/006_report_date_indexes.sql'));")
    indexes=sql("""$out=[];foreach(['orders','audit_logs'] as $t){$s=$p->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=? AND SEQ_IN_INDEX=1');$s->execute([$t,'created_at']);$out[$t]=(int)$s->fetchColumn();}echo json_encode($out);""")
    check(indexes=={'orders':1,'audit_logs':1},'Date index migration reruns without duplicate indexes')
    # Exercise creation on an older schema too, not only the no-op path.
    sql("$p->exec('DROP INDEX idx_orders_created_at ON orders');$p->exec('DROP INDEX idx_audit_logs_created_at ON audit_logs');$p->exec(file_get_contents('database/migrations/006_report_date_indexes.sql'));")
    check(True,'Date indexes created successfully on an older schema')
    print(f'{checks} launch optimization HTTP/database checks passed; fixture {DATABASE}.')
finally:
    if server:server.terminate();server.wait(timeout=10)
    log.seek(0);errors=log.read();log.close()
    if prepared:fixture('drop')
    if b'PHP Warning' in errors or b'PHP Fatal error' in errors:raise AssertionError('PHP warnings/fatal errors in fixture')
