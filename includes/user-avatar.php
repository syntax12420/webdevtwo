<?php
declare(strict_types=1);

/**
 * Navbar artwork only; this does not assign or persist a user's gender.
 * Current accounts have no gender column, so known first names select artwork.
 * Override/extend the exact first-name choices with navbar_avatar_name_map in
 * config.local.php (for example ['alex' => 'female']). Unknown names use the
 * configurable navbar_avatar_default ('male' by default), not a gender guess.
 */
function navbar_avatar_src(array $user, ?array $config = null): string
{
    $config ??= app_config();
    $choices = ['male' => 'male', 'm' => 'male', 'female' => 'female', 'f' => 'female'];
    $gender = is_string($user['gender'] ?? null) ? strtolower(trim($user['gender'])) : '';
    $selection = $choices[$gender] ?? null;

    if ($selection === null) {
        $names = [
            'elton' => 'male',
            'anna' => 'female', 'anne' => 'female', 'jane' => 'female',
            'maria' => 'female', 'mary' => 'female', 'sarah' => 'female',
            'sophia' => 'female',
        ];
        if (is_array($config['navbar_avatar_name_map'] ?? null)) {
            foreach ($config['navbar_avatar_name_map'] as $name => $choice) {
                if (!is_string($choice)) continue;
                $normalized = $choices[strtolower(trim($choice))] ?? null;
                if ($normalized !== null) $names[strtolower(trim((string)$name))] = $normalized;
            }
        }
        $fullName = is_string($user['full_name'] ?? null) ? trim($user['full_name']) : '';
        $parts = preg_split('/\s+/u', $fullName) ?: [];
        $firstName = strtolower($parts[0] ?? '');
        $fallback = is_string($config['navbar_avatar_default'] ?? null)
            ? strtolower(trim($config['navbar_avatar_default'])) : 'male';
        $selection = $names[$firstName] ?? $choices[$fallback] ?? 'male';
    }

    // Only fixed local paths are emitted, never an account-supplied URL/path.
    $path = 'assets/images/' . $selection . '-avatar.png';
    $file = dirname(__DIR__) . '/' . $path;
    return $path . (is_file($file) ? '?v=' . (int)filemtime($file) : '');
}
