<?php
declare(strict_types=1);
require_once __DIR__ . '/checkout-validation.php';

/** Reads only the static JSON shipped with the application. */
function bundled_barangay_data(): array {
    static $loaded = null;
    if ($loaded !== null) return $loaded;
    $path = dirname(__DIR__) . '/data/metro-manila-barangays.json';
    if (!is_file($path)) return $loaded = ['metadata'=>['static_data'=>false],'cities'=>[]];
    $decoded = json_decode((string)file_get_contents($path), true);
    if (!is_array($decoded) || !isset($decoded['cities']) || !is_array($decoded['cities'])) return $loaded = ['metadata'=>['static_data'=>false],'cities'=>[]];
    $loaded = $decoded;
    return $loaded;
}

function supported_barangays_for_city(string $city): array {
    $data = bundled_barangay_data();
    $list = $data['cities'][$city] ?? [];
    if (!is_array($list)) return [];
    $clean = [];
    foreach ($list as $name) {
        if (is_string($name) && trim($name) !== '' && strlen($name) <= 120) $clean[trim($name)] = trim($name);
    }
    return array_values($clean);
}

function is_supported_barangay(string $city, string $barangay, bool $allowManual = false): bool {
    global $metroManilaShippingRates;
    $city = trim($city);
    $barangay = trim($barangay);
    if ($city === '' || $barangay === '' || checkout_text_length($barangay) > 120) return false;
    if (isset($metroManilaShippingRates) && !array_key_exists($city, $metroManilaShippingRates)) return false;
    if ($allowManual) return checkout_address_is_valid($barangay);
    return in_array($barangay, supported_barangays_for_city($city), true);
}
