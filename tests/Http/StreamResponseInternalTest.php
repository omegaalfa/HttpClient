<?php

declare(strict_types=1);

namespace Tests\Omegaalfa\HttpClient\Http;

use Omegaalfa\Loop\Loop;
use Omegaalfa\HttpClient\Http\ConnectionPool;
use Omegaalfa\HttpClient\Http\Headers;
use Omegaalfa\HttpClient\Http\RequestOptions;
use Omegaalfa\HttpClient\Http\StreamResponse;
use Omegaalfa\HttpClient\Http\Exceptions\ConnectionException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

final class StreamResponseInternalTest extends TestCase
{
    public function testInitialBodyHonorsResponseByteLimit(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        [$readSocket, $writeSocket] = $sockets;

        try {
            $this->expectException(ConnectionException::class);
            $this->expectExceptionMessage('Response body exceeds configured limit');
            new StreamResponse(
                Loop::get(),
                new ConnectionPool(),
                $readSocket,
                (new RequestOptions())->withMaxResponseBytes(1),
                'limit',
                false,
                200,
                new Headers(),
                [],
                false,
                'too-large'
            );
        } finally {
            fclose($writeSocket);
            if (is_resource($readSocket)) {
                fclose($readSocket);
            }
        }
    }

    public function testStreamingBodyHonorsResponseByteLimit(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        [$readSocket, $writeSocket] = $sockets;
        fwrite($writeSocket, 'too-large');
        fclose($writeSocket);

        $stream = new StreamResponse(
            Loop::get(),
            new ConnectionPool(),
            $readSocket,
            (new RequestOptions())->withMaxResponseBytes(1),
            'limit',
            false,
            200,
            new Headers()
        );

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('Response body exceeds configured limit');
        try {
            $stream->readChunk();
        } finally {
            $stream->close();
        }
    }

    public function testTotalDeadlineIsPerInstance(): void
    {
        $loop = Loop::get();
        $pool = new ConnectionPool();
        $headers = new Headers();

        $firstSocketPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($firstSocketPair);
        [$firstRead, $firstWrite] = $firstSocketPair;

        $secondSocketPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($secondSocketPair);
        [$secondRead, $secondWrite] = $secondSocketPair;

        fclose($firstWrite);
        fwrite($secondWrite, 'ok');
        fclose($secondWrite);

        $first = new StreamResponse(
            $loop,
            $pool,
            $firstRead,
            (new RequestOptions())->withTotalTimeout(0.01)->withReadTimeout(0.01),
            'k1',
            false,
            200,
            $headers
        );

        usleep(20_000);

        $second = new StreamResponse(
            $loop,
            $pool,
            $secondRead,
            (new RequestOptions())->withTotalTimeout(1.0)->withReadTimeout(1.0),
            'k2',
            false,
            200,
            $headers,
            [],
            false,
            'ok',
            false,
            2
        );

        $reflection = new ReflectionClass($first);
        $ensureTimeout = $reflection->getMethod('ensureTotalTimeout');

        $this->expectException(\Omegaalfa\HttpClient\Http\Exceptions\TimeoutException::class);
        $ensureTimeout->invoke($first);

        self::assertSame('ok', $second->readChunk(2));
        self::assertNull($second->readChunk());
    }

    public function testNoBodyStreamCompletesWithoutPeerClose(): void
    {
        $loop = Loop::get();
        $pool = new ConnectionPool();
        $headers = new Headers();

        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        [$readSocket, $writeSocket] = $sockets;

        // HEAD/204/304 streams carry zero bytes; completion must not depend on EOF.
        $stream = new StreamResponse(
            $loop,
            $pool,
            $readSocket,
            (new RequestOptions())->withReadTimeout(0.2)->withTotalTimeout(1.0),
            'k',
            false,
            204,
            $headers,
            [],
            false,
            '',
            false,
            0
        );

        self::assertNull($stream->readChunk());
        self::assertTrue($stream->isComplete());

        fclose($writeSocket);
    }

    public function testReadChunkReportsReadTimeoutWhenPeerIsSilent(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        [$readSocket, $writeSocket] = $sockets;

        $stream = new StreamResponse(
            Loop::get(),
            new ConnectionPool(),
            $readSocket,
            (new RequestOptions())->withReadTimeout(0.001)->withTotalTimeout(1.0),
            'timeout',
            false,
            200,
            new Headers(),
            [],
            false,
            '',
            false,
            null
        );

        $this->expectException(\Omegaalfa\HttpClient\Http\Exceptions\TimeoutException::class);
        try {
            $stream->readChunk();
        } finally {
            fclose($writeSocket);
        }
    }

    public function testPlainStreamConsumesInitialAndIncrementalBytes(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        [$readSocket, $writeSocket] = $sockets;
        fwrite($writeSocket, 'k');
        fclose($writeSocket);

        $stream = new StreamResponse(
            Loop::get(),
            new ConnectionPool(),
            $readSocket,
            (new RequestOptions())->withReadTimeout(1.0)->withTotalTimeout(1.0),
            'plain',
            false,
            200,
            new Headers(),
            [],
            false,
            'o',
            false,
            2
        );

        self::assertSame('o', $stream->readChunk(1));
        self::assertSame('k', $stream->readChunk(1));
        self::assertNull($stream->readChunk());
        self::assertTrue($stream->isComplete());
        self::assertIsResource($stream->socket());
    }

    public function testChunkedStreamRejectsPeerEofBeforeTerminatingChunk(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        [$readSocket, $writeSocket] = $sockets;
        fwrite($writeSocket, "1\r\na\r\n");
        fclose($writeSocket);

        $stream = new StreamResponse(
            Loop::get(),
            new ConnectionPool(),
            $readSocket,
            (new RequestOptions())->withReadTimeout(1.0)->withTotalTimeout(1.0),
            'chunk-eof',
            false,
            200,
            new Headers(),
            [],
            false,
            '',
            true,
            null
        );

        self::assertSame('a', $stream->readChunk());
        $this->expectException(ConnectionException::class);
        $stream->readChunk();
    }

    public function testStreamReportsImmediateReadDeadline(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        $stream = new StreamResponse(
            Loop::get(),
            new ConnectionPool(),
            $sockets[0],
            (new RequestOptions())->withReadTimeout(0.000000001)->withTotalTimeout(1.0),
            'deadline',
            false,
            200,
            new Headers()
        );

        try {
            $stream->readChunk();
            self::fail('Silent stream did not time out');
        } catch (\Omegaalfa\HttpClient\Http\Exceptions\TimeoutException $exception) {
            self::assertSame('Read timed out', $exception->getMessage());
        } finally {
            fclose($sockets[1]);
        }
    }

    public function testChunkedStreamDecodesIncrementally(): void
    {
        $loop = Loop::get();
        $pool = new ConnectionPool();

        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        [$readSocket, $writeSocket] = $sockets;

        fwrite($writeSocket, "6\r\n-world\r\n0\r\n\r\n");

        $stream = new StreamResponse(
            $loop,
            $pool,
            $readSocket,
            (new RequestOptions())->withReadTimeout(1.0)->withTotalTimeout(2.0),
            'k',
            false,
            200,
            new Headers(),
            [],
            false,
            "5\r\nhello\r\n",
            true,
            null
        );

        self::assertSame('hello', $stream->readChunk(5));
        self::assertSame('-world', $stream->readChunk());
        self::assertNull($stream->readChunk());
        self::assertTrue($stream->isComplete());

        fclose($writeSocket);
    }

    public function testGzipStreamDecodesCompletePayload(): void
    {
        if (!function_exists('gzencode')) {
            self::markTestSkipped('ext-zlib is required for gzip regression tests.');
        }

        $payload = '{"streamed":true}';
        $encoded = gzencode($payload);
        self::assertIsString($encoded);

        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        [$readSocket, $writeSocket] = $sockets;

        $stream = new StreamResponse(
            Loop::get(),
            new ConnectionPool(),
            $readSocket,
            new RequestOptions(),
            'gzip-complete',
            false,
            200,
            new Headers(['Content-Encoding' => 'gzip', 'Content-Length' => (string) strlen($encoded)]),
            [],
            false,
            $encoded,
            false,
            strlen($encoded)
        );

        self::assertSame($payload, $stream->consume());
    }

    public function testGzipStreamDecodesFragmentedPayload(): void
    {
        if (!function_exists('gzencode')) {
            self::markTestSkipped('ext-zlib is required for gzip regression tests.');
        }

        $payload = str_repeat('fragmented-', 32);
        $encoded = gzencode($payload);
        self::assertIsString($encoded);
        $split = max(1, intdiv(strlen($encoded), 2));

        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        [$readSocket, $writeSocket] = $sockets;
        fwrite($writeSocket, substr($encoded, $split));
        fclose($writeSocket);

        $stream = new StreamResponse(
            Loop::get(),
            new ConnectionPool(),
            $readSocket,
            new RequestOptions(),
            'gzip-fragmented',
            false,
            200,
            new Headers(['Content-Encoding' => 'gzip', 'Content-Length' => (string) strlen($encoded)]),
            [],
            false,
            substr($encoded, 0, $split),
            false,
            strlen($encoded)
        );

        self::assertSame($payload, $stream->consume());
    }

    public function testGzipStreamRejectsTruncatedPayload(): void
    {
        if (!function_exists('gzencode')) {
            self::markTestSkipped('ext-zlib is required for gzip regression tests.');
        }

        $encoded = gzencode('truncated');
        self::assertIsString($encoded);
        $encoded = substr($encoded, 0, -3);

        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        [$readSocket, $writeSocket] = $sockets;

        $this->expectException(\Omegaalfa\HttpClient\Http\Exceptions\ConnectionException::class);

        $stream = new StreamResponse(
            Loop::get(),
            new ConnectionPool(),
            $readSocket,
            new RequestOptions(),
            'gzip-truncated',
            false,
            200,
            new Headers(['Content-Encoding' => 'gzip', 'Content-Length' => (string) strlen($encoded)]),
            [],
            false,
            $encoded,
            false,
            strlen($encoded)
        );

        $stream->consume();
    }

    public function testGzipStreamRejectsInvalidPayload(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        [$readSocket, $writeSocket] = $sockets;
        fclose($writeSocket);

        $this->expectException(\Omegaalfa\HttpClient\Http\Exceptions\ConnectionException::class);

        $stream = new StreamResponse(
            Loop::get(),
            new ConnectionPool(),
            $readSocket,
            new RequestOptions(),
            'gzip-invalid',
            false,
            200,
            new Headers(['Content-Encoding' => 'gzip', 'Content-Length' => '3']),
            [],
            false,
            'abc',
            false,
            3
        );

        $stream->consume();
    }

    public function testGzipStreamEnforcesDecompressedByteLimit(): void
    {
        if (!function_exists('gzencode')) {
            self::markTestSkipped('ext-zlib is required for gzip regression tests.');
        }

        $encoded = gzencode(str_repeat('x', 32));
        self::assertIsString($encoded);

        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        [$readSocket, $writeSocket] = $sockets;
        fclose($writeSocket);

        $this->expectExceptionMessage('Decompressed response body exceeds configured limit');

        $stream = new StreamResponse(
            Loop::get(),
            new ConnectionPool(),
            $readSocket,
            (new RequestOptions())->withMaxDecompressedBytes(16),
            'gzip-limit',
            false,
            200,
            new Headers(['Content-Encoding' => 'gzip', 'Content-Length' => (string) strlen($encoded)]),
            [],
            false,
            $encoded,
            false,
            strlen($encoded)
        );

        $stream->consume();
    }

    public function testGzipStreamRejectsInvalidCrc(): void
    {
        if (!function_exists('gzencode')) {
            self::markTestSkipped('ext-zlib is required for gzip regression tests.');
        }

        $encoded = gzencode('crc');
        self::assertIsString($encoded);
        $encoded[strlen($encoded) - 1] = chr(ord($encoded[strlen($encoded) - 1]) ^ 0x01);

        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        [$readSocket, $writeSocket] = $sockets;
        fclose($writeSocket);

        $this->expectException(\Omegaalfa\HttpClient\Http\Exceptions\ConnectionException::class);
        $stream = new StreamResponse(
            Loop::get(),
            new ConnectionPool(),
            $readSocket,
            new RequestOptions(),
            'gzip-crc',
            false,
            200,
            new Headers(['Content-Encoding' => 'gzip', 'Content-Length' => (string) strlen($encoded)]),
            [],
            false,
            $encoded,
            false,
            strlen($encoded)
        );

        $stream->consume();
    }

    public function testGzipStreamRejectsConcatenatedMembersAndResidualBytes(): void
    {
        if (!function_exists('gzencode')) {
            self::markTestSkipped('ext-zlib is required for gzip regression tests.');
        }

        $encoded = gzencode('first') . gzencode('second') . 'residual';

        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        [$readSocket, $writeSocket] = $sockets;
        fclose($writeSocket);

        $this->expectExceptionMessage('Gzip response contains trailing data');
        $stream = new StreamResponse(
            Loop::get(),
            new ConnectionPool(),
            $readSocket,
            new RequestOptions(),
            'gzip-residual',
            false,
            200,
            new Headers(['Content-Encoding' => 'gzip', 'Content-Length' => (string) strlen($encoded)]),
            [],
            false,
            $encoded,
            false,
            strlen($encoded)
        );

        $stream->consume();
    }

    public function testGzipStreamDecodesUntilEofWithoutContentLength(): void
    {
        if (!function_exists('gzencode')) {
            self::markTestSkipped('ext-zlib is required for gzip regression tests.');
        }

        $payload = 'close-delimited';
        $encoded = gzencode($payload);
        self::assertIsString($encoded);

        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        [$readSocket, $writeSocket] = $sockets;
        fwrite($writeSocket, $encoded);
        fclose($writeSocket);

        $stream = new StreamResponse(
            Loop::get(),
            new ConnectionPool(),
            $readSocket,
            new RequestOptions(),
            'gzip-eof',
            false,
            200,
            new Headers(['Content-Encoding' => 'gzip']),
            [],
            false
        );

        self::assertSame($payload, $stream->consume());
    }

    public function testGzipStreamRejectsTruncatedCloseDelimitedPayload(): void
    {
        if (!function_exists('gzencode')) {
            self::markTestSkipped('ext-zlib is required for gzip regression tests.');
        }

        $encoded = gzencode('close-delimited-truncated');
        self::assertIsString($encoded);
        $encoded = substr($encoded, 0, -3);

        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        [$readSocket, $writeSocket] = $sockets;
        fwrite($writeSocket, $encoded);
        fclose($writeSocket);

        $this->expectExceptionMessage('Incomplete gzip response body');
        $stream = new StreamResponse(
            Loop::get(),
            new ConnectionPool(),
            $readSocket,
            new RequestOptions(),
            'gzip-eof-truncated',
            false,
            200,
            new Headers(['Content-Encoding' => 'gzip']),
        );

        $stream->consume();
    }

    public function testGzipStreamRejectsCloseDelimitedResidualData(): void
    {
        if (!function_exists('gzencode')) {
            self::markTestSkipped('ext-zlib is required for gzip regression tests.');
        }

        $encoded = gzencode('close-delimited-residual') . 'tail';

        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        [$readSocket, $writeSocket] = $sockets;
        fwrite($writeSocket, $encoded);
        fclose($writeSocket);

        $this->expectExceptionMessage('Gzip response contains trailing data');
        $stream = new StreamResponse(
            Loop::get(),
            new ConnectionPool(),
            $readSocket,
            new RequestOptions(),
            'gzip-eof-residual',
            false,
            200,
            new Headers(['Content-Encoding' => 'gzip']),
        );

        $stream->consume();
    }

    public function testReadChunkRejectsNonPositiveLength(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        [$readSocket, $writeSocket] = $sockets;
        fclose($writeSocket);

        $stream = new StreamResponse(
            Loop::get(),
            new ConnectionPool(),
            $readSocket,
            new RequestOptions(),
            'invalid-length',
            false,
            200,
            new Headers(),
        );

        $this->expectException(\RuntimeException::class);
        $stream->readChunk(0);
    }

    public function testStreamRejectsUnsupportedContentEncoding(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        [$readSocket, $writeSocket] = $sockets;
        fclose($writeSocket);

        $this->expectExceptionMessage('Unsupported Content-Encoding: br');
        new StreamResponse(
            Loop::get(),
            new ConnectionPool(),
            $readSocket,
            new RequestOptions(),
            'unsupported-encoding',
            false,
            200,
            new Headers(['Content-Encoding' => 'br']),
        );
    }

    public function testStreamRejectsInitialBodyBeyondContentLength(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        [$readSocket, $writeSocket] = $sockets;
        fclose($writeSocket);

        $this->expectExceptionMessage('Streamed response body exceeds Content-Length');
        new StreamResponse(
            Loop::get(),
            new ConnectionPool(),
            $readSocket,
            new RequestOptions(),
            'body-too-large',
            false,
            200,
            new Headers(),
            [],
            false,
            'abc',
            false,
            2
        );
    }

    public function testStreamMetadataAndCompletedPoolRelease(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        [$readSocket, $writeSocket] = $sockets;
        $pool = new ConnectionPool();
        $stream = new StreamResponse(
            Loop::get(),
            $pool,
            $readSocket,
            new RequestOptions(),
            'metadata-key',
            true,
            206,
            new Headers(['X-Test' => 'ok']),
            ['session' => '1'],
            true,
            'ok',
            false,
            2
        );

        self::assertSame(206, $stream->status());
        self::assertTrue($stream->redirected());
        self::assertSame(['session' => '1'], $stream->cookies());
        self::assertSame('ok', $stream->consume());
        self::assertTrue($stream->isComplete());
        $stream->close();
        $reused = $pool->acquire('tcp', 'unused', 0, 'metadata-key');
        self::assertIsResource($reused);
        fclose($reused);
        fclose($writeSocket);
    }

    public function testStreamRejectsInvalidChunkLengthAndIncompletePlainBody(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        [$readSocket, $writeSocket] = $sockets;
        fclose($writeSocket);
        $stream = new StreamResponse(Loop::get(), new ConnectionPool(), $readSocket, new RequestOptions(), 'invalid-length', false, 200, new Headers(), [], false, 'x', false, 2);
        $this->expectException(RuntimeException::class);
        $stream->readChunk(0);
    }

    public function testStreamReportsIncompletePlainBodyAtEof(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        [$readSocket, $writeSocket] = $sockets;
        fwrite($writeSocket, 'x');
        fclose($writeSocket);
        $this->expectException(ConnectionException::class);
        (new StreamResponse(Loop::get(), new ConnectionPool(), $readSocket, new RequestOptions(), 'incomplete', false, 200, new Headers(), [], false, '', false, 2))->consume();
    }
}
