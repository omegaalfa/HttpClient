<?php

declare(strict_types=1);

namespace Omegaalfa\HttpClient\Http;

use Omegaalfa\HttpClient\Http\Exceptions\ConnectionException;

/** Incremental gzip decoding with a hard decompressed-output limit. */
final class GzipBoundedInflater
{
    private const int INPUT_SLICE_BYTES = 1024;

    public static function inflate(
        \InflateContext $context,
        string $data,
        int $flush,
        int $maxBytes,
        int &$producedBytes
    ): string {
        $output = '';
        $offset = 0;
        $length = strlen($data);

        while ($offset < $length || ($length === 0 && $offset === 0)) {
            $slice = substr($data, $offset, self::INPUT_SLICE_BYTES);
            $offset += strlen($slice);

            set_error_handler(static function (int $severity, string $message): never {
                throw new \ErrorException($message, 0, $severity);
            });

            try {
                $decoded = inflate_add($context, $slice, $offset >= $length ? $flush : ZLIB_NO_FLUSH);
            } catch (\Throwable $exception) {
                throw new ConnectionException('Failed to decode gzip response body', previous: $exception);
            } finally {
                restore_error_handler();
            }

            if ($decoded === false) {
                throw new ConnectionException('Failed to decode gzip response body');
            }

            $decodedLength = strlen($decoded);
            if ($decodedLength > $maxBytes - $producedBytes) {
                throw new ConnectionException('Decompressed response body exceeds configured limit');
            }

            $producedBytes += $decodedLength;
            $output .= $decoded;

            if ($length === 0) {
                break;
            }
        }

        return $output;
    }
}
