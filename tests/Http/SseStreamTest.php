<?php

declare(strict_types=1);

namespace Tests\Omegaalfa\HttpClient\Http;

use Omegaalfa\HttpClient\Http\SseEvent;
use Omegaalfa\HttpClient\Http\SseStream;
use Omegaalfa\HttpClient\Http\Testing\MockTransport;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SseStreamTest extends TestCase
{
    public function testRequireDoneNeedsACompletionDetector(): void
    {
        $this->expectException(RuntimeException::class);
        new SseStream(MockTransport::stream('data: event\n\n'), requireDone: true);
    }

    public function testCompletionDetectorMarksEventAndIteratorClosesStream(): void
    {
        $stream = MockTransport::stream("data: first\n\ndata: [DONE]\n\n");
        $sse = new SseStream(
            $stream,
            requireDone: true,
            completionDetector: static fn (SseEvent $event): bool => $event->data() === '[DONE]'
        );

        $events = iterator_to_array($sse);
        self::assertCount(2, $events);
        self::assertFalse($events[0]->done());
        self::assertTrue($events[1]->done());
        self::assertSame($stream, $sse->stream());
        $sse->close();
        $sse->close();
    }

    public function testRequiredCompletionFailsWhenStreamEndsFirst(): void
    {
        $sse = new SseStream(
            MockTransport::stream("data: first\n\n"),
            requireDone: true,
            completionDetector: static fn (SseEvent $event): bool => false
        );

        self::assertSame('first', $sse->nextEvent()?->data());
        $this->expectExceptionMessage('SSE stream ended before a completion event');
        $sse->nextEvent();
    }
}
