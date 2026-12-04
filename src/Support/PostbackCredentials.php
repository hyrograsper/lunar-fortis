<?php

namespace Hyrograsper\LunarFortis\Support;

final class PostbackCredentials
{
    public static function username(): ?string
    {
        return self::configured('services.fortis.postbackUsername');
    }

    public static function password(): ?string
    {
        return self::configured('services.fortis.postbackPassword');
    }

    public static function present(): bool
    {
        if (self::username() === null) {
            return false;
        }

        return self::password() !== null;
    }

    private static function configured(string $key): ?string
    {
        $value = config($key);

        if (! is_string($value)) {
            return null;
        }

        if ($value === '') {
            return null;
        }

        return $value;
    }
}
