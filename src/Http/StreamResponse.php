<?php

declare(strict_types=1);

namespace Omegaalfa\HttpClient\Http;

use Fiber;
use Omegaalfa\Loop\IoTimeoutException;
use Omegaalfa\Loop\Loop;
use Omegaalfa\Loop\StreamClosedException;
use Omegaalfa\Loop\StreamSelectException;
use Omegaalfa\Loop\Task;
use Omegaalfa\HttpClient\Http\Exceptions\ConnectionException;
use Omegaalfa\HttpClient\Http\Exceptions\TimeoutException;
use RuntimeException;

final class StreamResponse
{
    private bool $closed = false;

    private bool $completed = false;

    private bool $inputComplete = false;

    private bool $chunked = false;

    private ?int $contentLength = null;

    private int $bytesRead = 0;

    private int $wireBytesRead = 0;

    private int $decompressedBytes = 0;

    private string $decodedBuffer = '';

    private ChunkedDecoder $chunkedDecoder;

    private ?\InflateContext $contentDecoder = null;

    private bool $contentDecoderFinished = false;

    private int $totalDeadlineNs;

    /**
     * @param array<string, mixed> $cookies
     */
    public function __construct(
        private readonly Loop $loop,
        private readonly ConnectionPool $connectionPool,
        /** @var resource */
        private $socket,
        private readonly RequestOptions $options,
        private readonly string $poolKey,
        private readonly bool $poolable,
        private readonly int $status,
        private readonly Headers $headers,
        private readonly array $cookies = [],
        private readonly bool $redirected = false,
        string $initialBody = '',
        bool $chunked = false,
        ?int $contentLength = null,
        ?int $totalDeadlineNs = null
    ) {
        $this->chunked = $chunked;
        $this->contentLength = $contentLength;
        $this->chunkedDecoder = new ChunkedDecoder();
        $this->contentDecoder = $this->createContentDecoder();

        if ($this->chunked) {
            $this->chunkedDecoder->push($initialBody);
        } else {
            $this->wireBytesRead = strlen($initialBody);
            if ($this->contentLength !== null && $this->wireBytesRead > $this->contentLength) {
                throw new ConnectionException('Streamed response body exceeds Content-Length');
            }

            $this->appendEncodedBody(
                $initialBody,
                $this->contentLength !== null && $this->wireBytesRead === $this->contentLength
            );
        }

        $this->totalDeadlineNs = $totalDeadlineNs
            ?? (hrtime(true) + (int) ($this->options->totalTimeout * 1_000_000_000));
    }

    public function status(): int
    {
        return $this->status;
    }

    public function headers(): Headers
    {
        return clone $this->headers;
    }

    public function redirected(): bool
    {
        return $this->redirected;
    }

    /**
     * @return array<string, mixed>
     */
    public function cookies(): array
    {
        return $this->cookies;
    }

    public function isComplete(): bool
    {
        return $this->completed;
    }

    public function readChunk(int $length = 65536): ?string
    {
        if ($length <= 0) {
            throw new RuntimeException('Chunk length must be greater than zero');
        }

        try {
            while (true) {
                if ($this->chunked) {
                    if ($this->decodedBuffer !== '') {
                        $chunk = substr($this->decodedBuffer, 0, $length);
                        $this->decodedBuffer = substr($this->decodedBuffer, strlen($chunk));
                        return $chunk;
                    }

                    if ($this->inputComplete) {
                        $this->completed = true;
                        $this->close();
                        return null;
                    }

                    $this->pumpChunkedBuffer();
                    continue;
                }

                if ($this->decodedBuffer !== '') {
                    $chunk = substr($this->decodedBuffer, 0, $length);
                    $this->decodedBuffer = substr($this->decodedBuffer, strlen($chunk));
                    $this->bytesRead += strlen($chunk);

                    return $chunk;
                }

                if ($this->inputComplete) {
                    $this->completed = true;
                    $this->close();
                    return null;
                }

                $this->pumpPlainBuffer($length);
            }
        } catch (\Throwable $exception) {
            $this->close();
            throw $exception;
        }
    }

    public function consume(): string
    {
        $body = '';
        while (($chunk = $this->readChunk()) !== null) {
            $body .= $chunk;
        }

        return $body;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;

        if (!is_resource($this->socket)) {
            return;
        }

        if ($this->poolable && $this->completed) {
            $this->connectionPool->release($this->socket, true, $this->poolKey);
            return;
        }

        fclose($this->socket);
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * @return resource
     */
    public function socket()
    {
        return $this->socket;
    }

    private function pumpPlainBuffer(int $length): void
    {
        if ($this->contentLength !== null) {
            $remaining = $this->contentLength - $this->wireBytesRead;
            if ($remaining <= 0) {
                $this->completeInput();
                return;
            }

            $length = min($length, $remaining);
        }

        $length = max(1, $length);

        $this->waitForReadable();
        $chunk = @fread($this->socket, $length);

        if ($chunk === false) {
            throw new ConnectionException('Failed to read streamed response body');
        }

        if ($chunk === '') {
            if (feof($this->socket)) {
                if ($this->contentLength !== null && $this->wireBytesRead < $this->contentLength) {
                    throw new ConnectionException('Incomplete streamed response body');
                }

                $this->completeInput();
                return;
            }

            return;
        }

        $this->wireBytesRead += strlen($chunk);
        $this->appendEncodedBody(
            $chunk,
            $this->contentLength !== null && $this->wireBytesRead === $this->contentLength
        );
    }

    private function pumpChunkedBuffer(): void
    {
        $decoded = $this->chunkedDecoder->takeDecoded();
        if ($decoded !== '' || $this->chunkedDecoder->isCompleted()) {
            $this->wireBytesRead += strlen($decoded);
            $this->appendEncodedBody($decoded, $this->chunkedDecoder->isCompleted());
            return;
        }

        $this->waitForReadable();
        $chunk = @fread($this->socket, 65536);

        if ($chunk === false) {
            throw new ConnectionException('Failed to read streamed chunked response body');
        }

        if ($chunk === '') {
            if (feof($this->socket)) {
                $this->chunkedDecoder->finish();
                $this->completeInput();
            }

            return;
        }

        $this->chunkedDecoder->push($chunk);
    }

    private function createContentDecoder(): ?\InflateContext
    {
        $encoding = strtolower(trim((string) ($this->headers->get('Content-Encoding') ?? '')));
        if ($encoding === '' || $this->contentLength === 0) {
            return null;
        }

        if (!in_array($encoding, ['gzip', 'x-gzip'], true)) {
            throw new ConnectionException('Unsupported Content-Encoding: ' . $encoding);
        }

        if (!function_exists('inflate_init') || !defined('ZLIB_ENCODING_GZIP')) {
            throw new ConnectionException('Cannot decode gzip response body: ext/zlib is unavailable');
        }

        $decoder = inflate_init(ZLIB_ENCODING_GZIP);
        if ($decoder === false) {
            throw new ConnectionException('Cannot initialize gzip response decoder');
        }

        return $decoder;
    }

    private function appendEncodedBody(string $encoded, bool $final): void
    {
        $decoder = $this->contentDecoder;
        if ($decoder === null) {
            $this->decodedBuffer .= $encoded;
            if ($final) {
                $this->completeInput();
            }

            return;
        }

        if ($encoded !== '') {
            $decoded = $this->inflate($decoder, $encoded, $final ? ZLIB_FINISH : ZLIB_NO_FLUSH);

            $decodedLength = strlen($decoded);
            if ($decodedLength > $this->options->maxDecompressedBytes - $this->decompressedBytes) {
                throw new ConnectionException('Decompressed response body exceeds configured limit');
            }

            $this->decompressedBytes += $decodedLength;

            $this->decodedBuffer .= $decoded;
        }

        if ($final) {
            $status = inflate_get_status($this->contentDecoder);
            if ($status !== ZLIB_STREAM_END) {
                throw new ConnectionException('Incomplete gzip response body');
            }

            if (inflate_get_read_len($this->contentDecoder) !== $this->wireBytesRead) {
                throw new ConnectionException('Gzip response contains trailing data');
            }

            $this->contentDecoderFinished = true;
            $this->completeInput();
        }
    }

    private function inflate(\InflateContext $decoder, string $encoded, int $flush): string
    {
        set_error_handler(static function (int $severity, string $message): never {
            throw new \ErrorException($message, 0, $severity);
        });

        try {
            $decoded = inflate_add($decoder, $encoded, $flush);
        } catch (\Throwable $exception) {
            throw new ConnectionException('Failed to decode gzip response body', previous: $exception);
        } finally {
            restore_error_handler();
        }

        if ($decoded === false) {
            throw new ConnectionException('Failed to decode gzip response body');
        }

        return $decoded;
    }

    private function completeInput(): void
    {
        if ($this->inputComplete) {
            return;
        }

        if ($this->contentDecoder !== null && !$this->contentDecoderFinished) {
            $status = inflate_get_status($this->contentDecoder);
            if ($status !== ZLIB_STREAM_END) {
                throw new ConnectionException('Incomplete gzip response body');
            }

            if (inflate_get_read_len($this->contentDecoder) !== $this->wireBytesRead) {
                throw new ConnectionException('Gzip response contains trailing data');
            }

            $this->contentDecoderFinished = true;
        }

        $this->inputComplete = true;
    }

    private function waitForReadable(): void
    {
        $deadlineNs = hrtime(true) + (int) ($this->options->readTimeout * 1_000_000_000);
        $this->ensureTotalTimeout();

        if (hrtime(true) >= $deadlineNs) {
            throw new TimeoutException('Read timed out');
        }

        $waitUntil = min($deadlineNs, $this->totalDeadlineNs);
        $remainingSeconds = max(0.0, ($waitUntil - hrtime(true)) / 1_000_000_000);
        try {
            $wait = fn () => $this->loop->waitReadable($this->socket, $remainingSeconds);
            if (Fiber::getCurrent() === null) {
                await(new Task($wait));
            } else {
                $wait();
            }
        } catch (IoTimeoutException $exception) {
            if (hrtime(true) >= $this->totalDeadlineNs) {
                throw new TimeoutException('Total request timeout exceeded', previous: $exception);
            }
            throw new TimeoutException('Read timed out', previous: $exception);
        } catch (StreamClosedException|StreamSelectException $exception) {
            throw new ConnectionException('Stream readiness failed', previous: $exception);
        }
        $this->ensureTotalTimeout();
        if (hrtime(true) >= $deadlineNs) {
            throw new TimeoutException('Read timed out');
        }
    }

    private function ensureTotalTimeout(): void
    {
        if (hrtime(true) >= $this->totalDeadlineNs) {
            throw new TimeoutException('Total request timeout exceeded');
        }
    }
}
