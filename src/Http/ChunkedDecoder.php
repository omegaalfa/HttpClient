<?php

declare(strict_types=1);

namespace Omegaalfa\HttpClient\Http;

use Omegaalfa\HttpClient\Http\Exceptions\ConnectionException;

/**
 * Framing incremental de Transfer-Encoding: chunked (RFC 9110 §7.1).
 *
 * Compartilhado pelo caminho materializado (Response) e pelo streaming
 * (StreamResponse) para que ambos validem o framing da mesma forma.
 */
final class ChunkedDecoder
{
    private const int MAX_SIZE_LINE_BYTES = 1024;

    private const int MAX_CHUNK_BYTES = 16 * 1024 * 1024;

    private const int MAX_TRAILER_LINE_BYTES = 8192;

    private const int MAX_TRAILERS = 100;

    private int $decodedLength = 0;

    private int $trailerCount = 0;

    public function __construct(private readonly int $maxBodyBytes = PHP_INT_MAX)
    {
        if ($maxBodyBytes <= 0) {
            throw new \InvalidArgumentException('Chunked body limit must be greater than zero');
        }
    }

    private string $rawBuffer = '';

    private string $decoded = '';

    private ?int $pendingChunkLength = null;

    private bool $waitingForTerminator = false;

    private bool $completed = false;

    public function push(string $data): void
    {
        $this->rawBuffer .= $data;
        $this->parse();
    }

    public function takeDecoded(): string
    {
        $chunk = $this->decoded;
        $this->decoded = '';

        return $chunk;
    }

    public function isCompleted(): bool
    {
        return $this->completed;
    }

    public function finish(): void
    {
        if (!$this->completed) {
            throw new ConnectionException('Incomplete chunked response body');
        }
    }

    private function parse(): void
    {
        while (!$this->completed) {
            if ($this->waitingForTerminator) {
                $lineEnd = strpos($this->rawBuffer, "\r\n");
                if ($lineEnd === false) {
                    if (strlen($this->rawBuffer) > self::MAX_TRAILER_LINE_BYTES) {
                        throw new ConnectionException('Chunked trailer line exceeds the configured size limit');
                    }
                    return;
                }

                if ($lineEnd > self::MAX_TRAILER_LINE_BYTES) {
                    throw new ConnectionException('Chunked trailer line exceeds the configured size limit');
                }

                // Trailer opcional; linha em branco encerra o corpo.
                $line = substr($this->rawBuffer, 0, $lineEnd);
                $this->rawBuffer = substr($this->rawBuffer, $lineEnd + 2);

                if ($line === '') {
                    $this->completed = true;
                } elseif (++$this->trailerCount > self::MAX_TRAILERS) {
                    throw new ConnectionException('Too many chunked response trailers');
                }

                continue;
            }

            if ($this->pendingChunkLength === null) {
                $lineEnd = strpos($this->rawBuffer, "\r\n");
                if ($lineEnd === false) {
                    if (strlen($this->rawBuffer) > self::MAX_SIZE_LINE_BYTES) {
                        throw new ConnectionException('Chunked response size line exceeds the configured size limit');
                    }
                    return;
                }

                if ($lineEnd > self::MAX_SIZE_LINE_BYTES) {
                    throw new ConnectionException('Chunked response size line exceeds the configured size limit');
                }

                $line = substr($this->rawBuffer, 0, $lineEnd);
                $this->rawBuffer = substr($this->rawBuffer, $lineEnd + 2);
                $line = trim(explode(';', $line, 2)[0]);

                if ($line === '' || preg_match('/^[0-9a-fA-F]+$/', $line) !== 1) {
                    throw new ConnectionException('Invalid chunked response length');
                }

                $chunkLength = hexdec($line);
                if (!is_int($chunkLength)) {
                    throw new ConnectionException('Chunked response length is too large');
                }
                if ($chunkLength > self::MAX_CHUNK_BYTES) {
                    throw new ConnectionException('Chunked response chunk exceeds the configured size limit');
                }

                $this->pendingChunkLength = $chunkLength;
                continue;
            }

            if ($this->pendingChunkLength === 0) {
                $this->pendingChunkLength = null;
                $this->waitingForTerminator = true;
                continue;
            }

            if (strlen($this->rawBuffer) < $this->pendingChunkLength + 2) {
                return;
            }

            $payload = substr($this->rawBuffer, 0, $this->pendingChunkLength);
            $terminator = substr($this->rawBuffer, $this->pendingChunkLength, 2);

            if ($terminator !== "\r\n") {
                throw new ConnectionException('Invalid chunked response framing');
            }

            $this->rawBuffer = substr($this->rawBuffer, $this->pendingChunkLength + 2);
            $this->decodedLength += $this->pendingChunkLength;
            if ($this->decodedLength > $this->maxBodyBytes) {
                throw new ConnectionException('Response body exceeds configured limit');
            }
            $this->pendingChunkLength = null;
            $this->decoded .= $payload;
        }
    }
}
