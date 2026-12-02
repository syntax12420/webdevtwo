<?php
declare(strict_types=1);

/** Copy this file to includes/name-validation.php. No database connection is needed. */
function wbdv_text_field(array $input, string $key): string
{
    $value = $input[$key] ?? '';
    if (!is_string($value)) {
        throw new RuntimeException('The ' . $key . ' field must be text.');
    }
    return trim($value);
}

/**
 * Strict interpretation of "no symbols": Unicode letters/combining marks and
 * spaces between words. Digits, punctuation, embedded tabs/newlines are rejected.
 * This rejects legitimate apostrophes/hyphens; change the policy if appropriate.
 */
function wbdv_name_is_valid(string $name, int $maximum = 80, int $minimum = 1): bool
{
    $name = trim($name);
    $length = preg_match_all('/./us', $name);
    return $length !== false
        && $length >= $minimum
        && $length <= $maximum
        && preg_match('/\A\p{L}[\p{L}\p{M}]*(?: +\p{L}[\p{L}\p{M}]*)*\z/u', $name) === 1;
}

/** Count Unicode code points without requiring the mbstring extension. */
function wbdv_text_length(string $value): int
{
    $length = preg_match_all('/./us', $value);
    if ($length === false) {
        throw new RuntimeException('Text must contain valid UTF-8 characters.');
    }
    return $length;
}
