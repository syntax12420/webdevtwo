<?php
declare(strict_types=1);

// Run with PHP CLI. Extracts real presentation code without sessions or DB access.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

function phase2_extract_function(string $source, string $name): string {
    $tokens = token_get_all($source);
    $count = count($tokens);
    for ($index = 0; $index < $count; ++$index) {
        $token = $tokens[$index];
        if (!is_array($token) || $token[0] !== T_FUNCTION) continue;
        $next = $index + 1;
        while ($next < $count && is_array($tokens[$next]) && $tokens[$next][0] === T_WHITESPACE) ++$next;
        if (!isset($tokens[$next]) || !is_array($tokens[$next])
            || $tokens[$next][0] !== T_STRING || $tokens[$next][1] !== $name) continue;
        $function = '';
        $depth = 0;
        $opened = false;
        for ($cursor = $index; $cursor < $count; ++$cursor) {
            $part = $tokens[$cursor];
            $function .= is_array($part) ? $part[1] : $part;
            if ($part === '{') { ++$depth; $opened = true; }
            if ($part === '}' && --$depth === 0 && $opened) return $function;
        }
    }
    throw new RuntimeException('Could not extract actual function ' . $name);
}

function phase2_render_total(string $template, string|int|float $value): string {
    $o = ['total' => $value];
    ob_start();
    try {
        eval('?>' . $template);
        return (string)ob_get_clean();
    } catch (Throwable $exception) {
        ob_end_clean();
        throw $exception;
    }
}

function phase2_equal(string $actual, string $expected, string $label): void {
    if ($actual !== $expected) {
        throw new RuntimeException($label . ': expected ' . $expected . ', received ' . $actual);
    }
}

$root = dirname(__DIR__);
$receipt = file_get_contents($root . '/receipt.php');
$admin = file_get_contents($root . '/admin.php');
if ($receipt === false || $admin === false) throw new RuntimeException('Could not read runtime presentation files.');
eval(phase2_extract_function($receipt, 'receipt_money'));

// Locate the real Orders table, then render its second (Total) cell's contents.
if (!preg_match('~<table\b[^>]*class="order-management-table"[^>]*>.*?<tbody>(.*?)</tbody>~s', $admin, $table)
    || !preg_match('~<tr>(.*?)</tr>~s', $table[1], $row)
    || preg_match_all('~<td\b[^>]*>(.*?)</td>~s', $row[1], $cells) < 2) {
    throw new RuntimeException('Could not extract the actual Orders table Total cell.');
}
$totalTemplate = $cells[1][1];
$examples = [
    [0, '₱0.00'],
    [70, '₱70.00'],
    [2400, '₱2,400.00'],
    [2470, '₱2,470.00'],
    [2470.5, '₱2,470.50'],
    [1234567.89, '₱1,234,567.89'],
];
$checks = 0;
foreach ($examples as [$value, $expected]) {
    phase2_equal(receipt_money($value), $expected, 'Actual receipt formatter: ' . $value);
    ++$checks;
    phase2_equal(phase2_render_total($totalTemplate, $value), $expected, 'Actual admin Orders Total: ' . $value);
    ++$checks;
}
echo $checks, " actual PHP formatter checks passed; no sessions, database access, or application mutations.\n";
