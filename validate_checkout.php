<?php

declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/includes/validation.php';

$data = json_decode(file_get_contents('php://input'), true);
if (!is_array($data)) {
    http_response_code(400);
    echo json_encode(['valid'=>false,'message'=>'Invalid request.']);
    exit;
}

[$fields, $errors] = legacy_checkout_fields($data);
if ($errors) {
    http_response_code(422);
    echo json_encode(['valid'=>false,'errors'=>$errors], JSON_UNESCAPED_UNICODE);
    exit;
}
echo json_encode(['valid'=>true,'phone'=>$fields['phone'],'shippingFee'=>getShippingRate($fields['city'])]);
