<?php

namespace KobaltDigital\Waakr\Scheduling;

use Illuminate\Support\Str;

/**
 * One run of a scheduled task as its Check-ins name it. `startedAt` is null
 * for a run this process did not see begin.
 */
readonly class TaskRun
{
    public function __construct(
        public string $id,
        public ?string $startedAt = null,
    ) {}

    public static function new(?string $startedAt = null): self
    {
        return new self(Str::uuid()->toString(), $startedAt);
    }

    /**
     * An older Agent kept only the run id of a background task, so a run it
     * started still finishes under that id after an update.
     */
    public static function fromStored(mixed $stored): ?self
    {
        if (is_string($stored)) {
            return new self($stored);
        }

        if (! is_array($stored) || ! is_string($stored['id'] ?? null) || ! is_string($stored['started_at'] ?? null)) {
            return null;
        }

        return new self($stored['id'], $stored['started_at']);
    }

    /**
     * @return array{id: string, started_at: ?string}
     */
    public function toArray(): array
    {
        return ['id' => $this->id, 'started_at' => $this->startedAt];
    }
}
