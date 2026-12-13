<?php

declare(strict_types=1);

namespace App;

final class Config
{
    /**
     * Overlays config/local.php on config/default.php. Named settings are
     * merged key by key. A list (such as admin.emails) is replaced as a whole:
     * merging it by position would keep entries the local file left out.
     */
    public static function merge(array $default, array $local): array
    {
        foreach ($local as $key => $value) {
            $base = $default[$key] ?? null;
            $default[$key] = is_array($value) && is_array($base) && !array_is_list($base)
                ? self::merge($base, $value)
                : $value;
        }
        return $default;
    }
}
