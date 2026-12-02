<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/includes/password-policy.php';
$checks = 0;
function password_check(bool $passes, string $label): void {
    global $checks;
    if (!$passes) throw new RuntimeException('FAIL: ' . $label);
    ++$checks;
}
password_check(password_policy_error(str_repeat('a', 11)) !== null, '11 ASCII characters rejected');
password_check(password_policy_error(str_repeat('a', 12)) === null, '12 ASCII characters accepted');
password_check(password_policy_error(str_repeat("\u{00F1}", 11)) !== null, '11 Unicode characters rejected despite 22 bytes');
password_check(password_policy_error(str_repeat("\u{00F1}", 12)) === null, '12 Unicode characters accepted');
password_check(password_policy_error(str_repeat("\u{1F642}", 11)) !== null, '11 supplementary characters rejected');
password_check(password_policy_error(str_repeat("\u{1F642}", 12)) === null, '12 supplementary characters accepted');
password_check(password_policy_error(str_repeat('a', 72)) === null, '72-byte boundary accepted');
password_check(password_policy_error(str_repeat('a', 73)) !== null, '73 bytes rejected before bcrypt truncation');
password_check(password_policy_error(str_repeat("\u{00F1}", 36)) === null, 'Unicode exactly 72 bytes accepted');
password_check(password_policy_error(str_repeat("\u{00F1}", 37)) !== null, 'Unicode over 72 bytes rejected');
foreach ([[], ['password'], null, 123456789012, true, "long-password\0secret", "long-password\xFF"] as $invalid) {
    password_check(password_policy_error($invalid) !== null, 'Structured or invalid input rejected');
}
password_check(password_policy_error('  Valid password!  ') === null, 'Spaces and punctuation remain password content');
echo $checks, " password policy checks passed; no database access.\n";
