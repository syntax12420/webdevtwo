<?php
declare(strict_types=1);

// VERSION 1.3: Configurable MVP sample shipping rates (PHP).
// These are illustrative fixed city rates referenced from Valenzuela City,
// not live courier prices and not calculated using a map/GPS API.
$metroManilaShippingRates = [
    'Valenzuela' => 50,
    'Malabon' => 55,
    'Caloocan' => 60,
    'Navotas' => 65,
    'Quezon City' => 70,
    'Manila' => 75,
    'San Juan' => 80,
    'Mandaluyong' => 85,
    'Marikina' => 90,
    'Pasig' => 95,
    'Makati' => 100,
    'Taguig' => 105,
    'Pasay' => 105,
    'Parañaque' => 110,
    'Las Piñas' => 115,
    'Muntinlupa' => 120,
    'Pateros' => 100,
];

function getShippingRate(string $city): float
{
    global $metroManilaShippingRates;
    return isset($metroManilaShippingRates[$city]) ? (float)$metroManilaShippingRates[$city] : 0.0;
}
?>
