<?php

declare(strict_types=1);

namespace Omegaalfa\HttpClient\Loop;

use Io\Poll\Event;
use Io\Poll\Watcher;

/**
 * Per-stream state of PollDriver. Typed properties instead of a nested
 * array shape: no copy-on-write when a generation changes, and the shape is
 * checked by the engine instead of a docblock.
 *
 * @internal
 */
final class PollWatch
{
    /**
     * @param resource $stream
     */
    public function __construct(
        public readonly Watcher $watcher,
        public readonly mixed $stream,
        public ?int $read = null,
        public ?int $write = null,
    ) {}

    public function generation(Event $event): ?int
    {
        return $event === Event::Read ? $this->read : $this->write;
    }

    public function setGeneration(Event $event, ?int $generation): void
    {
        if ($event === Event::Read) {
            $this->read = $generation;
        } else {
            $this->write = $generation;
        }
    }

    public function isIdle(): bool
    {
        return $this->read === null && $this->write === null;
    }

    /** @return list<Event> */
    public function events(): array
    {
        return match (true) {
            $this->read !== null && $this->write !== null => [Event::Read, Event::Write],
            $this->read !== null => [Event::Read],
            $this->write !== null => [Event::Write],
            default => [],
        };
    }
}