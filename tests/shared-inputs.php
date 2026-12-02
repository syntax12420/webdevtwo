<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/includes/checkout-validation.php';
require_once dirname(__DIR__) . '/includes/shipping.php';
require_once dirname(__DIR__) . '/includes/barangay.php';
require_once dirname(__DIR__) . '/includes/turnaround.php';
require_once dirname(__DIR__) . '/includes/validation.php';
$checks = 0;
function shared_input_check(bool $passed, string $description): void {
    global $checks;
    if (!$passed) throw new RuntimeException('FAIL: ' . $description);
    ++$checks;
}
foreach (['Juan',  'Maria Clara', "O'Connor", 'Anne-Marie', "D\u{2019}Arcy", "Pe\u{00F1}a", "Jose\u{0301}"] as $name) shared_input_check(person_name_is_valid($name), 'Shared Unicode name accepted');
foreach (['Juan@123', '<script>', 'Juan!', '123', "O''Connor", '-Anne', 'Anne-', 'Anne--Marie', '' ] as $name) shared_input_check(!person_name_is_valid($name), 'Shared name restriction enforced');
shared_input_check(person_name_is_valid(str_repeat('A', 160)) && !person_name_is_valid(str_repeat('A', 161)), 'Shared maximum 160');
shared_input_check(checkout_name_is_valid(str_repeat('A', 80)) && !checkout_name_is_valid(str_repeat('A', 81)), 'Checkout maximum remains 80');
foreach (['Marulas', 'Barangay 2-A/3.', "Pe\u{00F1}a, North"] as $name) shared_input_check(is_supported_barangay('Valenzuela', $name, true), 'Manual barangay allowed text');
foreach (['Marulas@%', 'A&B', '<script>', '... / -'] as $name) shared_input_check(!is_supported_barangay('Valenzuela', $name, true), 'Manual barangay disallowed text');
foreach (array_keys($metroManilaShippingRates) as $city) {
    foreach (supported_barangays_for_city($city) as $listed) shared_input_check(is_supported_barangay($city, $listed, false), 'Bundled barangay remains accepted');
}
shared_input_check(str_contains(order_turnaround_text(['payment_method'=>'gcash']), 'after payment approval'), 'GCash anchor');
shared_input_check(str_contains(order_turnaround_text(['payment_method'=>'card']), 'after payment approval'), 'Card anchor');
shared_input_check(str_contains(order_turnaround_text(['payment_method'=>'cod']), 'after order placement'), 'COD anchor');
$generic = order_turnaround_text();
shared_input_check(str_contains($generic, 'for COD') && str_contains($generic, 'for prepaid orders'), 'Generic policy distinguishes payment anchors');
$legacy = ['firstName'=>'Juan','lastName'=>'Cruz','email'=>'juan+shop@example.test','phone'=>'09123456789','address'=>'12 Main St., Unit 2-A/3','barangay'=>'Marulas','barangay_custom'=>true,'city'=>'Valenzuela','zip'=>'0123','payment'=>'cod','termsAccepted'=>true];
[, $legacyErrors] = legacy_checkout_fields($legacy);
shared_input_check(!$legacyErrors, 'Legacy endpoint accepts valid compatible payload');
$legacy['firstName'] = ['tampered'];
$legacy['lastName'] = 'Cruz@';
$legacy['address'] = '12 Main & Second';
$legacy['phone'] = '+639123456789';
$legacy['barangay'] = 'Marulas@%';
$legacy['zip'] = '12a4';
[, $legacyErrors] = legacy_checkout_fields($legacy);
foreach (['first-name','last-name','address','phone','barangay','zip'] as $field) shared_input_check(isset($legacyErrors[$field]), 'Legacy endpoint rejects invalid ' . $field);
echo $checks, " shared input, bundled barangay and turnaround checks passed; no database access or mutations.\n";
