<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/order_workflow.php';
require_once __DIR__ . '/includes/validation.php';
require_once __DIR__ . '/includes/checkout-validation.php';
require_once __DIR__ . '/includes/cod.php';
require_once __DIR__ . '/includes/sales.php';
require_once __DIR__ . '/includes/paymongo-inline.php';
$actor=require_login();
if (!in_array($actor['role'], ['staff','admin'], true)) { http_response_code(403); exit('This account cannot access the admin workspace.'); }
$knownPermissions = [
 'tickets.view'=>'View tickets','tickets.claim'=>'Claim tickets','tickets.assign'=>'Assign / reassign tickets','tickets.reply'=>'Reply to customers','tickets.status'=>'Change ticket status','tickets.reopen'=>'Reopen closed tickets','crm.routing'=>'Manage category routing',
 'products.add'=>'Add products','products.edit'=>'Edit products','products.inventory'=>'Adjust inventory','products.availability'=>'Manage product availability',
 'customers.view'=>'View customer account information','customers.recovery'=>'Initiate customer password recovery','orders.view'=>'View orders','orders.manage'=>'Manage order fulfillment','payments.review'=>'Review GCash payments / record COD collection','refunds.view'=>'View refund requests','refunds.review'=>'Review refund requests','categories.manage'=>'Manage product categories','logistics.view'=>'View warehouse / waybills','logistics.ship'=>'Manage courier details and mark shipments Shipped','products.variants'=>'Manage product variants','settings.tracking'=>'View tracking policy',
 'admins.accounts'=>'Create / disable staff accounts','permissions.manage'=>'Grant / revoke delegated permissions','audit.view'=>'View audit records'
];
$activeTab=(string)($_GET['tab']??'dashboard'); $selectedTicketId=(int)($_GET['ticket']??0); $flash=(string)($_SESSION['admin_flash']??''); unset($_SESSION['admin_flash']); $flashType=(string)($_SESSION['admin_flash_type']??'success'); unset($_SESSION['admin_flash_type']);
$catalogDraft=null;
if (isset($_SESSION['admin_catalog_draft'])) {
    $storedDraft=$_SESSION['admin_catalog_draft'];
    if (!is_array($storedDraft)||(int)($storedDraft['actor_id']??0)!==(int)$actor['id']) {
        unset($_SESSION['admin_catalog_draft']);
    } elseif ($_SERVER['REQUEST_METHOD']==='GET'&&$activeTab==='products') {
        $catalogDraft=$storedDraft;
        unset($_SESSION['admin_catalog_draft']);
    }
}
function admin_flash_redirect(string $message,string $type='success',string $query=''): never { $_SESSION['admin_flash']=$message;$_SESSION['admin_flash_type']=$type;header('Location: admin.php'.($query?'?'.$query:''));exit; }
function require_admin_permission(string $permission,array $actor): void { if(!has_permission($permission,$actor)){http_response_code(403);exit('You do not have permission to perform this action.');} }
function allowed_to_grant(string $permission,array $actor): bool { return has_permission('permissions.manage',$actor) && has_permission($permission,$actor); }

function admin_post_text(string $key, string $default = ''): string {
    $value = $_POST[$key] ?? $default;
    if (!is_string($value)) throw new RuntimeException('Account fields must contain text.');
    return $value;
}

function requested_staff_permissions(): array {
    $permissions = $_POST['permissions'] ?? [];
    if (!is_array($permissions) || count($permissions) > 100) throw new RuntimeException('Choose valid permissions.');
    foreach ($permissions as $permission) {
        if (!is_string($permission)) throw new RuntimeException('Choose valid permissions.');
    }
    return array_values(array_unique($permissions));
}

function lock_active_administrators(PDO $pdo): array {
    if (!$pdo->inTransaction()) throw new LogicException('An account transaction is required.');
    return $pdo->query("SELECT id FROM users WHERE role='admin' AND is_active=1 ORDER BY id FOR UPDATE")
        ->fetchAll(PDO::FETCH_COLUMN);
}

function cleanup_failed_product_upload(?string $path): void {
    if ($path !== null && preg_match('~\Auploads/products/[a-f0-9]{36}\.(?:jpg|png|webp)\z~D', $path)) {
        $absolute = __DIR__ . '/' . $path;
        if (is_file($absolute)) @unlink($absolute);
    }
}

function preserve_catalog_draft(string $action,array $actor): void {
    if (!in_array($action,['product_save','variant_save'],true)) return;
    $productId=filter_var($_POST['product_id']??null,FILTER_VALIDATE_INT);
    $variantId=$action==='variant_save'?filter_var($_POST['variant_id']??null,FILTER_VALIDATE_INT):0;
    if ($productId===false||$productId<0||$variantId===false||$variantId<0) return;
    $fields=[]; $flags=[];
    if ($action==='product_save') {
        if ($productId===0&&!has_permission('products.add',$actor)) return;
        if ($productId===0||has_permission('products.edit',$actor)) $fields=['name','slug','description','category','price','image_path'];
        if (has_permission('products.inventory',$actor)) $fields[]='stock_qty';
        if (has_permission('products.availability',$actor)) $flags[]='available';
    } else {
        if ($productId<1||!has_permission('products.variants',$actor)||!has_permission('products.inventory',$actor)) return;
        $fields=['sku','attributes','price','stock_qty']; $flags=['is_available'];
    }
    $values=[];
    foreach ($fields as $field) {
        if (isset($_POST[$field])&&is_scalar($_POST[$field])&&strlen((string)$_POST[$field])<=20000) $values[$field]=(string)$_POST[$field];
    }
    foreach ($flags as $field) $values[$field]=isset($_POST[$field])?'1':'0';
    $_SESSION['admin_catalog_draft']=['actor_id'=>(int)$actor['id'],'action'=>$action,'product_id'=>$productId,'variant_id'=>$variantId,'values'=>$values,'had_upload'=>$action==='product_save'&&isset($_FILES['product_image'])&&(int)($_FILES['product_image']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE];
}
function catalog_draft_matches(?array $draft,string $action,int $productId,int $variantId=0): bool {
    return $draft!==null&&($draft['action']??'')===$action&&(int)($draft['product_id']??-1)===$productId&&(int)($draft['variant_id']??-1)===$variantId;
}
function catalog_draft_value(array $values,string $field,mixed $fallback=''): string {
    return array_key_exists($field,$values)?(string)$values[$field]:(string)$fallback;
}
function render_catalog_retry(?array $draft,string $action,int $productId,int $variantId=0): void {
    if (!catalog_draft_matches($draft,$action,$productId,$variantId)) return;
    echo '<p class="catalog-retry-note full-span" role="status">Your entries were restored. Review the error above and save again.';
    if (!empty($draft['had_upload'])) echo ' Choose the image file again before saving.';
    echo '</p>';
}

function store_product_image_upload(): ?string {
    if (!isset($_FILES['product_image']) || !is_array($_FILES['product_image'])) return null;
    $file = $_FILES['product_image'];
    $error = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error === UPLOAD_ERR_NO_FILE) return null;
    if ($error !== UPLOAD_ERR_OK || !is_uploaded_file((string)($file['tmp_name'] ?? ''))) throw new RuntimeException('The selected product image could not be uploaded.');
    if ((int)$file['size'] < 1 || (int)$file['size'] > 5 * 1024 * 1024) throw new RuntimeException('Product images must be 5 MB or smaller.');
    $finfo = new finfo(FILEINFO_MIME_TYPE); $mime = $finfo->file((string)$file['tmp_name']);
    $allowed = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];
    if (!isset($allowed[$mime]) || @getimagesize((string)$file['tmp_name']) === false) throw new RuntimeException('Choose a valid JPG, PNG, or WebP product image.');
    $directory = __DIR__ . '/uploads/products';
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) throw new RuntimeException('Product image storage is unavailable.');
    $name = bin2hex(random_bytes(18)) . '.' . $allowed[$mime];
    if (!move_uploaded_file((string)$file['tmp_name'], $directory . DIRECTORY_SEPARATOR . $name)) throw new RuntimeException('The product image could not be stored.');
    @chmod($directory . DIRECTORY_SEPARATOR . $name, 0640);
    return 'uploads/products/' . $name;
}

function parse_variant_attributes(string $raw): array {
    if (trim($raw) === '' || strlen($raw) > 1000) throw new RuntimeException('Enter variant attributes as Name=Value pairs separated by semicolons.');
    $result = [];
    foreach (explode(';', $raw) as $part) {
        if (!preg_match('/^\s*([\p{L}0-9 &\/-]{1,80})\s*=\s*([^;=]{1,100})\s*$/u', $part, $m)) throw new RuntimeException('Use valid variant attributes such as Size=Small; Color=Black.');
        $key = trim($m[1]); $value = trim($m[2]); $idx = strtolower($key);
        if ($key === '' || $value === '' || isset($result[$idx])) throw new RuntimeException('Variant attributes cannot be blank or duplicated.');
        $result[$idx] = ['name'=>$key,'value'=>$value];
    }
    ksort($result, SORT_STRING);
    return array_values($result);
}

if ($_SERVER['REQUEST_METHOD']==='POST') {
    require_csrf(); $action=(string)($_POST['action']??''); $pdo=null;$uploadedImage=null;
    if (in_array($action,['product_save','variant_save'],true)) unset($_SESSION['admin_catalog_draft']);
    try {
        $pdo=db();
        if ($action==='ticket_claim') {
            require_admin_permission('tickets.claim',$actor);$tid=(int)($_POST['ticket_id']??0);$pdo->beginTransaction();$s=$pdo->prepare("UPDATE tickets SET assigned_to_user_id=?,updated_at=NOW() WHERE id=? AND assigned_to_user_id IS NULL AND status<>'Closed'");$s->execute([$actor['id'],$tid]);if($s->rowCount()===1){$pdo->prepare("INSERT INTO ticket_events (ticket_id,event_type,new_value,actor_user_id,created_at) VALUES (?,'claimed',?,?,NOW())")->execute([$tid,$actor['full_name'],$actor['id']]);insert_audit_in_transaction($pdo,(int)$actor['id'],'ticket.claimed',null,['ticket_id'=>$tid]);$pdo->commit();admin_flash_redirect('Ticket claimed and assigned to you.','success','tab=crm&ticket='.$tid);} $pdo->rollBack();admin_flash_redirect('This ticket is already assigned, closed, or no longer available.','error','tab=crm&ticket='.$tid);
        } elseif ($action==='ticket_reply') {
            require_admin_permission('tickets.reply',$actor);$tid=(int)($_POST['ticket_id']??0);$message=trim((string)($_POST['message']??''));if($message===''||strlen($message)>10000)throw new RuntimeException('Reply must contain 1 to 10,000 characters.');$pdo->beginTransaction();$s=$pdo->prepare('SELECT ticket_ref,status,customer_user_id,customer_name FROM tickets WHERE id=? FOR UPDATE');$s->execute([$tid]);$t=$s->fetch();if(!$t)throw new RuntimeException('Ticket not found.');if($t['status']==='Closed')throw new RuntimeException('Reopen this ticket before replying.');$pdo->prepare("INSERT INTO ticket_messages (ticket_id,sender_type,sender_user_id,author_name,message_text,created_at) VALUES (?,'staff',?,?,?,NOW())")->execute([$tid,$actor['id'],$actor['full_name'],$message]);$pdo->prepare('UPDATE tickets SET updated_at=NOW() WHERE id=?')->execute([$tid]);$pdo->prepare("INSERT INTO ticket_events (ticket_id,event_type,new_value,actor_user_id,created_at) VALUES (?,'staff_replied','Staff reply',?,NOW())")->execute([$tid,$actor['id']]);if(!empty($t['customer_user_id']))create_customer_notification($pdo,(int)$t['customer_user_id'],'ticket_reply','Support replied','A staff member replied to support ticket '.$t['ticket_ref'].'.','ticket',$tid,$t['ticket_ref'],'ticket-staff-reply:'.$tid.':'.((int)$pdo->query('SELECT COUNT(*) FROM ticket_messages WHERE ticket_id='.(int)$tid)->fetchColumn()));insert_audit_in_transaction($pdo,(int)$actor['id'],'ticket.staff_reply',null,['ticket_id'=>$tid,'ticket_ref'=>$t['ticket_ref']]);$pdo->commit();admin_flash_redirect('Reply saved to the conversation.','success','tab=crm&ticket='.$tid);
        } elseif ($action==='ticket_status') {
            require_admin_permission('tickets.status',$actor);$tid=(int)($_POST['ticket_id']??0);$next=(string)($_POST['status']??'');$allowed=['New','In Progress','Waiting for Customer','Closed'];if(!in_array($next,$allowed,true))throw new RuntimeException('Invalid ticket status.');$pdo->beginTransaction();$s=$pdo->prepare('SELECT status,assigned_to_user_id,ticket_ref FROM tickets WHERE id=? FOR UPDATE');$s->execute([$tid]);$t=$s->fetch();if(!$t)throw new RuntimeException('Ticket not found.');if($t['status']==='Closed'&&$next!=='Closed'&&!has_permission('tickets.reopen',$actor))throw new RuntimeException('You do not have permission to reopen a closed ticket.');$newOwner=(int)$actor['id'];$newAssignee=$next==='In Progress'?$newOwner:($t['assigned_to_user_id']===null?null:(int)$t['assigned_to_user_id']);$pdo->prepare("UPDATE tickets SET status=?,assigned_to_user_id=?,customer_replied=IF(?='In Progress',0,customer_replied),updated_at=NOW() WHERE id=?")->execute([$next,$newAssignee,$next,$tid]);if($next!==$t['status'])$pdo->prepare("INSERT INTO ticket_events (ticket_id,event_type,old_value,new_value,actor_user_id,created_at) VALUES (?,'status_changed',?,?,?,NOW())")->execute([$tid,$t['status'],$next,$actor['id']]);if($next==='In Progress' && (int)($t['assigned_to_user_id']??0)!==$newOwner){$pdo->prepare("INSERT INTO ticket_events (ticket_id,event_type,old_value,new_value,actor_user_id,created_at) VALUES (?,'reassigned',?,?,?,NOW())")->execute([$tid,$t['assigned_to_user_id']?(string)$t['assigned_to_user_id']:'Unassigned',$newOwner,$actor['id']]);}insert_audit_in_transaction($pdo,(int)$actor['id'],'ticket.status_changed',null,['ticket_id'=>$tid,'ticket_ref'=>$t['ticket_ref'],'before'=>$t['status'],'after'=>$next]);$pdo->commit();admin_flash_redirect('Ticket status updated. Tickets changed to In Progress are assigned to you.','success','tab=crm&ticket='.$tid);
        } elseif ($action==='ticket_assign') {
            require_admin_permission('tickets.assign',$actor);$tid=(int)($_POST['ticket_id']??0);$assignee=(int)($_POST['assignee_id']??0);$s=$pdo->prepare("SELECT id,full_name FROM users WHERE id=? AND role<>'customer' AND is_active=1");$s->execute([$assignee]);$staff=$s->fetch();if(!$staff)throw new RuntimeException('Select an active staff account.');$pdo->beginTransaction();$old=$pdo->prepare('SELECT assigned_to_user_id,ticket_ref FROM tickets WHERE id=? FOR UPDATE');$old->execute([$tid]);$ticket=$old->fetch();if(!$ticket)throw new RuntimeException('Ticket not found.');$pdo->prepare('UPDATE tickets SET assigned_to_user_id=?,updated_at=NOW() WHERE id=?')->execute([$assignee,$tid]);$pdo->prepare("INSERT INTO ticket_events (ticket_id,event_type,old_value,new_value,actor_user_id,created_at) VALUES (?,'reassigned',?,?,?,NOW())")->execute([$tid,$ticket['assigned_to_user_id']?(string)$ticket['assigned_to_user_id']:'Unassigned',$staff['full_name'],$actor['id']]);insert_audit_in_transaction($pdo,(int)$actor['id'],'ticket.reassigned',null,['ticket_id'=>$tid,'ticket_ref'=>$ticket['ticket_ref'],'before'=>$ticket['assigned_to_user_id'],'after'=>$assignee]);$pdo->commit();admin_flash_redirect('Ticket assignment updated.','success','tab=crm&ticket='.$tid);
        } elseif ($action==='routing_save') {
            require_admin_permission('crm.routing',$actor);$category=(string)($_POST['category']??'');$label=trim((string)($_POST['queue_label']??''));if(!in_array($category,['General Support','Refund Request','Other'],true)||$label===''||strlen($label)>100)throw new RuntimeException('Enter a queue label of up to 100 characters.');$pdo->beginTransaction();$pdo->prepare('INSERT INTO category_routes (category,queue_label,updated_by_user_id) VALUES (?,?,?) ON DUPLICATE KEY UPDATE queue_label=VALUES(queue_label),updated_by_user_id=VALUES(updated_by_user_id),updated_at=NOW()')->execute([$category,$label,$actor['id']]);insert_audit_in_transaction($pdo,(int)$actor['id'],'crm.routing_updated',null,['category'=>$category,'queue_label'=>$label]);$pdo->commit();admin_flash_redirect('Ticket routing label saved. This does not auto-assign tickets.','success','tab=crm');
        } elseif ($action==='product_save') {
            $id=(int)($_POST['product_id']??0);
            $canEditFields=has_permission('products.edit',$actor);
            $canInventory=has_permission('products.inventory',$actor);
            $canAvailability=has_permission('products.availability',$actor);
            if($id===0)require_admin_permission('products.add',$actor);
            elseif(!$canEditFields&&!$canInventory&&!$canAvailability)require_admin_permission('products.edit',$actor);
            $pdo->beginTransaction();
            if($id===0) {
                require_admin_permission('products.add',$actor);
                $old=null;
                $name=trim((string)($_POST['name']??''));
                $slug=strtolower(trim((string)($_POST['slug']??'')));
                $description=trim((string)($_POST['description']??''));
                $category=trim((string)($_POST['category']??'Uncategorized'));
                $price=trim((string)($_POST['price']??''));
                $image=trim((string)($_POST['image_path']??''));
                $stock=$canInventory?filter_var($_POST['stock_qty']??0,FILTER_VALIDATE_INT):0;
                $available=$canAvailability?(isset($_POST['available'])?1:0):0;
            } else {
                if(!$canEditFields&&!$canInventory&&!$canAvailability) require_admin_permission('products.edit',$actor);
                $check=$pdo->prepare('SELECT * FROM products WHERE id=? FOR UPDATE');
                $check->execute([$id]); $old=$check->fetch();
                if(!$old) throw new RuntimeException('Product not found.');
                $name=$canEditFields?trim((string)($_POST['name']??'')):(string)$old['name'];
                $slug=$canEditFields?strtolower(trim((string)($_POST['slug']??''))):(string)$old['slug'];
                $description=$canEditFields?trim((string)($_POST['description']??'')):(string)$old['description'];
                $category=$canEditFields?trim((string)($_POST['category']??'')):(string)$old['category'];
                $price=$canEditFields?trim((string)($_POST['price']??'')):(string)$old['price'];
                $image=$canEditFields?trim((string)($_POST['image_path']??'')):(string)$old['image_path'];
                $stock=$canInventory?filter_var($_POST['stock_qty']??null,FILTER_VALIDATE_INT):(int)$old['stock_qty'];
                $available=$canAvailability?(isset($_POST['available'])?1:0):(int)$old['available'];
            }
            if(!preg_match('~\A[a-z0-9-]{3,100}\z~',$slug)) throw new RuntimeException('Use a product slug containing 3 to 100 lowercase letters, numbers, or hyphens.');
            if($name===''||strlen($name)>200||$description===''||strlen($description)>10000||$category===''||strlen($category)>100||!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/',$price)||(float)$price<0.01||$stock===false||$stock<0||$stock>10000000) throw new RuntimeException('Check the product name, description, price, category, and inventory values.');
            $uploadedImage=($id===0||$canEditFields)?store_product_image_upload():null; if($uploadedImage!==null)$image=$uploadedImage;
            // Use ~ as delimiter: an unescaped / inside the character class
            // made the old pattern invalid and rejected every image, including uploads.
            if($image===''||str_contains($image,'..')||!preg_match('~\A(?:images|uploads)/[a-zA-Z0-9_./-]+\.(?:png|jpe?g|webp)\z~i',$image)||!is_file(__DIR__.'/'.$image)) throw new RuntimeException('Select an existing local image or upload a valid JPG, PNG, or WebP file.');
            $categoryQuery=$pdo->prepare('SELECT id FROM categories WHERE name=? LIMIT 1');$categoryQuery->execute([$category]);$categoryId=$categoryQuery->fetchColumn();if(!$categoryId)throw new RuntimeException('Choose an existing category from Categories before saving a product.');
            if($id>0) {
                $pdo->prepare('UPDATE products SET slug=?,name=?,description=?,price=?,category=?,category_id=?,image_path=?,available=?,stock_qty=?,updated_at=NOW() WHERE id=?')->execute([$slug,$name,$description,$price,$category,(int)$categoryId,$image,$available,$stock,$id]);
                $event='product.updated';
            } else {
                $pdo->prepare('INSERT INTO products (slug,name,description,price,category,category_id,image_path,available,stock_qty) VALUES (?,?,?,?,?,?,?,?,?)')->execute([$slug,$name,$description,$price,$category,(int)$categoryId,$image,$available,$stock]);
                $id=(int)$pdo->lastInsertId(); $event='product.created';
            }
            insert_audit_in_transaction($pdo,(int)$actor['id'],$event,null,['product_id'=>$id,'slug'=>$slug,'before'=>$old?array_intersect_key($old,array_flip(['name','slug','description','price','category','image_path','available','stock_qty'])):null,'after'=>['name'=>$name,'slug'=>$slug,'description'=>$description,'price'=>$price,'category'=>$category,'image_path'=>$image,'available'=>$available,'stock_qty'=>$stock]]);$pdo->commit();
            admin_flash_redirect('Product saved.','success','tab=products');
        } elseif ($action==='category_save') {
            require_admin_permission('categories.manage',$actor);
            $categoryId=(int)($_POST['category_id']??0);$name=trim((string)($_POST['name']??''));$description=trim((string)($_POST['description']??''));
            if($name===''||strlen($name)>100||strlen($description)>500)throw new RuntimeException('Enter a category name up to 100 characters and description up to 500 characters.');
            $slug=strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/','-',iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$name) ?: $name),'-'));
            if($slug==='')throw new RuntimeException('Choose a category name that can be converted to a URL identifier.');
            $pdo->beginTransaction();$updatedProductLabels=0;
            if($categoryId>0){$exists=$pdo->prepare('SELECT id FROM categories WHERE id=? FOR UPDATE');$exists->execute([$categoryId]);if(!$exists->fetchColumn())throw new RuntimeException('Category not found.');$pdo->prepare('UPDATE categories SET name=?,slug=?,description=?,updated_at=NOW() WHERE id=?')->execute([$name,$slug,$description,$categoryId]);$sync=$pdo->prepare('UPDATE products SET category=? WHERE category_id=?');$sync->execute([$name,$categoryId]);$updatedProductLabels=$sync->rowCount();$event='category.updated';}
            else{$pdo->prepare('INSERT INTO categories (name,slug,description) VALUES (?,?,?)')->execute([$name,$slug,$description]);$categoryId=(int)$pdo->lastInsertId();$event='category.created';}
            insert_audit_in_transaction($pdo,(int)$actor['id'],$event,null,['category_id'=>$categoryId,'name'=>$name,'description'=>$description,'updated_product_labels'=>$updatedProductLabels]);$pdo->commit();admin_flash_redirect('Category saved.','success','tab=categories');
        } elseif ($action==='category_delete') {
            require_admin_permission('categories.manage',$actor);
            $categoryId=(int)($_POST['category_id']??0);
            $pdo->beginTransaction();
            $query=$pdo->prepare('SELECT id,name FROM categories WHERE id=? FOR UPDATE');$query->execute([$categoryId]);$category=$query->fetch();
            if(!$category)throw new RuntimeException('Category not found.');
            $q=$pdo->prepare('SELECT COUNT(*) FROM products WHERE category_id=?');$q->execute([$categoryId]);
            if((int)$q->fetchColumn()>0)throw new RuntimeException('This category is still used by products. Reassign those products before deleting it.');
            $pdo->prepare('DELETE FROM categories WHERE id=?')->execute([$categoryId]);
            insert_audit_in_transaction($pdo,(int)$actor['id'],'category.deleted',null,['category_id'=>$categoryId,'name'=>$category['name']]);
            $pdo->commit();
            admin_flash_redirect('Category deleted.','success','tab=categories');
        } elseif ($action==='variant_save') {
            require_admin_permission('products.variants',$actor);require_admin_permission('products.inventory',$actor);
            $productId=(int)($_POST['product_id']??0);$variantId=(int)($_POST['variant_id']??0);$sku=trim((string)($_POST['sku']??''));$attrRaw=trim((string)($_POST['attributes']??''));$price=trim((string)($_POST['price']??''));$stock=filter_var($_POST['stock_qty']??null,FILTER_VALIDATE_INT);$available=isset($_POST['is_available'])?1:0;
            if($productId<1||!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/',$price)||(float)$price<0.01||$stock===false||$stock<0||$stock>10000000||($sku!==''&&strlen($sku)>100))throw new RuntimeException('Enter a valid variant price, stock quantity, and optional SKU.');
            $pdo->beginTransaction();
            $productQ=$pdo->prepare('SELECT id FROM products WHERE id=? FOR UPDATE');$productQ->execute([$productId]);if(!$productQ->fetchColumn())throw new RuntimeException('Product not found.');
            $attrs=parse_variant_attributes($attrRaw);$label=implode(' / ',array_map(fn($a)=>$a['name'].': '.$a['value'],$attrs));
            $existingAttr=$pdo->prepare('SELECT LOWER(name) FROM product_attributes WHERE product_id=?');$existingAttr->execute([$productId]);$existingNames=$existingAttr->fetchAll(PDO::FETCH_COLUMN);$submittedNames=array_map(fn($a)=>strtolower($a['name']),$attrs);sort($existingNames);sort($submittedNames);
            if($existingNames && $existingNames!==$submittedNames)throw new RuntimeException('Every variant of this product must use the same complete set of attributes. Update existing variants with the same attribute names before adding a new attribute.');
            $dup=$pdo->prepare('SELECT id FROM product_variants WHERE product_id=? AND label=? AND id<>? LIMIT 1');$dup->execute([$productId,$label,$variantId]);if($dup->fetchColumn())throw new RuntimeException('That attribute combination already exists for this product.');
            if($variantId>0){$v=$pdo->prepare('SELECT id FROM product_variants WHERE id=? AND product_id=? FOR UPDATE');$v->execute([$variantId,$productId]);if(!$v->fetchColumn())throw new RuntimeException('Variant not found for this product.');$pdo->prepare('UPDATE product_variants SET sku=?,label=?,price=?,stock_qty=?,is_available=?,updated_at=NOW() WHERE id=?')->execute([$sku!==''?$sku:null,$label,$price,$stock,$available,$variantId]);$pdo->prepare('DELETE FROM product_variant_attribute_values WHERE variant_id=?')->execute([$variantId]);}
            else{$pdo->prepare('INSERT INTO product_variants (product_id,sku,label,price,stock_qty,is_available) VALUES (?,?,?,?,?,?)')->execute([$productId,$sku!==''?$sku:null,$label,$price,$stock,$available]);$variantId=(int)$pdo->lastInsertId();}
            foreach($attrs as $a){$qa=$pdo->prepare('SELECT id FROM product_attributes WHERE product_id=? AND name=?');$qa->execute([$productId,$a['name']]);$attributeId=$qa->fetchColumn();if(!$attributeId){$pdo->prepare('INSERT INTO product_attributes (product_id,name,sort_order) VALUES (?,?,?)')->execute([$productId,$a['name'],count($attrs)]);$attributeId=(int)$pdo->lastInsertId();}
              $qv=$pdo->prepare('SELECT id FROM product_attribute_values WHERE attribute_id=? AND value=?');$qv->execute([$attributeId,$a['value']]);$valueId=$qv->fetchColumn();if(!$valueId){$pdo->prepare('INSERT INTO product_attribute_values (attribute_id,value,sort_order) VALUES (?,?,0)')->execute([$attributeId,$a['value']]);$valueId=(int)$pdo->lastInsertId();}
              $pdo->prepare('INSERT INTO product_variant_attribute_values (variant_id,attribute_id,attribute_value_id) VALUES (?,?,?)')->execute([$variantId,(int)$attributeId,(int)$valueId]);
            }
            $pdo->prepare('UPDATE products SET stock_qty=(SELECT COALESCE(SUM(stock_qty),0) FROM product_variants WHERE product_id=?),updated_at=NOW() WHERE id=?')->execute([$productId,$productId]);insert_audit_in_transaction($pdo,(int)$actor['id'],'product.variant_saved',null,['product_id'=>$productId,'variant_id'=>$variantId,'label'=>$label,'price'=>$price,'stock_qty'=>$stock,'available'=>$available]);$pdo->commit();admin_flash_redirect('Variant saved. Prices and inventory are stored for this exact attribute combination.','success','tab=products');
        } elseif ($action==='payment_review') {
            require_admin_permission('payments.review',$actor);$orderId=(int)($_POST['order_id']??0);$decision=(string)($_POST['decision']??'');if(!in_array($decision,['approve','reject'],true))throw new RuntimeException('Choose Approve or Reject.');$pdo->beginTransaction();$s=$pdo->prepare('SELECT * FROM orders WHERE id=? FOR UPDATE');$s->execute([$orderId]);$o=$s->fetch();if(!$o)throw new RuntimeException('Order not found.');if($o['payment_method']==='card')throw new RuntimeException('Card payments are confirmed by the payment processor. Manual review is unavailable.');if($o['payment_method']!=='gcash'||!in_array($o['payment_status'],['pending','awaiting_verification'],true))throw new RuntimeException('This order is not waiting for online payment review.');
            if($decision==='approve'&&$o['payment_method']==='gcash'){$r=$pdo->prepare("SELECT COUNT(*) FROM payment_receipts WHERE order_id=? AND status='pending'");$r->execute([$orderId]);if((int)$r->fetchColumn()<1)throw new RuntimeException('A pending GCash receipt is required before approval.');}
            $from=(string)$o['payment_status'];$to=$decision==='approve'?'approved':'rejected';$pdo->prepare('UPDATE orders SET payment_status=?,updated_at=NOW() WHERE id=?')->execute([$to,$orderId]);$pdo->prepare('UPDATE payment_records SET status=?,updated_at=NOW() WHERE order_id=? AND payment_method=? ORDER BY id DESC LIMIT 1')->execute([$to,$orderId,$o['payment_method']]);if($o['payment_method']==='gcash')$pdo->prepare("UPDATE payment_receipts SET status=?,reviewed_by_user_id=?,reviewed_at=NOW() WHERE order_id=? AND status='pending'")->execute([$to,$actor['id'],$orderId]);$pr=$pdo->prepare('SELECT id FROM payment_records WHERE order_id=? AND payment_method=? ORDER BY id DESC LIMIT 1');$pr->execute([$orderId,$o['payment_method']]);$paymentRecordId=$pr->fetchColumn()?:null;$pdo->prepare('INSERT INTO payment_review_events (order_id,payment_record_id,from_status,to_status,action_key,actor_user_id,created_at) VALUES (?,?,?,?,?,?,NOW())')->execute([$orderId,$paymentRecordId,$from,$to,$decision==='approve'?'staff_approved':'staff_rejected',$actor['id']]);if(!empty($o['user_id']))create_customer_notification($pdo,(int)$o['user_id'],'payment_review',$decision==='approve'?'Payment Review Approved':'Payment Review Rejected',$decision==='approve'?'An authorized staff member approved your payment submission for order '.$o['order_ref'].'. This is an in-site review, not an external provider confirmation.':'An authorized staff member rejected the payment submission for order '.$o['order_ref'].'. Please review the available next steps in your order details.','order',(int)$o['id'],$o['order_ref'],'payment-review:'.$o['id'].':'.$to.':'.((int)$pdo->query('SELECT COUNT(*) FROM payment_review_events WHERE order_id='.(int)$orderId)->fetchColumn()));insert_audit_in_transaction($pdo,(int)$actor['id'],'payment.reviewed',null,['order_id'=>$orderId,'order_ref'=>$o['order_ref'],'before'=>$from,'after'=>$to]);$pdo->commit();admin_flash_redirect('Payment review saved. No external payment-provider confirmation is asserted.','success','tab=orders');
        } elseif ($action==='payment_rejection_action') {
            require_admin_permission('payments.review',$actor);$orderId=(int)($_POST['order_id']??0);$nextAction=(string)($_POST['rejection_action']??'');if(!in_array($nextAction,['retry','cancel','continue_cod'],true))throw new RuntimeException('Choose an allowed next action for the rejected payment.');$pdo->beginTransaction();$s=$pdo->prepare('SELECT * FROM orders WHERE id=? FOR UPDATE');$s->execute([$orderId]);$o=$s->fetch();if($o&&$o['payment_method']==='card')throw new RuntimeException('Card payment changes require processor reconciliation.');if(!$o||$o['payment_status']!=='rejected'||$o['payment_method']!=='gcash')throw new RuntimeException('Only a rejected online payment can use this action.');$from=$o['payment_status'];
            if($nextAction==='cancel'){$o=cancel_order_in_transaction($pdo,$orderId,(int)$actor['id'],'Order cancelled after an online payment submission was rejected.');$to='rejected_cancelled';}
            elseif($nextAction==='retry'){$pdo->prepare("UPDATE orders SET payment_status='pending',updated_at=NOW() WHERE id=?")->execute([$orderId]);$pdo->prepare('UPDATE payment_records SET status=\'pending\',updated_at=NOW() WHERE order_id=? AND payment_method=? ORDER BY id DESC LIMIT 1')->execute([$orderId,$o['payment_method']]);$to='pending';if(!empty($o['user_id']))create_customer_notification($pdo,(int)$o['user_id'],'payment_retry','Payment Retry Available','Staff has allowed another payment submission attempt for order '.$o['order_ref'].'.','order',$orderId,$o['order_ref'],'payment-retry:'.$orderId.':'.time());}
            else{$oldMethod=$o['payment_method'];$pdo->prepare("UPDATE orders SET payment_method='cod',payment_status='cod_pending',updated_at=NOW() WHERE id=?")->execute([$orderId]);$pdo->prepare('INSERT INTO payment_records (order_id,transaction_ref,payment_method,status,amount,safe_details_json,created_at,updated_at) VALUES (?,?,\'cod\',\'cod_pending\',?,?,NOW(),NOW())')->execute([$orderId,make_reference('PAY',8),$o['total'],json_encode(['explicit_staff_arrangement'=>true,'previous_method'=>$oldMethod,'provider_confirmation'=>false])]);$to='cod_pending';if(!empty($o['user_id']))create_customer_notification($pdo,(int)$o['user_id'],'payment_arrangement','Order Payment Arrangement Updated','Staff has explicitly allowed this order to continue as Cash on Delivery.','order',$orderId,$o['order_ref'],'payment-arrangement:'.$orderId.':cod:'.time());}
            $pr=$pdo->prepare('SELECT id FROM payment_records WHERE order_id=? ORDER BY id DESC LIMIT 1');$pr->execute([$orderId]);$pid=$pr->fetchColumn()?:null;$pdo->prepare('INSERT INTO payment_review_events (order_id,payment_record_id,from_status,to_status,action_key,actor_user_id,created_at) VALUES (?,?,?,?,?,?,NOW())')->execute([$orderId,$pid,$from,$to,$nextAction,$actor['id']]);insert_audit_in_transaction($pdo,(int)$actor['id'],'payment.rejection_action',null,['order_id'=>$orderId,'order_ref'=>$o['order_ref'],'action'=>$nextAction,'before'=>$from,'after'=>$to]);$pdo->commit();admin_flash_redirect('Payment rejection action saved.','success','tab=orders');
        } elseif ($action==='refund_review') {
            require_admin_permission('refunds.review',$actor);$refundId=(int)($_POST['refund_id']??0);$decision=(string)($_POST['decision']??'');$message=trim((string)($_POST['decision_message']??''));$internalNotes=trim((string)($_POST['internal_notes']??''));if(!in_array($decision,['approved','rejected','information_requested'],true)||strlen($message)>2000||strlen($internalNotes)>4000||($decision==='information_requested'&&$message===''))throw new RuntimeException('Choose a valid decision. A message is required when requesting more information.');$pdo->beginTransaction();$s=$pdo->prepare('SELECT rr.*,o.order_ref,o.user_id,o.customer_email FROM refund_requests rr JOIN orders o ON o.id=rr.order_id WHERE rr.id=? FOR UPDATE');$s->execute([$refundId]);$rr=$s->fetch();if(!$rr)throw new RuntimeException('Refund request not found.');if(!in_array($rr['review_status'],['pending','information_requested'],true))throw new RuntimeException('This refund request has already received a final decision.');$from=$rr['review_status'];$pdo->prepare('UPDATE refund_requests SET review_status=?,decision_message=?,internal_notes=CASE WHEN ?=\'\' THEN internal_notes ELSE ? END,reviewed_by_user_id=?,reviewed_at=NOW(),updated_at=NOW() WHERE id=?')->execute([$decision,$message!==''?$message:null,$internalNotes,$internalNotes,$actor['id'],$refundId]);$pdo->prepare('INSERT INTO refund_review_events (refund_request_id,old_status,new_status,decision_message,actor_user_id,created_at) VALUES (?,?,?,?,?,NOW())')->execute([$refundId,$from,$decision,$message!==''?$message:null,$actor['id']]);if(!empty($rr['customer_user_id']))create_customer_notification($pdo,(int)$rr['customer_user_id'],'refund_decision','Refund Review Updated','Your refund review '.$rr['refund_ref'].' is now '.str_replace('_',' ',$decision).($message!==''?' Staff message: '.$message:''),'refund',$refundId,$rr['refund_ref'],'refund-review-decision:'.$refundId.':'.$decision.':'.((int)$pdo->query('SELECT COUNT(*) FROM refund_review_events WHERE refund_request_id='.(int)$refundId)->fetchColumn()));if(!empty($rr['ticket_id'])&&$message!==''){$pdo->prepare("INSERT INTO ticket_messages (ticket_id,sender_type,sender_user_id,author_name,message_text,created_at) VALUES (?,'staff',?,?,?,NOW())")->execute([(int)$rr['ticket_id'],(int)$actor['id'],$actor['full_name'],$message]);}insert_audit_in_transaction($pdo,(int)$actor['id'],'refund.reviewed',null,['refund_id'=>$refundId,'refund_ref'=>$rr['refund_ref'],'before'=>$from,'after'=>$decision]);$pdo->commit();admin_flash_redirect('Refund review decision saved. No funds were transferred automatically.','success','tab=refunds');
        } elseif ($action==='card_reconcile') {
            require_admin_permission('payments.review',$actor);
            if ((app_config()['paymongo_confirmation_mode'] ?? 'webhook') !== 'api' || !inline_card_payments_enabled()
                || local_card_test_enabled()) throw new RuntimeException('Gateway verification requires the configured processor API mode.');
            $orderId=(int)($_POST['order_id']??0);
            if($orderId<1)throw new RuntimeException('Choose a saved card order.');
            $result=wbdv_open_card_intent(db(),$orderId,app_config(),null,false);
            admin_flash_redirect($result['payment_confirmed']?'Card payment verified with the gateway.':'The gateway has not confirmed payment yet.',
                $result['payment_confirmed']?'success':'info','tab=orders');
        } elseif ($action==='order_status') {
            $orderId=(int)($_POST['order_id']??0);$next=(string)($_POST['status']??'');if($next==='Shipped')require_admin_permission('logistics.ship',$actor);else require_admin_permission('orders.manage',$actor);$pdo->beginTransaction();$row=transition_order_in_transaction($pdo,$orderId,$next,(int)$actor['id'],['courier_name'=>$_POST['courier_name']??'','courier_tracking_number'=>$_POST['courier_tracking_number']??'']);insert_audit_in_transaction($pdo,(int)$actor['id'],'order.status_changed',null,['order_id'=>$orderId,'order_ref'=>$row['order_ref'],'status'=>$row['fulfillment_status']]);$pdo->commit();admin_flash_redirect('Order fulfillment status saved.','success','tab=orders');
        } elseif ($action==='tracking_settings') {
            require_admin_permission('settings.tracking',$actor);
            throw new RuntimeException('Automatic delivery timers are disabled. Record actual transit and delivery in Order Management.');
        } elseif ($action==='staff_create') {
            require_admin_permission('admins.accounts',$actor);
            $name=trim(admin_post_text('full_name'));
            $email=strtolower(trim(admin_post_text('email')));
            $password=admin_post_text('password');
            $targetRole=admin_post_text('role','staff');
            $department=admin_post_text('department','Customer Support');
            $jobTitle=trim(admin_post_text('job_title'));
            $requested=requested_staff_permissions();
            if(!person_name_is_valid($name,160)||checkout_text_length($name)<2)throw new RuntimeException('Full name must contain letters, spaces, apostrophes and hyphens, from 2 to 160 characters.');
            if(strlen($email)>254||!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($password)<12||strlen($password)>72)throw new RuntimeException('Enter a valid name/email and a temporary password containing 12 to 72 bytes.');
            if(!in_array($department,['Customer Support','Inventory / Products','Orders','Warehouse / Logistics'],true)||strlen($jobTitle)>120)throw new RuntimeException('Choose a valid department and job title.');
            if(!in_array($targetRole,['staff','admin'],true))throw new RuntimeException('Only staff and admin accounts can be created here.');
            if($actor['role']!=='admin'&&$targetRole!=='staff')throw new RuntimeException('Only an administrator can create other administrators.');
            foreach($requested as $perm){if(!isset($knownPermissions[$perm])||!allowed_to_grant($perm,$actor))throw new RuntimeException('You cannot grant a permission outside your own authority.');}
            // Admin authority comes from the role; explicit grants apply to staff.
            if($targetRole==='admin')$requested=[];
            $passwordHash=password_hash($password,PASSWORD_BCRYPT);
            $pdo->beginTransaction();
            lock_active_administrators($pdo);
            $pdo->prepare('INSERT INTO users (full_name,email,password_hash,role,department,job_title,is_active) VALUES (?,?,?,?,?,?,1)')->execute([$name,$email,$passwordHash,$targetRole,$department,$jobTitle!==''?$jobTitle:null]);
            $newId=(int)$pdo->lastInsertId();
            $g=$pdo->prepare('INSERT INTO user_permissions (user_id,permission_key,granted_by_user_id) VALUES (?,?,?)');
            foreach($requested as $perm)$g->execute([$newId,$perm,$actor['id']]);
            insert_audit_in_transaction($pdo,(int)$actor['id'],'staff.created',$newId,['role'=>$targetRole,'permissions'=>$requested]);
            $pdo->commit();
            admin_flash_redirect('Account created. Share the temporary password securely and direct the user to Change Password after signing in.','success','tab=staff');
        } elseif ($action==='staff_permissions') {
            require_admin_permission('permissions.manage',$actor);
            $target=filter_var($_POST['user_id']??null,FILTER_VALIDATE_INT);
            if($target===false||$target<1)throw new RuntimeException('Choose a valid staff account.');
            $requested=requested_staff_permissions();
            foreach($requested as $perm){if(!isset($knownPermissions[$perm])||!allowed_to_grant($perm,$actor))throw new RuntimeException('You cannot grant a permission outside your own authority.');}
            $pdo->beginTransaction();
            lock_active_administrators($pdo);
            $s=$pdo->prepare('SELECT id,role,is_active FROM users WHERE id=? FOR UPDATE');$s->execute([$target]);$targetUser=$s->fetch();
            if(!$targetUser||$target===(int)$actor['id'])throw new RuntimeException('You cannot change your own permissions here.');
            if($targetUser['role']!=='staff')throw new RuntimeException('Only staff have delegated permissions. Administrators receive all administrative permissions from their role.');
            $oldQuery=$pdo->prepare('SELECT permission_key FROM user_permissions WHERE user_id=? ORDER BY permission_key FOR UPDATE');
            $oldQuery->execute([$target]);$oldPermissions=$oldQuery->fetchAll(PDO::FETCH_COLUMN);
            // A delegated manager cannot remove permissions outside their authority.
            foreach($oldPermissions as $permission){if(!allowed_to_grant($permission,$actor))$requested[]=$permission;}
            $requested=array_values(array_unique($requested));sort($requested);
            $pdo->prepare('DELETE FROM user_permissions WHERE user_id=?')->execute([$target]);
            $g=$pdo->prepare('INSERT INTO user_permissions (user_id,permission_key,granted_by_user_id) VALUES (?,?,?)');
            foreach($requested as $perm)$g->execute([$target,$perm,$actor['id']]);
            insert_audit_in_transaction($pdo,(int)$actor['id'],'staff.permissions_updated',$target,['before'=>$oldPermissions,'after'=>$requested]);
            $pdo->commit();
            admin_flash_redirect('Staff permissions updated.','success','tab=staff');
        } elseif ($action==='staff_toggle') {
            require_admin_permission('admins.accounts',$actor);
            $target=filter_var($_POST['user_id']??null,FILTER_VALIDATE_INT);
            $active=filter_var($_POST['active']??null,FILTER_VALIDATE_INT);
            if($target===false||$target<1||!in_array($active,[0,1],true))throw new RuntimeException('Choose a valid account and account state.');
            $pdo->beginTransaction();
            $activeAdmins=lock_active_administrators($pdo);
            $s=$pdo->prepare('SELECT id,role,is_active FROM users WHERE id=? FOR UPDATE');$s->execute([$target]);$targetUser=$s->fetch();
            if(!$targetUser||$target===(int)$actor['id']||!in_array($targetUser['role'],['staff','admin'],true))throw new RuntimeException('You cannot change your own account state or a customer account here.');
            if($actor['role']!=='admin'&&$targetUser['role']!=='staff')throw new RuntimeException('Delegated staff managers can manage staff accounts only.');
            if($active===0&&$targetUser['role']==='admin'&&(int)$targetUser['is_active']===1&&count($activeAdmins)<=1)throw new RuntimeException('Keep at least one active administrator.');
            $pdo->prepare('UPDATE users SET is_active=?,updated_at=NOW() WHERE id=?')->execute([$active,$target]);
            insert_audit_in_transaction($pdo,(int)$actor['id'],'staff.active_changed',$target,['before'=>(bool)$targetUser['is_active'],'active'=>(bool)$active]);
            $pdo->commit();
            admin_flash_redirect('Account status updated.','success','tab=staff');
        } elseif ($action==='password_reset_start') {
            require_admin_permission('customers.recovery',$actor);
            $email=strtolower(trim(admin_post_text('email')));
            if(!filter_var($email,FILTER_VALIDATE_EMAIL))throw new RuntimeException('Enter the customer email address.');
            $pdo->beginTransaction();
            $s=$pdo->prepare("SELECT id,full_name FROM users WHERE email=? AND role='customer' AND is_active=1 FOR UPDATE");$s->execute([$email]);$customer=$s->fetch();
            if(!$customer)throw new RuntimeException('No active customer account was found for that email.');
            $token=bin2hex(random_bytes(32));
            $pdo->prepare('INSERT INTO password_reset_tokens (user_id,token_hash,expires_at,requested_by_user_id,created_at) VALUES (?,?,DATE_ADD(NOW(),INTERVAL 30 MINUTE),?,NOW())')->execute([$customer['id'],hash('sha256',$token),$actor['id']]);
            insert_audit_in_transaction($pdo,(int)$actor['id'],'customer.password_reset_initiated',(int)$customer['id'],[]);
            $pdo->commit();
            $_SESSION['admin_reset_link']='reset-password.php?token='.$token;
            admin_flash_redirect('One-time reset link generated. Share it only through an already-verified channel; it expires in 30 minutes.','success','tab=recovery');
        } elseif ($action==='cod_collect') {
            require_admin_permission('payments.review',$actor);
            $orderId=filter_var($_POST['order_id']??null,FILTER_VALIDATE_INT);
            if($orderId===false||$orderId<1)throw new RuntimeException('Choose a valid COD order.');
            $pdo->beginTransaction();
            collect_cod_in_transaction($pdo,$orderId,$actor);
            $pdo->commit();
            admin_flash_redirect('Cash collection is recorded for this delivered order.','success','tab=orders');
        } else { throw new RuntimeException('Unknown admin action.'); }
    } catch (PDOException $ex) {
        if($pdo&&$pdo->inTransaction())$pdo->rollBack();
        cleanup_failed_product_upload($uploadedImage);
        preserve_catalog_draft($action,$actor);
        $message=(string)$ex->getCode()==='23000'?'That email or product slug is already in use.':'The database could not save this change.';
        admin_flash_redirect($message,'error','tab='.rawurlencode($activeTab).($selectedTicketId?'&ticket='.$selectedTicketId:''));
    } catch (Throwable $ex) {
        if($pdo&&$pdo->inTransaction())$pdo->rollBack();
        cleanup_failed_product_upload($uploadedImage);
        preserve_catalog_draft($action,$actor);
        admin_flash_redirect($ex instanceof RuntimeException?$ex->getMessage():'The requested action could not be completed.','error','tab='.rawurlencode($activeTab).($selectedTicketId?'&ticket='.$selectedTicketId:''));
    }
}

$canCRM=has_permission('tickets.view',$actor);$canProducts=has_permission('products.add',$actor)||has_permission('products.edit',$actor)||has_permission('products.inventory',$actor)||has_permission('products.availability',$actor)||has_permission('products.variants',$actor);$canOrders=has_permission('orders.view',$actor)||has_permission('orders.manage',$actor)||has_permission('payments.review',$actor);$canPayments=has_permission('payments.review',$actor);$canRefunds=has_permission('refunds.view',$actor)||has_permission('refunds.review',$actor);$canCategories=has_permission('categories.manage',$actor);$canLogistics=has_permission('logistics.view',$actor)||has_permission('logistics.ship',$actor);$canStaff=has_permission('admins.accounts',$actor)||has_permission('permissions.manage',$actor);$canAudit=has_permission('audit.view',$actor);$dataError='';$stats=[];$tickets=[];$ticket=null;$messages=[];$products=[];$categories=[];$variantsByProduct=[];$orders=[];$orderHistoryById=[];$orderItemsById=[];$shipmentsByOrder=[];$receiptsByOrder=[];$refundRequests=[];$salesTrends=[];$topProducts=[];$categoryPerformance=[];$inventoryWatch=[];$staff=[];$permissionsByUser=[];$routes=[];$settings=[];$audit=[];$customers=[];$resetLink=$_SESSION['admin_reset_link']??'';unset($_SESSION['admin_reset_link']);
$allTabs=['dashboard'=>true];if($canOrders)$allTabs['orders']=true;if($canProducts)$allTabs['products']=true;if($canCategories)$allTabs['categories']=true;if($canStaff)$allTabs['staff']=true;if($canCRM)$allTabs['crm']=true;if($canRefunds)$allTabs['refunds']=true;if($canLogistics)$allTabs['logistics']=true;if(has_permission('settings.tracking',$actor))$allTabs['settings']=true;if(has_permission('customers.recovery',$actor))$allTabs['recovery']=true;if($canAudit)$allTabs['audit']=true;if(!isset($allTabs[$activeTab]))$activeTab='dashboard';
try {
 $pdo=db();
 if($canCRM&&$activeTab==='crm'){$stats['unresolved']=(int)$pdo->query("SELECT COUNT(*) FROM tickets WHERE status<>'Closed' AND category<>'Refund Request'")->fetchColumn();$stats['unassigned']=(int)$pdo->query("SELECT COUNT(*) FROM tickets WHERE status<>'Closed' AND category<>'Refund Request' AND assigned_to_user_id IS NULL")->fetchColumn();$q=trim((string)($_GET['q']??''));$statusFilter=(string)($_GET['status']??'unresolved');$sql="SELECT t.*,u.full_name assigned_name FROM tickets t LEFT JOIN users u ON u.id=t.assigned_to_user_id WHERE t.category<>'Refund Request'";$params=[];if($statusFilter==='unresolved')$sql.=" AND t.status<>'Closed'";elseif(in_array($statusFilter,['New','In Progress','Waiting for Customer','Closed'],true)){$sql.=' AND t.status=?';$params[]=$statusFilter;}if($q!==''){$sql.=' AND (t.ticket_ref LIKE ? OR t.subject LIKE ? OR t.customer_name LIKE ?)';$params[]='%'.$q.'%';$params[]='%'.$q.'%';$params[]='%'.$q.'%';}$sql.=' ORDER BY (t.status="Closed") ASC, t.updated_at DESC LIMIT 200';$s=$pdo->prepare($sql);$s->execute($params);$tickets=$s->fetchAll();if($selectedTicketId){$s=$pdo->prepare("SELECT t.*,u.full_name assigned_name FROM tickets t LEFT JOIN users u ON u.id=t.assigned_to_user_id WHERE t.id=? AND t.category<>'Refund Request'");$s->execute([$selectedTicketId]);$ticket=$s->fetch();if($ticket){$m=$pdo->prepare('SELECT sender_type,author_name,message_text,created_at FROM ticket_messages WHERE ticket_id=? ORDER BY created_at,id');$m->execute([$ticket['id']]);$messages=$m->fetchAll();}}$staff=$pdo->query("SELECT id,full_name,email,role,is_active FROM users WHERE role<>'customer' ORDER BY role,full_name")->fetchAll();}
 if($canProducts&&$activeTab==='products'){$products=$pdo->query('SELECT * FROM products ORDER BY id')->fetchAll();$categories=$pdo->query('SELECT * FROM categories ORDER BY name')->fetchAll();$vs=$pdo->query("SELECT v.*,GROUP_CONCAT(CONCAT(a.name,'=',av.value) ORDER BY a.sort_order,a.name SEPARATOR '; ') AS attributes FROM product_variants v LEFT JOIN product_variant_attribute_values m ON m.variant_id=v.id LEFT JOIN product_attributes a ON a.id=m.attribute_id LEFT JOIN product_attribute_values av ON av.id=m.attribute_value_id GROUP BY v.id ORDER BY v.product_id,v.id");foreach($vs->fetchAll() as $variant)$variantsByProduct[(int)$variant['product_id']][]=$variant;}
 if($canCategories&&$activeTab==='categories'&&!$categories)$categories=$pdo->query('SELECT * FROM categories ORDER BY name')->fetchAll();
 if(($canOrders||$canLogistics)&&in_array($activeTab,['orders','logistics'],true)){
  if($activeTab==='orders'&&$canOrders){$orderSearch=trim((string)($_GET['order_q']??''));$orderSql='SELECT o.*,u.full_name AS account_name FROM orders o LEFT JOIN users u ON u.id=o.user_id WHERE 1=1';$orderParams=[];if($orderSearch!==''){if(has_permission('customers.view',$actor)){$orderSql.=' AND (o.order_ref LIKE ? OR o.customer_name LIKE ? OR o.customer_email LIKE ?)';$like='%'.$orderSearch.'%';$orderParams=[$like,$like,$like];}else{$orderSql.=' AND o.order_ref LIKE ?';$orderParams[]='%'.$orderSearch.'%';}}$orderSql.=' ORDER BY o.created_at DESC LIMIT 200';$os=$pdo->prepare($orderSql);$os->execute($orderParams);$orders=$os->fetchAll();}
  else {$orders=$pdo->query("SELECT o.*,u.full_name AS account_name FROM orders o LEFT JOIN users u ON u.id=o.user_id WHERE o.fulfillment_status IN ('Preparing for Shipment','Waiting for Courier Pickup','Shipped','In Transit') ORDER BY o.created_at DESC LIMIT 200")->fetchAll();}
  if($orders){$localTestPayments=local_card_test_order_ids($pdo,array_column($orders,'id'));$orderIds=array_map(fn($o)=>(int)$o['id'],$orders);$orderMarks=implode(',',array_fill(0,count($orderIds),'?'));$oh=$pdo->prepare("SELECT order_id,status,note,occurred_at FROM order_status_history WHERE order_id IN ($orderMarks) ORDER BY occurred_at,id");$oh->execute($orderIds);foreach($oh->fetchAll() as $row)$orderHistoryById[$row['order_id']][]=$row;$oi=$pdo->prepare("SELECT order_id,product_name,variant_label,variant_attributes_json,quantity,line_total FROM order_items WHERE order_id IN ($orderMarks) ORDER BY id");$oi->execute($orderIds);foreach($oi->fetchAll() as $row)$orderItemsById[$row['order_id']][]=$row;$sh=$pdo->prepare("SELECT * FROM shipment_records WHERE order_id IN ($orderMarks)");$sh->execute($orderIds);foreach($sh->fetchAll() as $row)$shipmentsByOrder[(int)$row['order_id']]=$row;if($canPayments){$pr=$pdo->prepare("SELECT * FROM payment_receipts WHERE order_id IN ($orderMarks) ORDER BY created_at DESC");$pr->execute($orderIds);foreach($pr->fetchAll() as $row)$receiptsByOrder[(int)$row['order_id']][]=$row;}}
 }
 if($canRefunds&&$activeTab==='refunds'){
  $refundRequests=$pdo->query("SELECT rr.*,o.order_ref,o.customer_name,o.customer_email,o.phone,o.address,o.barangay,o.city,o.zip_code,o.created_at order_created_at,o.total,o.subtotal,o.shipping_fee,o.payment_method,o.payment_status,o.fulfillment_status,o.id order_id,t.ticket_ref,t.status ticket_status,t.customer_replied,u.full_name reviewer_name FROM refund_requests rr JOIN orders o ON o.id=rr.order_id LEFT JOIN tickets t ON t.id=rr.ticket_id LEFT JOIN users u ON u.id=rr.reviewed_by_user_id ORDER BY CASE rr.review_status WHEN 'pending' THEN 0 WHEN 'information_requested' THEN 1 ELSE 2 END,rr.created_at DESC LIMIT 300")->fetchAll();
  if($refundRequests){$refundOrderIds=array_values(array_unique(array_map(fn($x)=>(int)$x['order_id'],$refundRequests)));$marks=implode(',',array_fill(0,count($refundOrderIds),'?'));$ri=$pdo->prepare("SELECT order_id,product_name,variant_label,variant_attributes_json,quantity,unit_price,line_total FROM order_items WHERE order_id IN ($marks) ORDER BY id");$ri->execute($refundOrderIds);$refundItemsByOrder=[];foreach($ri->fetchAll() as $item)$refundItemsByOrder[(int)$item['order_id']][]=$item;
    $refundTicketIds=array_values(array_unique(array_filter(array_map(fn($x)=>(int)($x['ticket_id']??0),$refundRequests))));$refundConversationByTicket=[];if($refundTicketIds){$tm=implode(',',array_fill(0,count($refundTicketIds),'?'));$rm=$pdo->prepare("SELECT ticket_id,sender_type,author_name,message_text,created_at FROM ticket_messages WHERE ticket_id IN ($tm) ORDER BY created_at,id");$rm->execute($refundTicketIds);foreach($rm->fetchAll() as $message)$refundConversationByTicket[(int)$message['ticket_id']][]=$message;}
  }else{$refundItemsByOrder=[];$refundConversationByTicket=[];}
}
 if($activeTab==='dashboard'){
   if(has_permission('orders.view',$actor)||has_permission('orders.manage',$actor)){
     $stats['total_orders']=(int)$pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn();
     if(local_card_test_enabled())$stats['local_test_payments']=local_card_test_dashboard($pdo);
     // This is in-site reviewed/collected order value, not evidence of a transfer by a bank or payment processor.
     $paidSql=recognized_payment_sql('o');
     $stats['recognized_revenue']=(float)$pdo->query("SELECT COALESCE(SUM(o.total),0) FROM orders o WHERE $paidSql")->fetchColumn();
     $stats['recognized_orders']=(int)$pdo->query("SELECT COUNT(*) FROM orders o WHERE $paidSql")->fetchColumn();
     $stats['average_order_value']=$stats['recognized_orders']?($stats['recognized_revenue']/$stats['recognized_orders']):0;
     $salesTrends=$pdo->query("SELECT DATE(o.created_at) day,COUNT(*) orders_count,COALESCE(SUM(CASE WHEN $paidSql THEN o.total ELSE 0 END),0) recognized_revenue FROM orders o WHERE o.created_at>=DATE_SUB(CURDATE(),INTERVAL 13 DAY) AND o.created_at<DATE_ADD(CURDATE(),INTERVAL 1 DAY) GROUP BY DATE(o.created_at) ORDER BY day")->fetchAll();
     // Use the database's calendar to keep dates aligned with its saved timestamps.
     $salesEndDate=new DateTimeImmutable((string)$pdo->query('SELECT CURDATE()')->fetchColumn());
     $salesByDay=array_column($salesTrends,null,'day');$salesTrends=[];
     for($offset=13;$offset>=0;$offset--){
       $day=$salesEndDate->modify('-'.$offset.' days')->format('Y-m-d');
       $salesTrends[]=$salesByDay[$day]??['day'=>$day,'orders_count'=>0,'recognized_revenue'=>'0.00'];
     }
     $topProducts=$pdo->query("SELECT oi.product_name,SUM(oi.quantity) units_sold,SUM(oi.line_total) gross_value FROM order_items oi JOIN orders o ON o.id=oi.order_id WHERE $paidSql GROUP BY oi.product_id,oi.product_name ORDER BY units_sold DESC,gross_value DESC LIMIT 8")->fetchAll();
     $categoryPerformance=$pdo->query("SELECT COALESCE(c.name,p.category,'Uncategorized') category_name,SUM(oi.quantity) units_sold,SUM(oi.line_total) gross_value FROM order_items oi JOIN orders o ON o.id=oi.order_id LEFT JOIN products p ON p.id=oi.product_id LEFT JOIN categories c ON c.id=p.category_id WHERE $paidSql GROUP BY COALESCE(c.name,p.category,'Uncategorized') ORDER BY gross_value DESC")->fetchAll();
     // Keep the full category value in the pie while limiting legend size.
     if(count($categoryPerformance)>8){
       $other=['category_name'=>'Other categories','units_sold'=>0,'gross_value'=>0.0];
       foreach(array_slice($categoryPerformance,7) as $category){
         $other['units_sold']+=(int)$category['units_sold'];$other['gross_value']+=(float)$category['gross_value'];
       }
       $categoryPerformance=array_merge(array_slice($categoryPerformance,0,7),[$other]);
     }
   }
   if($canProducts){
     $stats['active_catalog_items']=(int)$pdo->query('SELECT COUNT(*) FROM products WHERE available=1')->fetchColumn();
     // Variant inventory is authoritative for products with saved options.
     $inventoryJoin="FROM products p LEFT JOIN (SELECT product_id,SUM(stock_qty) stock_qty FROM product_variants GROUP BY product_id) v ON v.product_id=p.id WHERE p.available=1";
     $inventoryStats=$pdo->query("SELECT COALESCE(SUM(COALESCE(v.stock_qty,p.stock_qty)),0) inventory_units,COALESCE(SUM(CASE WHEN COALESCE(v.stock_qty,p.stock_qty)<5 THEN 1 ELSE 0 END),0) low_stock $inventoryJoin")->fetch();
     $stats['inventory_units']=(int)$inventoryStats['inventory_units'];$stats['low_stock']=(int)$inventoryStats['low_stock'];
     $inventoryWatch=$pdo->query("SELECT p.id,p.name,COALESCE(v.stock_qty,p.stock_qty) current_stock $inventoryJoin ORDER BY current_stock,p.name,p.id LIMIT 20")->fetchAll();
   }
 }
 if($canStaff&&$activeTab==='staff'){$staff=$pdo->query("SELECT id,full_name,email,role,department,job_title,is_active,created_at FROM users WHERE role<>'customer' ORDER BY role,full_name")->fetchAll();foreach($pdo->query('SELECT user_id,permission_key FROM user_permissions')->fetchAll() as $permRow)$permissionsByUser[$permRow['user_id']][]=$permRow['permission_key'];}
 if($activeTab==='crm'&&has_permission('crm.routing',$actor))$routes=$pdo->query('SELECT category,queue_label FROM category_routes ORDER BY category')->fetchAll();
 if($activeTab==='settings'&&has_permission('settings.tracking',$actor)){foreach($pdo->query('SELECT setting_key,setting_value FROM app_settings')->fetchAll() as $r)$settings[$r['setting_key']]=$r['setting_value'];}
 if($activeTab==='recovery'&&has_permission('customers.view',$actor))$customers=$pdo->query("SELECT id,full_name,email,is_active,created_at FROM users WHERE role='customer' ORDER BY created_at DESC LIMIT 100")->fetchAll();
 if($activeTab==='audit'&&$canAudit)$audit=$pdo->query('SELECT a.*,u.full_name actor_name FROM audit_logs a LEFT JOIN users u ON u.id=a.actor_user_id ORDER BY a.created_at DESC,a.id DESC LIMIT 100')->fetchAll();
} catch(Throwable $ex){error_log('WBDV admin data load failed ['.get_class($ex).']: '.$ex->getMessage());$dataError='The dashboard could not load some data because the database schema may be older or incomplete. Re-importing schema.sql or seed.sql does not add missing columns to existing tables. Back up wbdv_db and follow the database upgrade/repair steps in README-XAMPP.md; do not rerun the one-time legacy migration if its version is already recorded.';}

?><?php $tabLabels=['dashboard'=>'Dashboard','orders'=>'Orders','products'=>'Products','categories'=>'Categories','staff'=>'Staff','crm'=>'Support','refunds'=>'Refund Requests','logistics'=>'Warehouse / Logistics','settings'=>'Settings','recovery'=>'Password Recovery','audit'=>'Audit Log']; ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Admin Workspace - <?=e(APP_NAME)?></title><link rel="stylesheet" href="common.css"><link rel="stylesheet" href="app.css"><meta name="csrf-token" content="<?=e(csrf_token())?>"><link rel="stylesheet" href="homestyle.css"><link rel="stylesheet" href="site-ui.css?v=<?= (int)filemtime(__DIR__ . '/site-ui.css') ?>"><link rel="stylesheet" href="admin-catalog.css?v=<?= (int)filemtime(__DIR__ . '/admin-catalog.css') ?>"><?php if($activeTab==='dashboard'):?><link rel="stylesheet" href="admin-dashboard.css?v=<?= (int)filemtime(__DIR__ . '/admin-dashboard.css') ?>"><?php endif;?><link rel="stylesheet" href="admin-workspace.css?v=<?= (int)filemtime(__DIR__ . '/admin-workspace.css') ?>"></head><body class="admin-workspace" data-admin-page="<?=e($activeTab)?>"><?php require_once __DIR__ . '/includes/admin-presentation.php'; ?><header class="app-header"><a href="index.php" class="app-brand">Babies <span>Baby Products Trading</span></a><nav><span><?=e($actor['full_name'])?> · <?=e(ucfirst($actor['role']))?></span><a href="index.php">Storefront</a><a href="change-password.php">Change Password</a><a href="logout.php">Sign Out</a></nav></header><div class="admin-layout"><aside class="admin-sidebar"><h2>Workspace</h2><?php foreach($allTabs as $tab=>$allowed):?><a class="<?= $activeTab===$tab?'active':'' ?>" href="admin.php?tab=<?=e($tab)?>" <?= $activeTab===$tab?'aria-current="page"':'' ?>><?php admin_presentation_icon($tab); ?><span class="admin-nav-label"><?=e($tabLabels[$tab]??ucfirst($tab))?></span></a><?php endforeach;?><?php if(has_permission('orders.view',$actor)):?><a href="sales-report.php"><?php admin_presentation_icon('sales'); ?><span class="admin-nav-label">Sales reports</span></a><?php endif;?><?php if($canAudit):?><a href="audit-report.php"><?php admin_presentation_icon('audit-report'); ?><span class="admin-nav-label">Audit date viewer</span></a><?php endif;?></aside><main class="admin-main"><div class="page-heading"><div><p class="eyebrow">Operations</p><h1><?=e($tabLabels[$activeTab]??ucfirst($activeTab))?></h1><p><?= $activeTab==='products' ? 'Manage your products, options, and inventory.' : 'Backend permissions are enforced for every state-changing action.' ?></p></div></div><?php if($flash):?><div class="<?= $flashType==='error'?'form-alert':'form-success' ?>" role="status"><?=e($flash)?></div><?php endif;?><?php if($dataError):?><div class="form-alert" role="alert"><?=e($dataError)?></div><?php endif;?>
<?php if($activeTab==='dashboard'):?>
<div class="app-panel"><div class="quick-links"><?php if(has_permission('orders.view',$actor)):?><a class="secondary-button" href="sales-report.php">Weekly / Monthly Sales Report</a><?php endif;?><?php if($canAudit):?><a class="secondary-button" href="audit-report.php">Browse Audit Trail by Date</a><?php endif;?></div></div>
<?php if(isset($stats['local_test_payments'])):?><section class="app-panel" aria-label="Local simulated card payments"><h2>Simulated Card Summary</h2><p>Simulated Card Transactions: <strong><?=number_format($stats['local_test_payments']['count'])?></strong> &middot; Simulated Gross Revenue: <strong>&#8369;<?=number_format($stats['local_test_payments']['total_cents']/100,2)?></strong></p><p class="muted-note">Local simulation totals only. No real funds were transferred. These amounts are excluded from recognized revenue and sales charts.</p></section><?php endif;?>
<div class="dashboard-stats">
<?php if(has_permission('orders.view',$actor)||has_permission('orders.manage',$actor)):?>
<div class="stat-card"><span>Total orders</span><strong><?=number_format((int)($stats['total_orders']??0))?></strong></div>
<div class="stat-card"><span>Recognized order value</span><strong>₱<?=number_format((float)($stats['recognized_revenue']??0),2)?></strong></div>
<div class="stat-card"><span>Average recognized order</span><strong>₱<?=number_format((float)($stats['average_order_value']??0),2)?></strong></div>
<?php endif;?>
<?php if($canProducts):?><div class="stat-card"><span>Active catalog items</span><strong><?=number_format(($stats['active_catalog_items']??0))?></strong></div><div class="stat-card"><span>Units in listed stock</span><strong><?=number_format((int)($stats['inventory_units']??0))?></strong></div><div class="stat-card"><span>Low-stock items</span><strong><?=number_format((int)($stats['low_stock']??0))?></strong></div><?php endif;?>
</div>
<?php if(has_permission('orders.view',$actor)||has_permission('orders.manage',$actor)):?>
<div class="dashboard-chart-grid">
<section class="app-panel dashboard-chart-card" aria-labelledby="sales-trends-title">
  <div class="dashboard-panel-heading"><div><p class="dashboard-kicker">Order performance</p><h2 id="sales-trends-title">Sales trends &middot; Last 14 days</h2></div><span class="dashboard-panel-tag">PHP</span></div>
  <p class="muted-note">Recognized order value by order creation date, including shipping. Approved GCash, recorded COD collections, and verified live cards are included. Cancelled, sandbox, and unverified card orders are excluded.</p>
  <p class="dashboard-chart-status" data-dashboard-chart-status="sales" role="status">The saved figures are available in the table below.</p>
  <div class="dashboard-chart-frame" id="sales-chart-frame" hidden><canvas id="sales-trends-chart" role="img" aria-label="Daily recognized order value for the last fourteen calendar days" aria-describedby="sales-data-summary"></canvas></div>
  <?php if(!array_sum(array_column($salesTrends,'recognized_revenue'))):?><p class="dashboard-empty-note">No recognized sales in this period. Dates with no recognized sales remain zero.</p><?php endif;?>
  <details class="dashboard-data-table" id="sales-data-summary" open><summary>View daily figures</summary><div class="table-wrap"><table><caption class="visually-hidden">Saved sales figures for the last fourteen calendar days</caption><thead><tr><th scope="col">Date</th><th scope="col">Orders</th><th scope="col">Recognized value</th></tr></thead><tbody>
  <?php foreach($salesTrends as $day):?><tr><td><?=e($day['day'])?></td><td><?=number_format((int)$day['orders_count'])?></td><td>&#8369;<?=number_format((float)$day['recognized_revenue'],2)?></td></tr><?php endforeach;?>
  </tbody></table></div></details>
</section>
<section class="app-panel dashboard-chart-card" aria-labelledby="category-performance-title">
  <div class="dashboard-panel-heading"><div><p class="dashboard-kicker">Catalog mix</p><h2 id="category-performance-title">Category performance</h2></div><span class="dashboard-panel-tag">All time</span></div>
  <p class="muted-note">Share of recognized merchandise value, excluding shipping. Categories reflect the current catalog; amounts use saved order-item prices.</p>
  <?php if(!$categoryPerformance || !array_sum(array_column($categoryPerformance,'gross_value'))):?><p class="dashboard-empty-note">No recognized category sales yet. A chart will appear when sales are recorded.</p><?php else:?>
  <p class="dashboard-chart-status" data-dashboard-chart-status="categories" role="status">The saved figures are available in the table below.</p>
  <div class="dashboard-chart-frame dashboard-chart-frame--pie" id="category-chart-frame" hidden><canvas id="category-performance-chart" role="img" aria-label="Category share of recognized merchandise value" aria-describedby="category-data-summary"></canvas></div>
  <details class="dashboard-data-table" id="category-data-summary" open><summary>View category figures</summary><div class="table-wrap"><table><caption class="visually-hidden">Recognized merchandise value by category</caption><thead><tr><th scope="col">Category</th><th scope="col">Units</th><th scope="col">Value</th></tr></thead><tbody>
  <?php foreach($categoryPerformance as $row):?><tr><td><?=e($row['category_name'])?></td><td><?=number_format((int)$row['units_sold'])?></td><td>&#8369;<?=number_format((float)$row['gross_value'],2)?></td></tr><?php endforeach;?>
  </tbody></table></div></details>
  <?php endif;?>
</section>
</div>
<p class="dashboard-recognition-note">These are gross order values, not settlement cashflow or net revenue. Refund review approvals do not establish a completed money transfer and are not deducted.</p>
<section class="app-panel"><h2>Best-selling products</h2><?php if(!$topProducts):?><p>No recognized sales yet.</p><?php else:?><div class="table-wrap"><table><thead><tr><th>Product</th><th>Units</th><th>Value</th></tr></thead><tbody><?php foreach($topProducts as $row):?><tr><td><?=e($row['product_name'])?></td><td><?=number_format((int)$row['units_sold'])?></td><td>&#8369;<?=number_format((float)$row['gross_value'],2)?></td></tr><?php endforeach;?></tbody></table></div><?php endif;?></section>
<?php else:?><div class="app-panel"><h2>Sales analytics</h2><p>Sales analytics are restricted for this account.</p></div><?php endif;?>
<?php if($canProducts):?>
<section class="app-panel inventory-watch-panel">
  <div class="dashboard-panel-heading"><div><p class="dashboard-kicker">Stock health</p><h2>Inventory watch</h2></div><a class="secondary-button" href="admin.php?tab=products">Manage inventory</a></div>
  <p class="muted-note">Up to 20 active products, lowest stock first. Products with options use combined variant stock.</p>
  <div class="inventory-watch-legend"><span class="inventory-legend-out">Out of stock: 0</span><span class="inventory-legend-low">Low stock: 1&ndash;4</span><span>Healthy stock: 5 or more</span></div>
  <?php if(!$inventoryWatch):?><p>No active products are available to monitor.</p><?php else:?>
  <div class="table-wrap"><table class="inventory-watch-table"><thead><tr><th scope="col">Product</th><th scope="col">Current stock</th><th scope="col">Status</th></tr></thead><tbody>
  <?php foreach($inventoryWatch as $lp): $stock=(int)$lp['current_stock'];$stockLevel=$stock===0?'out':($stock<5?'low':'healthy');?><tr class="inventory-stock-<?=e($stockLevel)?>"><td><?=e($lp['name'])?></td><td class="inventory-stock-number"><?=number_format($stock)?></td><td><span class="inventory-stock-label"><?=$stock===0?'Out of stock':($stock<5?'Low stock':'Healthy stock')?></span></td></tr><?php endforeach;?>
  </tbody></table></div><?php endif;?>
</section>
<?php endif;?>
<div class="app-panel"><h2>Business operations</h2><div class="quick-links"><?php if($canOrders):?><a class="secondary-button" href="admin.php?tab=orders">Manage orders and payments</a><?php endif;?><?php if($canProducts):?><a class="secondary-button" href="admin.php?tab=products">Products & inventory</a><?php endif;?><?php if($canCategories):?><a class="secondary-button" href="admin.php?tab=categories">Manage categories</a><?php endif;?><?php if($canLogistics):?><a class="secondary-button" href="admin.php?tab=logistics">Warehouse / Logistics</a><?php endif;?></div></div>
<?php elseif($activeTab==='crm'):?><div class="crm-layout"><section class="app-panel"><div class="panel-toolbar"><form method="get" class="filter-form"><input type="hidden" name="tab" value="crm"><input name="q" value="<?=e($_GET['q']??'')?>" placeholder="Search reference, subject, or name"><select name="status"><option value="unresolved" <?=($_GET['status']??'unresolved')==='unresolved'?'selected':''?>>All unresolved</option><?php foreach(['New','In Progress','Waiting for Customer','Closed'] as $st):?><option value="<?=e($st)?>" <?=($_GET['status']??'')===$st?'selected':''?>><?=e($st)?></option><?php endforeach;?></select><button class="secondary-button" type="submit">Search</button></form></div><p class="muted-note">Shared unresolved queue · New tickets remain unassigned · Customer Replied is an indicator, not a status.</p><?php if(has_permission('crm.routing',$actor)&&$routes):?><details class="app-panel inline-routing"><summary>Category routing labels</summary><p class="muted-note">These labels help organize work; they do not hide unassigned tickets or auto-assign ownership.</p><?php foreach($routes as $route):?><form method="post" class="routing-form"><?=csrf_field()?><input type="hidden" name="action" value="routing_save"><input type="hidden" name="category" value="<?=e($route['category'])?>"><label><?=e($route['category'])?><input name="queue_label" value="<?=e($route['queue_label'])?>" maxlength="100" required></label><button class="secondary-button" type="submit">Save</button></form><?php endforeach;?></details><?php endif;?><div class="ticket-queue"><?php foreach($tickets as $t):?><a class="queue-ticket <?= (int)$t['id']===$selectedTicketId?'selected':'' ?>" href="admin.php?tab=crm&ticket=<?=(int)$t['id']?>"><span class="queue-ticket-top"><strong><?=e($t['ticket_ref'])?></strong><span class="status-pill status-<?=e(strtolower(str_replace(' ','-',$t['status'])))?>"><?=e($t['status'])?></span></span><strong><?=e($t['subject'])?></strong><span><?=e($t['category'])?><?= (int)$t['customer_replied']?' · Customer Replied':'' ?></span><small>Owner: <?=e($t['assigned_name']??'Unassigned')?> · <?=e($t['updated_at'])?></small><?php if(has_permission('customers.view',$actor)):?><small><?=e($t['customer_name'])?> · <?=e($t['customer_email'])?></small><?php endif;?></a><?php endforeach;?><?php if(!$tickets):?><p>No tickets match this filter.</p><?php endif;?></div></section><section class="app-panel ticket-workspace"><?php if(!$ticket):?><h2>Select a ticket</h2><p>Choose a case from the shared queue to view its conversation and available actions.</p><?php else:?><div class="ticket-heading"><div><span class="muted-label">Ticket reference</span><strong><?=e($ticket['ticket_ref'])?></strong></div><span class="status-pill status-<?=e(strtolower(str_replace(' ','-',$ticket['status'])))?>"><?=e($ticket['status'])?></span></div><h2><?=e($ticket['subject'])?></h2><p><?=e($ticket['category'])?> · Created <?=e($ticket['created_at'])?></p><div class="ticket-customer-detail"><?php if(has_permission('customers.view',$actor)):?><strong><?=e($ticket['customer_name'])?></strong><span><?=e($ticket['customer_email'])?></span><?php else:?><strong>Customer details restricted</strong><span>Customer-information permission required</span><?php endif;?></div><?php if((int)$ticket['customer_replied']):?><p class="reply-indicator">Customer Replied</p><?php endif;?><p>Assigned to: <strong><?=e($ticket['assigned_name']??'Unassigned')?></strong></p><div class="conversation-list"><?php foreach($messages as $m):?><article class="conversation-message <?=e($m['sender_type'])?>"><div class="message-meta"><strong><?=e($m['sender_type']==='customer'&&!has_permission('customers.view',$actor)?'Customer':$m['author_name'])?></strong><span><?=e($m['created_at'])?></span></div><p><?=nl2br(e($m['message_text']))?></p></article><?php endforeach;?></div><div class="ticket-actions"><?php if(has_permission('tickets.claim',$actor)&&empty($ticket['assigned_to_user_id'])&&$ticket['status']!=='Closed'):?><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="ticket_claim"><input type="hidden" name="ticket_id" value="<?=(int)$ticket['id']?>"><button class="primary-button" type="submit">Claim Ticket</button></form><?php endif;?><?php if(has_permission('tickets.status',$actor)):?><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="ticket_status"><input type="hidden" name="ticket_id" value="<?=(int)$ticket['id']?>"><select name="status"><?php foreach(['New','In Progress','Waiting for Customer','Closed'] as $st):?><option value="<?=e($st)?>" <?=$ticket['status']===$st?'selected':''?>><?=e($st)?></option><?php endforeach;?></select><button class="secondary-button" type="submit">Update Status</button></form><?php endif;?><?php if(has_permission('tickets.assign',$actor)):?><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="ticket_assign"><input type="hidden" name="ticket_id" value="<?=(int)$ticket['id']?>"><select name="assignee_id" required><option value="">Assign to…</option><?php foreach($staff as $st):?><option value="<?=(int)$st['id']?>" <?=((int)($ticket['assigned_to_user_id']??0)===(int)$st['id'])?'selected':''?>><?=e($st['full_name'])?> (<?=e($st['role'])?>)</option><?php endforeach;?></select><button class="secondary-button" type="submit">Assign</button></form><?php endif;?></div><?php if(has_permission('tickets.reply',$actor)&&$ticket['status']!=='Closed'):?><form method="post" class="app-form reply-form"><?=csrf_field()?><input type="hidden" name="action" value="ticket_reply"><input type="hidden" name="ticket_id" value="<?=(int)$ticket['id']?>"><label for="reply">Reply to customer</label><textarea id="reply" name="message" rows="4" maxlength="10000" required></textarea><button class="primary-button" type="submit">Save Reply</button></form><?php endif;?><?php endif;?></section></div>
<?php elseif($activeTab==='products'):?>
<section class="admin-catalog" aria-label="Product catalog management">
<?php if(has_permission('products.add',$actor)): $createRetry=catalog_draft_matches($catalogDraft,'product_save',0); $createValues=$createRetry?$catalogDraft['values']:[];?>
<details class="app-panel catalog-create-panel"<?=$createRetry?' open':''?>><summary><span>Add product</span></summary>
<form method="post" enctype="multipart/form-data" class="admin-form-grid catalog-product-form"><?=csrf_field()?>
<input type="hidden" name="action" value="product_save"><input type="hidden" name="product_id" value="0">
<?php render_catalog_retry($catalogDraft,'product_save',0);?>
<label>Product name<input name="name" value="<?=e(catalog_draft_value($createValues,'name'))?>" required maxlength="200"></label><label>Slug (lowercase with hyphens)<input name="slug" value="<?=e(catalog_draft_value($createValues,'slug'))?>" required pattern="[a-z0-9-]{3,100}"></label>
<label>Price (PHP)<input name="price" value="<?=e(catalog_draft_value($createValues,'price'))?>" required inputmode="decimal" pattern="\d{1,8}(\.\d{1,2})?"></label>
<label>Category<select name="category" required><?php foreach($categories as $cat):?><option value="<?=e($cat['name'])?>" <?=strcasecmp(catalog_draft_value($createValues,'category','Uncategorized'),$cat['name'])===0?'selected':''?>><?=e($cat['name'])?></option><?php endforeach;?></select></label>
<?php if(has_permission('products.inventory',$actor)):?><label>Initial stock<input name="stock_qty" type="number" min="0" max="10000000" value="<?=e(catalog_draft_value($createValues,'stock_qty','0'))?>" required></label><?php else:?><input type="hidden" name="stock_qty" value="0"><p class="muted-note">Initial stock will be zero; inventory permission is required to add stock.</p><?php endif;?>
<label class="full-span">Description<textarea name="description" rows="3" required maxlength="10000"><?=e(catalog_draft_value($createValues,'description'))?></textarea></label>
<details class="catalog-image-editor full-span"<?=$createRetry?' open':''?>><summary>Product image</summary><div class="product-image-picker" data-product-image-picker><div class="product-image-preview" hidden><img alt="Selected product image preview" data-product-image-preview><span data-product-image-status>Preview before saving</span></div><label class="image-dropzone" data-image-dropzone><input type="file" name="product_image" accept="image/jpeg,image/png,image/webp" data-product-image-file><strong>Choose or drop an image</strong><small>JPG, PNG, or WebP · up to 5 MB.</small></label><button type="button" class="secondary-button image-clear-button" data-image-clear hidden>Clear selected upload</button><p class="image-upload-error" data-image-upload-error role="status" hidden></p><details class="catalog-image-path"<?=$createRetry?' open':''?>><summary>Use an existing image path</summary><label>Image path<input name="image_path" value="<?=e(catalog_draft_value($createValues,'image_path','images/boy-product1.png'))?>" placeholder="images/product.png" data-product-image-path></label><p class="muted-note">Choose an existing path or upload an image. An upload replaces this path.</p></details></div></details>
<?php if(has_permission('products.availability',$actor)):?><label class="checkbox-label"><input type="checkbox" name="available" <?=catalog_draft_value($createValues,'available','1')==='1'?'checked':''?>> Available</label><?php else:?><p class="muted-note">The new product will remain hidden until an authorized user enables availability.</p><?php endif;?>
<div class="catalog-form-actions"><button class="primary-button" type="submit">Create Product</button></div></form></details><?php endif;?>
<div class="app-panel catalog-inventory-panel"><div class="catalog-heading"><h2>Catalog</h2><span class="catalog-count"><?=number_format(count($products))?> <?=count($products)===1?'product':'products'?></span></div>
<div class="catalog-product-list">
<?php foreach($products as $p):
    $productVariants=$variantsByProduct[(int)$p['id']]??[];
    $hasProductVariants=count($productVariants)>0;
    $variantPrices=array_map(fn($v)=>(float)$v['price'],$productVariants);
    $combinedStock=$hasProductVariants?array_sum(array_map(fn($v)=>(int)$v['stock_qty'],$productVariants)):(int)$p['stock_qty'];
    $productStatusClass=!$p['available']?'is-hidden':($combinedStock<=0?'is-out-of-stock':'is-available');
    $productStatusLabel=!$p['available']?'Hidden':($combinedStock<=0?'Out of Stock':'Available');
    $canEditProduct=has_permission('products.edit',$actor)||has_permission('products.inventory',$actor)||has_permission('products.availability',$actor);
    $canEditVariants=has_permission('products.variants',$actor)&&has_permission('products.inventory',$actor);
    $productRetry=catalog_draft_matches($catalogDraft,'product_save',(int)$p['id']);
    $productValues=$productRetry?$catalogDraft['values']:[];
    $variantProductRetry=$catalogDraft!==null&&($catalogDraft['action']??'')==='variant_save'&&(int)($catalogDraft['product_id']??0)===(int)$p['id'];
    $addVariantRetry=catalog_draft_matches($catalogDraft,'variant_save',(int)$p['id']);
    $addVariantValues=$addVariantRetry?$catalogDraft['values']:[];
?>
<article class="catalog-product-card">
<div class="catalog-product-summary"><img class="catalog-product-thumb" src="<?=e($p['image_path'])?>" alt="" loading="lazy"><div class="catalog-product-identity"><h3><?=e($p['name'])?></h3><p><?=e($p['category'])?><?php if($hasProductVariants):?> <span>· <?=count($productVariants)?> <?=count($productVariants)===1?'variant':'variants'?></span><?php endif;?></p></div><div class="catalog-metric"><span><?=$hasProductVariants?'Option prices':'Price'?></span><strong><?php if($hasProductVariants):?><span class="catalog-price-amount">₱<?=number_format(min($variantPrices),2)?></span><?php if(min($variantPrices)!==max($variantPrices)):?><wbr><span class="catalog-price-amount">–₱<?=number_format(max($variantPrices),2)?></span><?php endif;?><?php else:?><span class="catalog-price-amount">₱<?=number_format((float)$p['price'],2)?></span><?php endif;?></strong></div><div class="catalog-metric"><span><?=$hasProductVariants?'Combined stock':'Stock'?></span><strong><?=number_format($combinedStock)?> <small>units</small></strong></div><span class="catalog-status <?=e($productStatusClass)?>"><?=e($productStatusLabel)?></span></div>
<?php if($canEditProduct||$canEditVariants):?><details class="catalog-product-editor"<?=$productRetry||$variantProductRetry?' open':''?>><summary>Manage product</summary><div class="catalog-workspace">
<?php if($canEditProduct):?><section class="catalog-editor-section"><h4>Product details</h4><form method="post" enctype="multipart/form-data" class="admin-form-grid catalog-product-form"><?=csrf_field()?>
<input type="hidden" name="action" value="product_save"><input type="hidden" name="product_id" value="<?=(int)$p['id']?>">
<?php render_catalog_retry($catalogDraft,'product_save',(int)$p['id']);?>
<?php if(has_permission('products.edit',$actor)):?>
<label>Name<input name="name" value="<?=e(catalog_draft_value($productValues,'name',$p['name']))?>" required maxlength="200"></label><label>Category<select name="category" required><?php foreach($categories as $cat):?><option value="<?=e($cat['name'])?>" <?=catalog_draft_value($productValues,'category',$p['category'])===$cat['name']?'selected':''?>><?=e($cat['name'])?></option><?php endforeach;?></select></label>
<label>Slug<input name="slug" value="<?=e(catalog_draft_value($productValues,'slug',$p['slug']))?>" required pattern="[a-z0-9-]{3,100}"></label>
<?php if(!$hasProductVariants):?><label>Price (PHP)<input name="price" value="<?=e(catalog_draft_value($productValues,'price',$p['price']))?>" required inputmode="decimal" pattern="\d{1,8}(\.\d{1,2})?"></label><?php endif;?>
<label class="full-span">Description<textarea name="description" required rows="3" maxlength="10000"><?=e(catalog_draft_value($productValues,'description',$p['description']))?></textarea></label>
<details class="catalog-image-editor full-span"<?=$productRetry?' open':''?>><summary>Change product image</summary><div class="product-image-picker" data-product-image-picker><div class="product-image-preview" data-product-image-current><img src="<?=e($p['image_path'])?>" alt="Current product image" data-product-image-preview><span data-product-image-status>Current image</span></div><label class="image-dropzone" data-image-dropzone><input type="file" name="product_image" accept="image/jpeg,image/png,image/webp" data-product-image-file><strong>Choose or drop a replacement</strong><small>JPG, PNG, or WebP · up to 5 MB. Leave empty to keep the current image.</small></label><button type="button" class="secondary-button image-clear-button" data-image-clear hidden>Clear selected upload</button><p class="image-upload-error" data-image-upload-error role="status" hidden></p><details class="catalog-image-path"<?=$productRetry?' open':''?>><summary>Use an existing image path</summary><label>Image path<input name="image_path" value="<?=e(catalog_draft_value($productValues,'image_path',$p['image_path']))?>" data-product-image-path></label></details></div></details>
<?php endif;?>
<?php if(!$hasProductVariants&&has_permission('products.inventory',$actor)):?><label>Stock<input name="stock_qty" type="number" min="0" max="10000000" value="<?=e(catalog_draft_value($productValues,'stock_qty',$p['stock_qty']))?>" required></label><?php endif;?>
<?php if($hasProductVariants&&(has_permission('products.edit',$actor)||has_permission('products.inventory',$actor))):?><details class="catalog-product-defaults full-span"<?=$productRetry?' open':''?>><summary>Product defaults</summary><p class="muted-note">Variants use their own prices and stock below. These stored product values are retained; saving a variant synchronizes the product stock to the combined total.</p><div class="catalog-defaults-grid">
<?php if(has_permission('products.edit',$actor)):?><label>Product-level price (PHP)<input name="price" value="<?=e(catalog_draft_value($productValues,'price',$p['price']))?>" required inputmode="decimal" pattern="\d{1,8}(\.\d{1,2})?"></label><?php endif;?>
<?php if(has_permission('products.inventory',$actor)):?><label>Stored product stock<input name="stock_qty" type="number" min="0" max="10000000" value="<?=e(catalog_draft_value($productValues,'stock_qty',$p['stock_qty']))?>" required></label><?php endif;?>
</div></details><?php endif;?>
<?php if(has_permission('products.availability',$actor)):?><label class="checkbox-label"><input type="checkbox" name="available" <?=catalog_draft_value($productValues,'available',$p['available'])==='1'?'checked':''?>> Available in shop</label><?php endif;?>
<div class="catalog-form-actions"><button type="submit" class="secondary-button">Save Product</button></div></form></section><?php endif;?>
<?php if($canEditVariants):?><section class="catalog-editor-section catalog-variants-section"><div class="catalog-section-heading"><h4>Variants</h4><span class="catalog-count"><?=count($productVariants)?> <?=count($productVariants)===1?'option':'options'?></span></div>
<?php if(!$productVariants):?><p class="muted-note">Add variants when this product needs separate options, prices, or stock.</p><?php endif;?>
<div class="catalog-variant-list">
<?php foreach($productVariants as $v): $variantRetry=catalog_draft_matches($catalogDraft,'variant_save',(int)$p['id'],(int)$v['id']); $variantValues=$variantRetry?$catalogDraft['values']:[];?><details class="catalog-variant-row"<?=$variantRetry?' open':''?>><summary><span class="catalog-variant-name"><?=e($v['label'])?><?php if(!empty($v['sku'])):?><small><?=e($v['sku'])?></small><?php endif;?></span><strong>₱<?=number_format((float)$v['price'],2)?></strong><span><?=number_format((int)$v['stock_qty'])?> units</span><span class="catalog-status <?=!$v['is_available']?'is-hidden':((int)$v['stock_qty']<=0?'is-out-of-stock':'is-available')?>"><?=!$v['is_available']?'Hidden':((int)$v['stock_qty']<=0?'Out of Stock':'Available')?></span><span class="catalog-edit-label">Edit</span></summary>
<form method="post" class="variant-form catalog-variant-form"><?=csrf_field()?><input type="hidden" name="action" value="variant_save"><input type="hidden" name="product_id" value="<?=(int)$p['id']?>"><input type="hidden" name="variant_id" value="<?=(int)$v['id']?>"><?php render_catalog_retry($catalogDraft,'variant_save',(int)$p['id'],(int)$v['id']);?><label>SKU<input name="sku" value="<?=e(catalog_draft_value($variantValues,'sku',$v['sku']??''))?>" maxlength="100"></label><label>Attributes<input name="attributes" value="<?=e(catalog_draft_value($variantValues,'attributes',$v['attributes']??''))?>" required placeholder="Size=Small; Color=Pink"></label><label>Price (PHP)<input name="price" type="number" min="0.01" step="0.01" value="<?=e(catalog_draft_value($variantValues,'price',$v['price']))?>" required></label><label>Stock<input name="stock_qty" type="number" min="0" max="10000000" value="<?=e(catalog_draft_value($variantValues,'stock_qty',$v['stock_qty']))?>" required></label><label class="checkbox-label"><input type="checkbox" name="is_available" <?=catalog_draft_value($variantValues,'is_available',$v['is_available'])==='1'?'checked':''?>> Available</label><button class="secondary-button" type="submit">Save Variant</button></form></details><?php endforeach;?>
</div>
<details class="catalog-variant-add"<?=$addVariantRetry?' open':''?>><summary>Add variant</summary><p class="muted-note">Use matching attribute names for every option, for example Size=Small; Color=Pink.</p><form method="post" class="variant-form catalog-variant-form"><?=csrf_field()?><input type="hidden" name="action" value="variant_save"><input type="hidden" name="product_id" value="<?=(int)$p['id']?>"><input type="hidden" name="variant_id" value="0"><?php render_catalog_retry($catalogDraft,'variant_save',(int)$p['id']);?><label>SKU (optional)<input name="sku" value="<?=e(catalog_draft_value($addVariantValues,'sku'))?>" maxlength="100"></label><label>Attributes<input name="attributes" value="<?=e(catalog_draft_value($addVariantValues,'attributes'))?>" required placeholder="Size=Small; Color=Pink"></label><label>Price (PHP)<input name="price" type="number" min="0.01" step="0.01" value="<?=e(catalog_draft_value($addVariantValues,'price'))?>" required></label><label>Stock<input name="stock_qty" type="number" min="0" max="10000000" value="<?=e(catalog_draft_value($addVariantValues,'stock_qty','0'))?>" required></label><label class="checkbox-label"><input type="checkbox" name="is_available" <?=catalog_draft_value($addVariantValues,'is_available','1')==='1'?'checked':''?>> Available</label><button class="primary-button" type="submit">Add Variant</button></form></details>
</section><?php endif;?>
</div></details><?php endif;?>
</article><?php endforeach;?>
<?php if(!$products):?><p class="catalog-empty-state">Your catalog is empty. Add a product to get started.</p><?php endif;?>
</div></div></section>
<?php elseif($activeTab==='orders'):?>
<div class="app-panel"><h2>Order Management</h2><p class="muted-note">Payment and fulfillment are separate. GCash submissions require authorized staff review; cards require processor confirmation. Record transit and delivery from actual shipment updates. After a COD order is delivered, an authorized payment reviewer can record cash collection.</p><form method="get" class="filter-form"><input type="hidden" name="tab" value="orders"><input name="order_q" value="<?=e($_GET['order_q']??'')?>" placeholder="Search order reference<?=has_permission('customers.view',$actor)?', customer name, or email':''?>"><button class="secondary-button" type="submit">Search Orders</button></form>
<div class="table-wrap order-management-wrap"><table class="order-management-table"><thead><tr><th>Order / Customer</th><th>Total</th><th>Payment review</th><th>Fulfillment</th><th>Actions</th></tr></thead><tbody>
<?php foreach($orders as $o):?><tr><td><strong><?=e($o['order_ref'])?></strong><?php if(has_permission('customers.view',$actor)):?><small><?=e($o['customer_name'])?> · <?=e($o['customer_email'])?></small><?php else:?><small>Customer details restricted</small><?php endif;?><small><?=e($o['created_at'])?></small></td><td><?= "\u{20B1}" . number_format((float)$o['total'], 2, '.', ',') ?></td><td><strong><?=e($o['payment_method']==='card'?'Credit/Debit Card':strtoupper($o['payment_method']))?></strong><small><?php if(isset($localTestPayments[(int)$o['id']])):?><span class="admin-badge" data-tone="success">Payment Approved</span><?php else:?><?=e(str_replace('_',' ',$o['payment_status']))?><?php endif;?></small>
<?php if($canPayments && $o['payment_method']==='gcash' && in_array($o['payment_status'],['pending','awaiting_verification'],true)):?><div class="order-action-wrap"><button type="button" class="order-action-button" data-order-panel-toggle="order-payment-<?=(int)$o['id']?>" aria-controls="order-payment-<?=(int)$o['id']?>" aria-expanded="false">Review Payment</button><div class="order-action-panel" tabindex="-1" id="order-payment-<?=(int)$o['id']?>" hidden><?php if($o['payment_method']==='gcash'):?><div class="receipt-list"><?php foreach($receiptsByOrder[(int)$o['id']]??[] as $receipt):?><p><a href="receipt-download.php?id=<?=(int)$receipt['id']?>"><?=e(strtoupper($receipt['mime_type']))?> receipt</a> · <?=e($receipt['status'])?> · <?=e($receipt['created_at'])?></p><?php endforeach;?><?php if(empty($receiptsByOrder[(int)$o['id']])):?><p>No receipt has been submitted yet.</p><?php endif;?></div><?php endif;?><form method="post" class="table-edit-form"><?=csrf_field()?><input type="hidden" name="action" value="payment_review"><input type="hidden" name="order_id" value="<?=(int)$o['id']?>"><label>Staff decision<select name="decision"><option value="approve">Approve submission</option><option value="reject">Reject submission</option></select></label><button class="secondary-button" type="submit">Save Review</button></form></div></div><?php endif;?>
<?php if($canPayments && $o['payment_method']==='gcash' && $o['payment_status']==='rejected' && $o['fulfillment_status']!=='Cancelled'):?><div class="order-action-wrap"><button type="button" class="order-action-button order-action-button--secondary" data-order-panel-toggle="order-rejection-<?=(int)$o['id']?>" aria-controls="order-rejection-<?=(int)$o['id']?>" aria-expanded="false">Next Step After Rejection</button><div class="order-action-panel" tabindex="-1" id="order-rejection-<?=(int)$o['id']?>" hidden><form method="post" class="table-edit-form"><?=csrf_field()?><input type="hidden" name="action" value="payment_rejection_action"><input type="hidden" name="order_id" value="<?=(int)$o['id']?>"><label>Staff action<select name="rejection_action"><option value="retry">Allow retry / resubmission</option><option value="cancel">Cancel order</option><option value="continue_cod">Continue explicitly as COD</option></select></label><button class="secondary-button" type="submit">Apply Next Step</button><small>No customer comment is required. Changing to COD is explicitly recorded and not silent.</small></form></div></div><?php endif;?>
<?php if($canPayments&&$o['payment_method']==='cod'&&$o['payment_status']==='cod_pending'&&$o['fulfillment_status']==='Delivered'):?><form method="post" class="table-edit-form"><?=csrf_field()?><input type="hidden" name="action" value="cod_collect"><input type="hidden" name="order_id" value="<?=(int)$o['id']?>"><p>Record collection only after confirming that the full cash payment was received.</p><button class="secondary-button" type="submit">Record COD Collected</button></form><?php endif;?>
<?php if($canPayments&&$o['payment_method']==='card'&&in_array($o['payment_status'],['pending','awaiting_verification'],true)&&(app_config()['paymongo_confirmation_mode']??'webhook')==='api'&&!local_card_test_enabled()):?><form method="post" class="table-edit-form"><?=csrf_field()?><input type="hidden" name="action" value="card_reconcile"><input type="hidden" name="order_id" value="<?=(int)$o['id']?>"><button class="secondary-button" type="submit">Verify Gateway Payment</button></form><?php endif;?>
<?php if($o['payment_method']==='card'&&in_array($o['payment_status'],['pending','awaiting_verification','rejected'],true)):?><small>Card payment is managed by the processor. Reconcile its checkout session; manual approval and COD conversion are unavailable.</small><?php endif;?>
</td><td><?=e($o['fulfillment_status'])?><?php if(isset($shipmentsByOrder[(int)$o['id']])):?><small>Internal reference: <?=e($shipmentsByOrder[(int)$o['id']]['shipment_ref'])?></small><?php endif;?></td><td class="order-actions-cell"><div class="order-actions">
<?php if(has_permission('orders.manage',$actor) && !in_array($o['fulfillment_status'],['Delivered','Cancelled'],true)):?><div class="order-action-wrap"><button type="button" class="order-action-button" data-order-panel-toggle="order-fulfillment-<?=(int)$o['id']?>" aria-controls="order-fulfillment-<?=(int)$o['id']?>" aria-expanded="false">Update Fulfillment</button><div class="order-action-panel" tabindex="-1" id="order-fulfillment-<?=(int)$o['id']?>" hidden><?php $allowedNext=match($o['fulfillment_status']){'Order Received'=>['Processing','Cancelled'],'Processing'=>['Preparing for Shipment','Cancelled'],'Preparing for Shipment'=>['Waiting for Courier Pickup','Cancelled'],'Waiting for Courier Pickup'=>['Shipped','Cancelled'],'Shipped'=>['In Transit'],'In Transit'=>['Delivered'],default=>[]};?><form method="post" class="table-edit-form" data-fulfillment-form><?=csrf_field()?><input type="hidden" name="action" value="order_status"><input type="hidden" name="order_id" value="<?=(int)$o['id']?>"><label>Next status<select name="status" required><?php foreach($allowedNext as $st):if($st==='Shipped'&&!has_permission('logistics.ship',$actor))continue;?><option value="<?=e($st)?>"><?=e($st)?></option><?php endforeach;?></select></label><?php if(has_permission('logistics.ship',$actor)&&$o['fulfillment_status']==='Waiting for Courier Pickup'):?><label>Courier name<input name="courier_name" maxlength="120" placeholder="Required when marking Shipped" data-shipment-input></label><label>Courier-issued tracking number<input name="courier_tracking_number" maxlength="160" placeholder="Enter actual courier tracking code" data-shipment-input></label><?php endif;?><button class="secondary-button" type="submit">Save Status</button></form></div></div><?php endif;?>
<?php if(has_permission('logistics.view',$actor)&&isset($shipmentsByOrder[(int)$o['id']])):?><a class="secondary-button order-action-link" href="waybill.php?order_id=<?=(int)$o['id']?>">Preview Waybill</a><?php endif;?>
<div class="order-action-wrap"><button type="button" class="order-action-button order-action-button--secondary" data-order-panel-toggle="order-history-<?=(int)$o['id']?>" aria-controls="order-history-<?=(int)$o['id']?>" aria-expanded="false">View Items &amp; Status History</button><div class="order-action-panel" tabindex="-1" id="order-history-<?=(int)$o['id']?>" hidden><h4>Items</h4><ul class="order-detail-list"><?php foreach($orderItemsById[$o['id']]??[] as $line):?><li><?=e($line['product_name'])?><?php if($line['variant_label']):?> — <?=e($line['variant_label'])?><?php endif;?> × <?=(int)$line['quantity']?> — ₱<?=number_format((float)$line['line_total'],2)?></li><?php endforeach;?></ul><h4>Status History</h4><ol class="order-detail-list"><?php foreach($orderHistoryById[$o['id']]??[] as $step):?><li><strong><?=e($step['status'])?></strong> · <?=e($step['occurred_at'])?><?php if($step['note']):?> — <?=e($step['note'])?><?php endif;?></li><?php endforeach;?></ol></div></div></div></td></tr><?php endforeach;?><?php if(!$orders):?><tr><td colspan="5">No orders match this view.</td></tr><?php endif;?></tbody></table></div></div>
<?php elseif($activeTab==='categories'):?>
<?php if(!$canCategories):?><div class="app-panel"><p>You do not have permission to manage categories.</p></div><?php else:?><div class="app-panel"><h2>Add Category</h2><form method="post" class="admin-form-grid"><?=csrf_field()?><input type="hidden" name="action" value="category_save"><input type="hidden" name="category_id" value="0"><label>Category name<input name="name" maxlength="100" required></label><label>Description<input name="description" maxlength="500"></label><button class="primary-button" type="submit">Create Category</button></form></div><div class="app-panel"><h2>Existing Categories</h2><?php foreach($categories as $cat):?><div class="category-row"><form method="post" class="admin-form-grid"><?=csrf_field()?><input type="hidden" name="action" value="category_save"><input type="hidden" name="category_id" value="<?=(int)$cat['id']?>"><label>Name<input name="name" value="<?=e($cat['name'])?>" maxlength="100" required></label><label>Description<input name="description" value="<?=e($cat['description']??'')?>" maxlength="500"></label><button class="secondary-button" type="submit">Save</button></form><form method="post" onsubmit="return confirm('Delete this category? Products must be reassigned first.');"><?=csrf_field()?><input type="hidden" name="action" value="category_delete"><input type="hidden" name="category_id" value="<?=(int)$cat['id']?>"><button class="secondary-button" type="submit">Delete</button></form></div><?php endforeach;?></div><?php endif;?>
<?php elseif($activeTab==='refunds'):?>
<div class="app-panel"><h2>Refund Requests</h2><p class="muted-note">This queue is separate from Support. Approval records a review decision only; no money is transferred by this website.</p><?php if(!$canRefunds):?><p>You do not have permission to view refund requests.</p><?php elseif(!$refundRequests):?><p>No refund requests have been recorded.</p><?php else:?><div class="table-wrap"><table><thead><tr><th>Request / Order</th><th>Customer</th><th>Status</th><th>Review</th></tr></thead><tbody><?php foreach($refundRequests as $rr):?><tr id="refund-<?= (int)$rr['id']?>"><td><strong><?=e($rr['refund_ref'])?></strong><small>Order <?=e($rr['order_ref'])?></small><small>Placed <?=e($rr['order_created_at'])?> · <?=e($rr['fulfillment_status'])?></small><small>₱<?=number_format((float)$rr['total'],2)?> · <?=e(strtoupper($rr['payment_method']))?> / <?=e(str_replace('_',' ',$rr['payment_status']))?></small><small><?=e($rr['request_type'])?> · Request <?=e($rr['created_at'])?></small><?php
$refundReason='';
foreach($refundConversationByTicket[(int)($rr['ticket_id']??0)]??[] as $refundMessage) {
    if($refundMessage['sender_type']==='customer') {$refundReason=(string)$refundMessage['message_text'];break;}
}
?>
<?php if($refundReason!==''):?><p class="refund-customer-reason"><strong>Customer reason:</strong><br><?=nl2br(e($refundReason))?></p><?php endif;?>
<?php if(has_permission('customers.view',$actor)):?><small>Ship to: <?=e($rr['address'])?>, <?=e($rr['barangay'])?>, <?=e($rr['city'])?> <?=e($rr['zip_code'])?></small><small>Phone: <?=e($rr['phone'])?></small><?php endif;?><details class="refund-order-detail"><summary>Order items / conversation<?=!empty($rr['ticket_ref'])?' · '.e($rr['ticket_ref']):''?></summary><h4>Order items</h4><ul class="order-detail-list"><?php foreach($refundItemsByOrder[(int)$rr['order_id']]??[] as $line):?><li><?=e($line['product_name'])?><?=!empty($line['variant_label'])?' — '.e($line['variant_label']):''?> × <?=(int)$line['quantity']?> · ₱<?=number_format((float)$line['line_total'],2)?></li><?php endforeach;?></ul><?php if(!empty($rr['ticket_id'])):?><h4>Conversation<?php if((int)$rr['customer_replied']):?> · <span class="reply-indicator">Customer Replied</span><?php endif;?></h4><div class="conversation-list"><?php foreach($refundConversationByTicket[(int)$rr['ticket_id']]??[] as $message):?><article class="conversation-message <?=e($message['sender_type'])?>"><div class="message-meta"><strong><?=e($message['author_name'])?></strong><time><?=e($message['created_at'])?></time></div><p><?=nl2br(e($message['message_text']))?></p></article><?php endforeach;?></div><?php else:?><p>This review was created by an order cancellation and has no support conversation attached.</p><?php endif;?></details></td><td><?php if(has_permission('customers.view',$actor)):?><?=e($rr['customer_name'])?><small><?=e($rr['customer_email'])?></small><?php else:?>Customer details restricted<?php endif;?></td><td><strong><?=e(str_replace('_',' ',$rr['review_status']))?></strong><?php if($rr['reviewed_at']):?><small>Reviewed <?=e($rr['reviewed_at'])?><?= $rr['reviewer_name']?' by '.e($rr['reviewer_name']):''?></small><?php endif;?><?php if($rr['decision_message']):?><small><?=e($rr['decision_message'])?></small><?php endif;?><?php if($rr['internal_notes']):?><small>Internal notes: <?=e($rr['internal_notes'])?></small><?php endif;?></td><td><?php if(has_permission('refunds.review',$actor)&&in_array($rr['review_status'],['pending','information_requested'],true)):?><form method="post" class="table-edit-form"><?=csrf_field()?><input type="hidden" name="action" value="refund_review"><input type="hidden" name="refund_id" value="<?=(int)$rr['id']?>"><label>Decision<select name="decision"><option value="approved">Approve request</option><option value="rejected">Reject request</option><option value="information_requested">Request more information</option></select></label><label>Customer-facing message<textarea name="decision_message" rows="2" maxlength="2000" placeholder="Optional; required for more information"></textarea></label><label>Internal review notes<textarea name="internal_notes" rows="2" maxlength="4000" placeholder="Staff-only notes"></textarea></label><button class="secondary-button" type="submit">Save Decision</button></form><?php else:?>No action available<?php endif;?></td></tr><?php endforeach;?></tbody></table></div><?php endif;?></div>
<?php elseif($activeTab==='logistics'):?>
<div class="app-panel"><h2>Warehouse / Logistics</h2><p class="muted-note">Internal BPT shipment references are generated by the website and are different from courier-issued tracking numbers. Customer tracking information becomes available only after Shipped.</p><?php if(!$canLogistics):?><p>You do not have permission to access logistics.</p><?php else:?><div class="table-wrap"><table><thead><tr><th>Order</th><th>Recipient / Destination</th><th>Fulfillment</th><th>Shipment</th><th>Waybill</th></tr></thead><tbody><?php foreach($orders as $o):?><tr><td><strong><?=e($o['order_ref'])?></strong><small><?=e($o['created_at'])?></small></td><td><?php if(has_permission('customers.view',$actor)):?><?=e($o['customer_name'])?><small><?=e($o['phone'])?></small><small><?=e($o['address'])?>, <?=e($o['barangay'])?>, <?=e($o['city'])?> <?=e($o['zip_code'])?></small><?php else:?>Recipient details restricted<?php endif;?></td><td><?=e($o['fulfillment_status'])?></td><td><?php if(isset($shipmentsByOrder[(int)$o['id']])):?><strong><?=e($shipmentsByOrder[(int)$o['id']]['shipment_ref'])?></strong><small><?=e($shipmentsByOrder[(int)$o['id']]['courier_name']??'Courier not set')?></small><small><?=e($shipmentsByOrder[(int)$o['id']]['courier_tracking_number']??'Tracking not set')?></small><small><?=e($shipmentsByOrder[(int)$o['id']]['shipped_at']??'Not shipped')?></small><?php else:?>Not yet dispatched<?php endif;?></td><td><?php if(has_permission('logistics.view',$actor)||has_permission('logistics.ship',$actor)):?><a class="secondary-button" href="waybill.php?order_id=<?=(int)$o['id']?>">Preview / Print</a><?php endif;?><?php if(has_permission('logistics.ship',$actor)&&$o['fulfillment_status']==='Waiting for Courier Pickup'):?><details><summary>Mark Shipped</summary><form method="post" class="table-edit-form" data-fulfillment-form><?=csrf_field()?><input type="hidden" name="action" value="order_status"><input type="hidden" name="order_id" value="<?=(int)$o['id']?>"><input type="hidden" name="status" value="Shipped"><label>Courier name<input name="courier_name" maxlength="120" required></label><label>Courier-issued tracking number<input name="courier_tracking_number" maxlength="160" required></label><button class="primary-button" type="submit">Save Shipment</button></form></details><?php endif;?></td></tr><?php endforeach;?><?php if(!$orders):?><tr><td colspan="5">No logistics records are currently available.</td></tr><?php endif;?></tbody></table></div><?php endif;?></div>
<?php elseif($activeTab==='staff'):?><div class="app-panel"><h2>Create Staff / Admin Account</h2><?php if(has_permission('admins.accounts',$actor)):?><form method="post" class="admin-form-grid"><?=csrf_field()?><input type="hidden" name="action" value="staff_create"><label for="staff-full-name">Full name<input id="staff-full-name" name="full_name" data-person-name required minlength="2" maxlength="160" pattern="\p{L}[\p{L}\p{M}]*(?:(?: +|[\x27’\-])\p{L}[\p{L}\p{M}]*)*" aria-describedby="staff-full-name-error"><small id="staff-full-name-error" class="field-validation" aria-live="polite" hidden></small></label><label>Email<input name="email" type="email" required maxlength="254"></label><label>Temporary password<input name="password" type="password" minlength="12" maxlength="72" required autocomplete="new-password"></label><label>Role<select name="role"><option value="staff">Staff</option><?php if($actor['role']==='admin'):?><option value="admin">Administrator</option><?php endif;?></select></label><label>Department<select name="department"><option>Customer Support</option><option>Inventory / Products</option><option>Orders</option><option>Warehouse / Logistics</option></select></label><label>Job title / level<input name="job_title" maxlength="120" placeholder="e.g., Support Associate"></label><div class="full-span"><strong>Explicit permissions for staff accounts</strong><p class="muted-note">Administrators receive all administrative permissions from their role. Staff receive only the grants selected below.</p><div class="permission-grid"><?php foreach($knownPermissions as $perm=>$label):if(!allowed_to_grant($perm,$actor))continue;?><label class="checkbox-label"><input type="checkbox" name="permissions[]" value="<?=e($perm)?>"><?=e($label)?></label><?php endforeach;?></div></div><button class="primary-button" type="submit">Create Account</button></form><?php else:?><p>You do not have account-creation permission.</p><?php endif;?></div><div class="app-panel"><h2>Staff Accounts</h2><div class="table-wrap"><table><thead><tr><th>Person</th><th>Role / state</th><th>Permissions</th><th>Actions</th></tr></thead><tbody><?php foreach($staff as $st):?><tr><td><strong><?=e($st['full_name'])?></strong><small><?=e($st['email'])?></small></td><td><?=e($st['role'])?><small><?=e($st['department']??'—')?><?=!empty($st['job_title'])?' · '.e($st['job_title']):''?></small><small><?=$st['is_active']?'Active':'Disabled'?></small></td><td><?php if($st['role']==='admin'):?>All administrator permissions (provided by role)<?php else:?><div class="permission-list"><?php foreach($permissionsByUser[$st['id']]??[] as $perm):?><span><?=e($knownPermissions[$perm]??$perm)?></span><?php endforeach;?></div><?php endif;?></td><td><?php if((int)$st['id']!==(int)$actor['id']):?><?php if($st['role']==='staff'&&has_permission('permissions.manage',$actor)):?><details><summary>Permissions</summary><form method="post" class="table-edit-form"><?=csrf_field()?><input type="hidden" name="action" value="staff_permissions"><input type="hidden" name="user_id" value="<?=(int)$st['id']?>"><?php foreach($knownPermissions as $perm=>$label):if(!allowed_to_grant($perm,$actor))continue;?><label class="checkbox-label"><input type="checkbox" name="permissions[]" value="<?=e($perm)?>" <?=in_array($perm,$permissionsByUser[$st['id']]??[],true)?'checked':''?>><?=e($label)?></label><?php endforeach;?><button class="secondary-button" type="submit">Save Permissions</button></form></details><?php endif;?><?php if(has_permission('admins.accounts',$actor)&&($actor['role']==='admin'||$st['role']==='staff')):?><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="staff_toggle"><input type="hidden" name="user_id" value="<?=(int)$st['id']?>"><input type="hidden" name="active" value="<?=$st['is_active']?0:1?>"><button class="secondary-button" type="submit"><?=$st['is_active']?'Disable':'Enable'?></button></form><?php endif;?><?php else:?>—<?php endif;?></td></tr><?php endforeach;?></tbody></table></div></div>
<?php elseif($activeTab==='settings'):?><div class="app-panel"><h2>Confirmed Order Tracking</h2><p>Transit and delivery are recorded by authorized staff from actual shipment updates. In Orders, use Update Fulfillment to record In Transit after Shipped and Delivered after In Transit. A delivery estimate never marks an order delivered.</p><p>Automatic delivery timers are disabled. Existing timer values are retained for historical configuration only and cannot enable automatic transitions.</p><a class="secondary-button" href="admin.php?tab=orders">Open Order Management</a></div>
<?php elseif($activeTab==='recovery'):?><div class="app-panel"><h2>Customer Password Recovery</h2><p>Creates a hashed, single-use reset token with a 30-minute expiry. Staff cannot view an existing password. No email is sent; share the generated link only through a previously verified channel.</p><form method="post" class="app-form"><?=csrf_field()?><input type="hidden" name="action" value="password_reset_start"><label for="email">Customer email</label><input id="email" type="email" name="email" required maxlength="254"><button class="primary-button" type="submit">Generate Reset Link</button></form><?php if($resetLink):?><div class="form-success"><strong>One-time reset URL</strong><p><code><?=e($resetLink)?></code></p><button class="secondary-button" type="button" onclick="navigator.clipboard.writeText(<?=json_encode($resetLink)?>)">Copy reset URL</button></div><?php endif;?></div><?php if(has_permission('customers.view',$actor)):?><div class="app-panel"><h2>Recent Customer Accounts</h2><?php foreach($customers as $c):?><div class="simple-row"><span><?=e($c['full_name'])?> · <?=e($c['email'])?></span><span><?=$c['is_active']?'Active':'Disabled'?></span></div><?php endforeach;?></div><?php endif;?>
<?php elseif($activeTab==='audit'):?><div class="app-panel"><h2>Recent Administrative Activity</h2><p><a class="secondary-button" href="audit-report.php">Filter by date and browse all audit records</a></p><div class="table-wrap"><table><thead><tr><th>When</th><th>Actor</th><th>Event</th><th>Details</th></tr></thead><tbody><?php foreach($audit as $row):?><tr><td><?=e($row['created_at'])?></td><td><?=e($row['actor_name']??'System')?></td><td><?=e($row['event_key'])?></td><td><code><?=e($row['details_json']??'')?></code></td></tr><?php endforeach;?></tbody></table></div></div><?php endif;?></main></div>
<script>
(() => {
  document.querySelectorAll('form[data-fulfillment-form]').forEach(form => {
    const select = form.querySelector('select[name="status"]');
    if (!select) return;
    const inputs = [...form.querySelectorAll('[data-shipment-input]')];
    const update = () => inputs.forEach(input => {
      input.required = select.value === 'Shipped';
      input.closest('label').hidden = select.value !== 'Shipped';
    });
    select.addEventListener('change', update);
    update();
  });
  document.querySelectorAll('[data-product-image-picker]').forEach((picker) => {
    const fileInput = picker.querySelector('[data-product-image-file]');
    const pathInput = picker.closest('form')?.querySelector('[data-product-image-path]');
    const dropzone = picker.querySelector('[data-image-dropzone]');
    const preview = picker.querySelector('.product-image-preview');
    const img = picker.querySelector('[data-product-image-preview]');
    const status = picker.querySelector('[data-product-image-status]');
    const clear = picker.querySelector('[data-image-clear]');
    const error = picker.querySelector('[data-image-upload-error]');
    let objectUrl = null;
    const showError = (message) => { error.textContent = message || ''; error.hidden = !message; };
    const showCurrentPath = () => {
      if (!img || fileInput.files?.length) return;
      if (pathInput?.value.trim()) {
        img.src = pathInput.value.trim(); preview.hidden = false;
        if (status) status.textContent = 'Current image path preview';
      } else preview.hidden = true;
      clear.hidden = true;
    };
    const releaseUrl = () => { if (objectUrl) URL.revokeObjectURL(objectUrl); objectUrl = null; };
    const acceptFile = (file) => {
      showError('');
      if (!file) return showCurrentPath();
      const allowed = ['image/jpeg', 'image/png', 'image/webp'];
      if (!allowed.includes(file.type) || file.size < 1 || file.size > 5 * 1024 * 1024) {
        fileInput.value = ''; releaseUrl(); showError('Choose a JPG, PNG, or WebP image up to 5 MB.'); showCurrentPath(); return;
      }
      const transfer = new DataTransfer(); transfer.items.add(file); fileInput.files = transfer.files;
      releaseUrl(); objectUrl = URL.createObjectURL(file); img.src = objectUrl; preview.hidden = false;
      if (status) status.textContent = `Selected: ${file.name} · ${(file.size / 1024 / 1024).toFixed(2)} MB`;
      clear.hidden = false;
    };
    fileInput?.addEventListener('change', () => acceptFile(fileInput.files?.[0]));
    pathInput?.addEventListener('input', showCurrentPath);
    dropzone?.addEventListener('dragover', (event) => { event.preventDefault(); dropzone.classList.add('is-dragover'); });
    ['dragleave', 'dragend'].forEach(type => dropzone?.addEventListener(type, () => dropzone.classList.remove('is-dragover')));
    dropzone?.addEventListener('drop', (event) => { event.preventDefault(); dropzone.classList.remove('is-dragover'); acceptFile(event.dataTransfer?.files?.[0]); });
    clear?.addEventListener('click', () => { fileInput.value = ''; releaseUrl(); showError(''); showCurrentPath(); });
    picker.closest('form')?.addEventListener('submit', () => releaseUrl());
    window.addEventListener('beforeunload', releaseUrl);
    if (preview && img && !img.getAttribute('src')) preview.hidden = true;
    showCurrentPath();
  });
})();
</script>

<?php if($activeTab==='dashboard'&&$dataError===''&&(has_permission('orders.view',$actor)||has_permission('orders.manage',$actor))):
$dashboardChartData=[
    'sales'=>['labels'=>array_column($salesTrends,'day'),'values'=>array_map(fn($row)=>(float)$row['recognized_revenue'],$salesTrends),'orders'=>array_map(fn($row)=>(int)$row['orders_count'],$salesTrends)],
    'categories'=>['labels'=>array_column($categoryPerformance,'category_name'),'values'=>array_map(fn($row)=>(float)$row['gross_value'],$categoryPerformance),'units'=>array_map(fn($row)=>(int)$row['units_sold'],$categoryPerformance)]
];
?>
<script type="application/json" id="dashboard-chart-data"><?=json_encode($dashboardChartData,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR)?></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.5.1/dist/chart.umd.min.js" crossorigin="anonymous" defer></script>
<script src="admin-dashboard.js?v=<?= (int)filemtime(__DIR__ . '/admin-dashboard.js') ?>" defer></script>
<?php endif;?>
<?php require_once __DIR__ . '/includes/site-ui.php'; render_site_ui(); ?><script src="admin-workspace.js?v=<?= (int)filemtime(__DIR__ . '/admin-workspace.js') ?>" defer></script></body></html>
