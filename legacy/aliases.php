<?php

// Published signal lists and custom collectors can still refer to the
// original classes and interfaces. Load only the names an app actually uses.
spl_autoload_register(static function (string $class): void {
    $prefix = 'KobaltDigital\\PingPong\\';

    if (! str_starts_with($class, $prefix)) {
        return;
    }

    $target = 'KobaltDigital\\Waakr\\'.substr($class, strlen($prefix));

    if (class_exists($target) || interface_exists($target) || trait_exists($target)) {
        class_alias($target, $class);
    }
});
