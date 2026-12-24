<?php

namespace KobaltDigital\Waakr\Scheduling;

/**
 * What is remembered of the last run of a task: the run itself when it left
 * out its `start` and has not finished, and whether it was a short success.
 */
readonly class LastRun
{
    public function __construct(
        public ?TaskRun $unreported,
        public bool $wasShort,
    ) {}
}
