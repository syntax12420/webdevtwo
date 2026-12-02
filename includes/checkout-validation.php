<?php
declare(strict_types=1);

function checkout_text_length(string $text): int
{
    $length = preg_match_all('/./us', $text);
    return $length === false ? PHP_INT_MAX : $length;
}

/** Shared person-name policy for checkout, registration, support and staff forms. */
function person_name_is_valid(string $name, int $maximum = 160): bool
{
    return checkout_text_length($name) <= $maximum
        && preg_match('/\A\p{L}[\p{L}\p{M}]*(?:(?: +|[\x27’\-])\p{L}[\p{L}\p{M}]*)*\z/u', $name) === 1;
}

function checkout_name_is_valid(string $name, int $maximum = 80): bool
{
    return person_name_is_valid($name, $maximum);
}

function checkout_address_is_valid(string $address): bool
{
    return checkout_text_length($address) <= 1000
        && preg_match('/\A[\p{L}\p{M}\p{N} ,.\-\/]+\z/u', $address) === 1
        && preg_match('/[\p{L}\p{N}]/u', $address) === 1;
}

function checkout_zip_is_valid(string $zip): bool
{
    return preg_match('/\A[0-9]{4}\z/', $zip) === 1;
}

/** @return array{0: array<string,string>, 1: array<string,string>} */
function checkout_customer_fields(array $data): array
{
    $fields = [];
    $errors = [];
    foreach (['first_name','last_name','email','phone','address','barangay','city','zip','payment_method'] as $key) {
        $value = $data[$key] ?? '';
        if (!is_string($value)) {
            $fields[$key] = '';
            $errors[$key] = 'Enter a valid text value for ' . str_replace('_', ' ', $key) . '.';
        } else {
            $fields[$key] = trim($value);
        }
    }
    if (!checkout_name_is_valid($fields['first_name'])) $errors['first_name'] = 'First name must contain letters, spaces, apostrophes and hyphens (maximum 80 characters).';
    if (!checkout_name_is_valid($fields['last_name'])) $errors['last_name'] = 'Last name must contain letters, spaces, apostrophes and hyphens (maximum 80 characters).';
    if (checkout_text_length($fields['first_name'] . ' ' . $fields['last_name']) > 160) $errors['last_name'] = 'Your combined first and last name must be 160 characters or fewer.';
    if (strlen($fields['email']) > 254 || !filter_var($fields['email'], FILTER_VALIDATE_EMAIL)) $errors['email'] = 'Enter a valid email address.';
    if (preg_match('/\A09[0-9]{9}\z/', $fields['phone']) !== 1) $errors['phone'] = 'Enter an 11-digit Philippine mobile number starting with 09.';
    if (!checkout_address_is_valid($fields['address'])) $errors['address'] = 'Address may contain letters, numbers, spaces, commas, periods, hyphens and slashes only (maximum 1,000 characters).';
    if ($fields['barangay'] === '' || checkout_text_length($fields['barangay']) > 120) $errors['barangay'] = 'Select a barangay.';
    if (!checkout_zip_is_valid($fields['zip'])) $errors['zip'] = 'ZIP code must contain exactly four digits (0-9).';
    return [$fields, $errors];
}
