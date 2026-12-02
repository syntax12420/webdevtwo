<?php
declare(strict_types=1);
require_once __DIR__ . '/checkout-validation.php';
require_once __DIR__ . '/shipping.php';
require_once __DIR__ . '/barangay.php';

function isValidPhilippineMobile(string $phone): bool
{
    return (bool)preg_match('/\A09[0-9]{9}\z/', $phone);
}

function normalizePhilippineMobile(string $phone): string
{
    $phone = trim($phone);
    if (preg_match('/^\+639(\d{9})$/', $phone, $m)) {
        return '09' . $m[1];
    }
    return $phone;
}

function isValidPhilippineZip(string $zip): bool
{
    return checkout_zip_is_valid(trim($zip));
}

/** Legacy JSON validator: preserve camel-case input and field-error IDs. */
function legacy_checkout_fields(array $data): array
{
    [$fields, $sharedErrors] = checkout_customer_fields([
        'first_name' => $data['firstName'] ?? '',
        'last_name' => $data['lastName'] ?? '',
        'email' => $data['email'] ?? '',
        'phone' => $data['phone'] ?? '',
        'address' => $data['address'] ?? '',
        'barangay' => $data['barangay'] ?? '',
        'city' => $data['city'] ?? '',
        'zip' => $data['zip'] ?? '',
        'payment_method' => $data['payment'] ?? '',
    ]);
    $errors = [];
    foreach ($sharedErrors as $field => $message) {
        $errors[match ($field) {
            'first_name' => 'first-name', 'last_name' => 'last-name',
            'payment_method' => 'payment', default => $field,
        }] = $message;
    }
    global $metroManilaShippingRates;
    if (!array_key_exists($fields['city'], $metroManilaShippingRates)) {
        $errors['city'] = 'Please select your Metro Manila city.';
    } elseif (!is_supported_barangay($fields['city'], $fields['barangay'], ($data['barangay_custom'] ?? false) === true)) {
        $errors['barangay'] = 'Select a listed Barangay or enter a name using letters, numbers, spaces, commas, periods, hyphens and slashes.';
    }
    // This compatibility endpoint does not initiate hosted card checkout.
    if (!in_array($fields['payment_method'], ['gcash', 'cod'], true)) $errors['payment'] = 'Please select GCash or Cash on Delivery.';
    if (($data['termsAccepted'] ?? false) !== true) $errors['terms'] = 'Please agree to the Terms and Conditions.';
    return [$fields, $errors];
}
