<?php

namespace KobaltDigital\Waakr;

/**
 * Lets a test act as another server: `Server::name()` calls this one, since it
 * lives in the same namespace. Null is the real hostname again.
 */
function gethostname(): string|false
{
    return $GLOBALS['fakeHostname'] ?? \gethostname();
}
