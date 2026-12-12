<?php

declare(strict_types=1);

namespace Tests\Omegaalfa\HttpClient\Http;

use Omegaalfa\HttpClient\Http\SseEvent;
use Omegaalfa\HttpClient\Http\SseParser;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SseParserTest extends TestCase
{
    public function testPushParsesSplitEventsAndMultilineData(): void
    {
        $parser = new SseParser();

        $this->assertSame([], $parser->push(": comment\ndata: first line\n"));
        $events = $parser->push("data: second line\n\n");

        self::assertCount(1, $events);
        self::assertSame("first line\nsecond line", $events[0]->data());
        self::assertFalse($events[0]->done());
    }

    public function testPushAcceptsCarriageReturnAndCrLfLineEndings(): void
    {
        $parser = new SseParser();
        $events = $parser->push("data: first\r\rdata: second\r\r");
        $events = [...$events, ...$parser->finish()];

        self::assertCount(2, $events);
        self::assertSame('first', $events[0]->data());
        self::assertSame('second', $events[1]->data());
    }

    public function testPushHandlesCrLfSplitAcrossChunks(): void
    {
        $parser = new SseParser();
        self::assertSame([], $parser->push("data: split\r"));
        $events = $parser->push("\ndata: done\r\n\r\n");

        self::assertCount(1, $events);
        self::assertSame("split\ndone", $events[0]->data());
    }

    public function testPushHandlesCarriageReturnAtStartAndEndOfChunks(): void
    {
        $parser = new SseParser();
        $events = $parser->push("\rdata: start\r\rdata: end\r");
        self::assertCount(1, $events);
        self::assertSame('start', $events[0]->data());

        $events = [...$parser->push("\r"), ...$parser->finish()];
        self::assertCount(1, $events);
        self::assertSame('end', $events[0]->data());
    }

    public function testPushTreatsDoneMarkerAsRegularData(): void
    {
        $parser = new SseParser();
        $events = $parser->push(": keep-alive\ndata: [DONE]\n\n");

        self::assertCount(1, $events);
        self::assertFalse($events[0]->done());
        self::assertSame('[DONE]', $events[0]->data());
    }

    public function testFinishDiscardsAnIncompleteTrailingEvent(): void
    {
        $parser = new SseParser();
        $parser->push("data: partial");

        self::assertSame([], $parser->finish());
    }

    public function testIdOnlyBlockDoesNotDispatchAndIdPersistsAcrossEvents(): void
    {
        $parser = new SseParser();

        self::assertSame([], $parser->push("id: cursor-1\n\n"));
        $events = $parser->push("data: first\n\n");
        self::assertCount(1, $events);
        self::assertSame('cursor-1', $events[0]->id());

        $next = $parser->push("data: second\n\n");
        self::assertCount(1, $next);
        self::assertSame('cursor-1', $next[0]->id());
    }

    public function testRejectsAnOversizedUnterminatedLine(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SSE line exceeds the configured size limit');

        (new SseParser())->push(str_repeat('x', 65_537));
    }

    public function testParsesEventMetadataAndRetainsPreviousValuesForInvalidMetadata(): void
    {
        $parser = new SseParser();
        $events = $parser->push("event: update\nid: cursor\nretry: 1500\ndata: payload\n\n");
        self::assertSame('update', $events[0]->event());
        self::assertSame('cursor', $events[0]->id());
        self::assertSame(1500, $events[0]->retry());

        $events = $parser->push("id: bad\0id\nretry: nope\ndata: next\n\n");
        self::assertSame('cursor', $events[0]->id());
        self::assertSame(1500, $events[0]->retry());
    }

    public function testUnknownSseFieldsAreIgnored(): void
    {
        $parser = new SseParser();
        $events = $parser->push("unknown: value\ndata: payload\n\n");

        self::assertSame('payload', $events[0]->data());
    }

    public function testRejectsAnOversizedTerminatedLine(): void
    {
        $this->expectException(RuntimeException::class);
        (new SseParser())->push(str_repeat('x', 65_537) . "\n");
    }

    public function testJsonDecodingReportsContextOnFailure(): void
    {
        $event = new SseEvent('{"invalid":');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid SSE JSON payload');

        $event->json();
    }

    public function testJsonDecodingDoesNotExposeThePayloadAndPreservesTheCause(): void
    {
        $event = new SseEvent('{not json session_token=SECRET-ABC123');

        try {
            $event->json();
            self::fail('Expected invalid SSE JSON to throw.');
        } catch (RuntimeException $exception) {
            self::assertSame('Invalid SSE JSON payload', $exception->getMessage());
            self::assertStringNotContainsString('SECRET-ABC123', $exception->getMessage());
            self::assertInstanceOf(\JsonException::class, $exception->getPrevious());
        }
    }
}
