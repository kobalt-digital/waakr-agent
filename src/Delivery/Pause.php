<?php

namespace KobaltDigital\Waakr\Delivery;

use Illuminate\Support\Facades\Log;

/**
 * Lets one process stop trying Check-ins for a while once Waakr left two
 * requests in a row unanswered. The scheduler waits for every Check-in, so
 * an outage of Waakr would otherwise hold up each task of the app by up to
 * ten seconds.
 *
 * Kept in memory only: another process learns it from its own requests.
 */
class Pause
{
    public const AFTER_FAILURES = 2;

    public const SECONDS = 60;

    private int $unanswered = 0;

    private ?float $startedAt = null;

    public function isActive(): bool
    {
        return $this->startedAt !== null && $this->seconds() - $this->startedAt < self::SECONDS;
    }

    /**
     * Any answer ends the pause, also a refusal: Waakr is there.
     */
    public function recordAnswer(): void
    {
        $this->unanswered = 0;
        $this->startedAt = null;
    }

    /**
     * Once the pause is over, one more unanswered request starts the next.
     */
    public function recordFailure(FailureKind $kind): void
    {
        if (! $kind->isUnanswered()) {
            return;
        }

        $this->unanswered++;

        if ($this->unanswered < self::AFTER_FAILURES || $this->isActive()) {
            return;
        }

        $this->startedAt = $this->seconds();

        Log::info('Waakr does not answer. Waakr Agent keeps the Check-ins of this process to send later.', [
            'seconds' => self::SECONDS,
        ]);
    }

    /**
     * Not the wall clock: setting that back would make a pause longer.
     */
    protected function seconds(): float
    {
        return hrtime(true) / 1_000_000_000;
    }
}
