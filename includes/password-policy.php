<?php
declare(strict_types=1);

/** New passwords only: existing passwords remain valid when signing in. */
function password_policy_error(mixed $password): ?string
{
    if (!is_string($password) || str_contains($password, "\0")
        || preg_match('//u', $password) !== 1) {
        return 'Enter a valid password.';
    }
    $characters = preg_match_all('/./us', $password);
    if ($characters === false || $characters < 12) {
        return 'Use at least 12 characters for your password.';
    }
    // PASSWORD_DEFAULT currently uses bcrypt, which accepts only 72 bytes.
    if (strlen($password) > 72) {
        return 'Password is too long. Try a shorter password.';
    }
    return null;
}
