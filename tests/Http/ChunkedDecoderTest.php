<?php

declare(strict_types=1);

namespace Tests\Omegaalfa\HttpClient\Http;

use Omegaalfa\HttpClient\Http\ChunkedDecoder;
use Omegaalfa\HttpClient\Http\Exceptions\ConnectionException;
use PHPUnit\Framework\TestCase;

final class ChunkedDecoderTest extends TestCase
{
    public function testFinishRejectsAnIncompleteChunkedBody(): void
    {
        $decoder = new ChunkedDecoder();
        $decoder->push("2\r\na");

        $this->expectException(ConnectionException::class);
        $decoder->finish();
    }

    public function testRejectsAChunkLengthOutsideTheIntegerRange(): void
    {
        $decoder = new ChunkedDecoder();

        $this->expectException(ConnectionException::class);
        $decoder->push(str_repeat('f', 32) . "\r\n");
    }
    public function testDecodesMultiChunkPayload(): void
    {
        $decoder = new ChunkedDecoder();
        $decoder->push("4\r\nWiki\r\n5\r\npedia\r\n0\r\n\r\n");

        self::assertSame('Wikipedia', $decoder->takeDecoded());
        self::assertTrue($decoder->isCompleted());
        $decoder->finish();
    }

    public function testDecodesAcrossFragmentedPushes(): void
    {
        $decoder = new ChunkedDecoder();
        $decoder->push("4\r\nWi");

        self::assertSame('', $decoder->takeDecoded());

        $decoder->push("ki\r\n5\r\npedia\r\n0\r\n\r\n");

        self::assertSame('Wikipedia', $decoder->takeDecoded());
        self::assertTrue($decoder->isCompleted());
    }

    public function testSupportsChunkExtensions(): void
    {
        $decoder = new ChunkedDecoder();
        $decoder->push("4;name=value\r\nWiki\r\n0\r\n\r\n");

        self::assertSame('Wiki', $decoder->takeDecoded());
        self::assertTrue($decoder->isCompleted());
    }

    public function testToleratesTrailers(): void
    {
        $decoder = new ChunkedDecoder();
        $decoder->push("4\r\nWiki\r\n0\r\nX-Trailer: v\r\n\r\n");

        self::assertSame('Wiki', $decoder->takeDecoded());
        self::assertTrue($decoder->isCompleted());
    }

    public function testRejectsInvalidChunkLength(): void
    {
        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('Invalid chunked response length');

        (new ChunkedDecoder())->push("zz\r\nWiki\r\n0\r\n\r\n");
    }

    public function testRejectsInvalidChunkFraming(): void
    {
        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('Invalid chunked response framing');

        (new ChunkedDecoder())->push("4\r\nWikiXX\r\n0\r\n\r\n");
    }

    public function testFinishThrowsOnIncompleteBody(): void
    {
        $decoder = new ChunkedDecoder();
        $decoder->push("4\r\nWiki\r\n");

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('Incomplete chunked response body');

        $decoder->finish();
    }

    public function testWaitsForFragmentedTrailerAndChunkData(): void
    {
        $decoder = new ChunkedDecoder();
        $decoder->push("1\r\na\r\n0\r\nX-Trailer");
        self::assertSame('a', $decoder->takeDecoded());
        self::assertFalse($decoder->isCompleted());

        $decoder->push(": value\r\n\r\n");
        self::assertTrue($decoder->isCompleted());
    }

    public function testEnforcesBodyAndChunkLimits(): void
    {
        $decoder = new ChunkedDecoder(3);
        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('Response body exceeds configured limit');
        $decoder->push("4\r\nWiki\r\n0\r\n\r\n");
    }

    public function testRejectsOversizedChunkSizeLineAndTrailerLine(): void
    {
        try {
            (new ChunkedDecoder())->push(str_repeat('a', 1025) . "\r\n");
            self::fail('Expected oversized chunk size line to be rejected');
        } catch (ConnectionException $exception) {
            self::assertStringContainsString('size line', $exception->getMessage());
        }

        $decoder = new ChunkedDecoder();
        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('trailer line');
        $decoder->push("0\r\n" . str_repeat('a', 8193));
    }

    public function testRejectsInvalidConfiguredLimitAndOversizedDelimitedLines(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ChunkedDecoder(0);
    }

    public function testRejectsDelimitedSizeLineAndTooManyTrailers(): void
    {
        $decoder = new ChunkedDecoder();
        try {
            $decoder->push(str_repeat('a', 1025));
            self::fail('Expected an unterminated size line to be rejected');
        } catch (ConnectionException $exception) {
            self::assertStringContainsString('size line', $exception->getMessage());
        }

        $trailers = '';
        for ($i = 0; $i < 101; $i++) {
            $trailers .= "X-Trailer-{$i}: value\r\n";
        }
        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('Too many');
        (new ChunkedDecoder())->push("0\r\n" . $trailers . "\r\n");
    }

    public function testRejectsDelimitedTrailerAndOversizedChunk(): void
    {
        try {
            (new ChunkedDecoder())->push("0\r\n" . str_repeat('a', 8193) . "\r\n");
            self::fail('Expected oversized trailer to be rejected');
        } catch (ConnectionException $exception) {
            self::assertStringContainsString('trailer line', $exception->getMessage());
        }

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('chunk exceeds');
        (new ChunkedDecoder())->push("1000001\r\n");
    }
}
