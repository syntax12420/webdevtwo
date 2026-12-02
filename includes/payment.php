<?php
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/paymongo.php';
$paymentMethods = ['gcash'=>'GCash receipt review','cod'=>'Cash on Delivery'];
if (card_payments_enabled()) $paymentMethods['card'] = 'Credit / Debit Card (PayMongo)';
