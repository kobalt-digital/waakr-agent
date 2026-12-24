<?php

namespace KobaltDigital\Waakr;

/**
 * The account of the operating system the app runs as. The machine agent
 * sees which accounts keep a machine busy, and with this Waakr knows which
 * of them is this app.
 */
class Account
{
    public const MAX_LENGTH = 64;

    /** Null without ext-posix (Windows), or when the user id has no name, as in some containers. */
    public function name(): ?string
    {
        if (! function_exists('posix_geteuid') || ! function_exists('posix_getpwuid')) {
            return null;
        }

        $account = @posix_getpwuid(posix_geteuid());

        if ($account === false || $account['name'] === '' || mb_strlen($account['name']) > self::MAX_LENGTH) {
            return null;
        }

        return $account['name'];
    }
}
