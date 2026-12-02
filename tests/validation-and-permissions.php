<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('session.save_path', sys_get_temp_dir());
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/checkout-validation.php';
require_once dirname(__DIR__) . '/includes/turnaround.php';
$checks = 0;
function verify(bool $result, string $label): void {
    global $checks;
    if (!$result) throw new RuntimeException('FAIL: ' . $label);
    ++$checks;
}
foreach (['&','%','$','#','@','!','^','*'] as $symbol) {
    verify(!checkout_name_is_valid('Juan' . $symbol), 'Forbidden name symbol');
    verify(!checkout_address_is_valid('123 Test ' . $symbol), 'Forbidden address symbol');
    verify(!checkout_zip_is_valid('100' . $symbol), 'Forbidden ZIP symbol');
}
foreach (['Juan', 'Maria Clara', "Pe\u{00F1}a", "Jose\u{0301}"] as $name) {
    verify(checkout_name_is_valid($name), 'Unicode name');
}
verify(checkout_address_is_valid('123 Test St., Unit 2-A/3'), 'Allowed address punctuation');
verify(!checkout_address_is_valid('...'), 'Address needs actual text/numbers');
verify(!checkout_address_is_valid("123 Test\nStreet"), 'No embedded address control characters');
verify(checkout_zip_is_valid('1000'), 'Four-digit ZIP');
verify(!checkout_zip_is_valid('10000') && !checkout_zip_is_valid('1e03'), 'No extra ZIP digits/scientific values');
[, $errors] = checkout_customer_fields(['first_name'=>[]]);
verify(isset($errors['first_name']), 'Structured input rejected');
verify(str_contains(order_turnaround_text(['payment_method'=>'cod']), 'order placement'), 'COD anchor');
verify(str_contains(order_turnaround_text(['payment_method'=>'card']), 'payment approval'), 'Online anchor');
foreach (admin_business_permissions() as $permission) {
    verify(has_permission($permission, ['id'=>1,'role'=>'admin','is_active'=>1]), 'Admin permission');
}
foreach (['customer','superadmin','unknown'] as $role) {
    verify(!has_permission('audit.view', ['id'=>1,'role'=>$role,'is_active'=>1]), 'Rejected role');
}
verify(!has_permission('audit.view', ['id'=>1,'role'=>'admin','is_active'=>0]), 'Inactive admin denied');
session_destroy();
echo $checks, " validation, policy and permission checks passed.\n";
