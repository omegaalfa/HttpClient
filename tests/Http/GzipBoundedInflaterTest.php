<?php

declare(strict_types=1);

namespace Tests\Omegaalfa\HttpClient\Http;

use Omegaalfa\HttpClient\Http\Exceptions\ConnectionException;
use Omegaalfa\HttpClient\Http\GzipBoundedInflater;
use PHPUnit\Framework\TestCase;

final class GzipBoundedInflaterTest extends TestCase
{
    public function testInflatesInSlicesAndTracksOutput(): void
    {
        $context = inflate_init(ZLIB_ENCODING_GZIP);
        self::assertNotFalse($context);
        $produced = 0;

        $payload = gzencode(str_repeat('x', 4096), 9);
        if ($payload === false) {
            self::fail('Could not create gzip fixture');
        }
        $decoded = GzipBoundedInflater::inflate(
            $context,
            $payload,
            ZLIB_FINISH,
            4096,
            $produced
        );

        self::assertSame(str_repeat('x', 4096), $decoded);
        self::assertSame(4096, $produced);
    }

    public function testRejectsOutputAboveLimit(): void
    {
        $context = inflate_init(ZLIB_ENCODING_GZIP);
        self::assertNotFalse($context);
        $produced = 0;

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('exceeds configured limit');
        $payload = gzencode(str_repeat('x', 4096), 9);
        if ($payload === false) {
            self::fail('Could not create gzip fixture');
        }
        GzipBoundedInflater::inflate($context, $payload, ZLIB_FINISH, 1024, $produced);
    }

    public function testAcceptsAnEmptyIncrementBeforeTheGzipPayload(): void
    {
        $context = inflate_init(ZLIB_ENCODING_GZIP);
        self::assertNotFalse($context);
        $produced = 0;

        self::assertSame('', GzipBoundedInflater::inflate($context, '', ZLIB_NO_FLUSH, 10, $produced));
        $payload = gzencode('x');
        if ($payload === false) {
            self::fail('Could not create gzip fixture');
        }
        self::assertSame('x', GzipBoundedInflater::inflate($context, $payload, ZLIB_FINISH, 10, $produced));
    }

    public function testRejectsInvalidCompressedInput(): void
    {
        $context = inflate_init(ZLIB_ENCODING_GZIP);
        self::assertNotFalse($context);
        $produced = 0;
        $this->expectException(ConnectionException::class);
        GzipBoundedInflater::inflate($context, 'invalid', ZLIB_FINISH, 10, $produced);
    }
}
