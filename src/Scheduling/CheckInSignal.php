<?php

namespace KobaltDigital\Waakr\Scheduling;

enum CheckInSignal: string
{
    case START = 'start';
    case SUCCESS = 'success';
    case FAIL = 'fail';
    case SKIPPED = 'skipped';
}
