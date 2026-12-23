<?php

use KobaltDigital\Waakr\Account;

it('names the account of its own process', function () {
    expect((new Account)->name())->toBe(posix_getpwuid(posix_geteuid())['name']);
})->skip(! function_exists('posix_getpwuid'), 'Needs ext-posix.');

it('names nothing where the platform has no accounts to ask', function () {
    expect((new Account)->name())->toBeNull();
})->skip(function_exists('posix_getpwuid'), 'Only without ext-posix.');
