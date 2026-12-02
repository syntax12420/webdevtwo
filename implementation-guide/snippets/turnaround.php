<?php
declare(strict_types=1);

/** Copy to includes/turnaround.php. Monday-Friday; public holidays are not checked. */
function wbdv_add_business_days(DateTimeImmutable $start, int $days): DateTimeImmutable
{
    if ($days < 0) {
        throw new InvalidArgumentException('Business days cannot be negative.');
    }
    $result = $start->setTimezone(new DateTimeZone('Asia/Manila'));
    while ($days > 0) {
        $result = $result->modify('+1 day');
        if ((int)$result->format('N') <= 5) --$days;
    }
    return $result;
}

/**
 * ASSUMPTION: estimated delivery is 3-5 business days from the supplied anchor.
 * Pass order placement for COD, payment confirmation for prepaid orders, or an
 * actual dispatch timestamp if your policy measures delivery from dispatch.
 * Raw MySQL DATETIME strings are interpreted as Manila time. If your database
 * stores UTC, pass a DateTimeImmutable constructed with a UTC timezone instead.
 *
 * @return array{base: DateTimeImmutable, earliest: DateTimeImmutable,
 *               latest: DateTimeImmutable, minimum_days: int, maximum_days: int}
 */
function wbdv_delivery_estimate(
    string|DateTimeImmutable $base,
    int $minimumDays = 3,
    int $maximumDays = 5
): array {
    if ($minimumDays < 0 || $maximumDays < $minimumDays) {
        throw new InvalidArgumentException('Use a nonnegative, ordered delivery range.');
    }
    $zone = new DateTimeZone('Asia/Manila');
    $anchor = $base instanceof DateTimeImmutable
        ? $base->setTimezone($zone)
        : new DateTimeImmutable($base, $zone);

    return [
        'base' => $anchor,
        'earliest' => wbdv_add_business_days($anchor, $minimumDays),
        'latest' => wbdv_add_business_days($anchor, $maximumDays),
        'minimum_days' => $minimumDays,
        'maximum_days' => $maximumDays,
    ];
}
