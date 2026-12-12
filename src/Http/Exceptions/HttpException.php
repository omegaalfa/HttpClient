<?php

declare(strict_types=1);

namespace Omegaalfa\HttpClient\Http\Exceptions;

use Omegaalfa\HttpClient\Http\Headers;
use Omegaalfa\HttpClient\Http\Request;
use Omegaalfa\HttpClient\Http\Response;
use RuntimeException;

class HttpException extends RuntimeException
{
    public function __construct(
        string $message,
        protected ?Request $request = null,
        protected ?Response $response = null,
        int $code = 0,
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, $code, $previous);
    }

    public function request(): ?Request
    {
        return $this->request;
    }

    public function response(): ?Response
    {
        return $this->response;
    }

    /**
     * @return array{
     *     method: ?string,
     *     url: ?string,
     *     status: ?int,
     *     request_headers: array<string, string>,
     *     response_headers: array<string, string>,
     *     body_bytes: ?int
     * }
     */
    public function safeContext(): array
    {
        $sensitiveHeaders = [
            'authorization',
            'proxy-authorization',
            'cookie',
            'set-cookie',
            'x-api-key',
        ];

        if ($this->request?->options !== null) {
            foreach ($this->request->options->sensitiveHeaders as $header) {
                if (is_string($header)) {
                    $sensitiveHeaders[] = strtolower($header);
                }
            }
        }

        /** @var array<string, true> $sensitiveHeaders */
        $sensitiveHeaders = array_fill_keys($sensitiveHeaders, true);

        /** @var array<string, string> $requestHeaders */
        $requestHeaders = $this->request === null
            ? []
            : self::redactHeaders($this->request->headers, $sensitiveHeaders);
        /** @var array<string, string> $responseHeaders */
        $responseHeaders = $this->response === null
            ? []
            : self::redactHeaders($this->response->headers(), $sensitiveHeaders);

        return [
            'method' => $this->request?->method,
            'url' => $this->request === null ? null : self::safeUrl($this->request->url),
            'status' => $this->response?->status(),
            'request_headers' => $requestHeaders,
            'response_headers' => $responseHeaders,
            'body_bytes' => $this->response === null ? null : strlen($this->response->body()),
        ];
    }

    /**
     * @param array<string, true> $sensitiveHeaders
     * @return array<string, string>
     */
    private static function redactHeaders(Headers $headers, array $sensitiveHeaders): array
    {
        /** @var array<string, string> $redacted */
        $redacted = [];
        foreach ($headers->toArray() as $name => $value) {
            $redacted[$name] = isset($sensitiveHeaders[strtolower($name)]) ? '[redacted]' : $value;
        }

        return $redacted;
    }

    private static function safeUrl(string $url): string
    {
        $parts = parse_url($url);
        if ($parts === false) {
            return '[redacted]';
        }

        $safeUrl = isset($parts['scheme']) ? $parts['scheme'] . ':' : '';
        if (isset($parts['host'])) {
            $host = $parts['host'];
            if (str_contains($host, ':') && !str_starts_with($host, '[')) {
                $host = '[' . $host . ']';
            }

            $safeUrl .= '//' . $host;
            if (isset($parts['port'])) {
                $safeUrl .= ':' . $parts['port'];
            }
        }

        return $safeUrl . ($parts['path'] ?? '');
    }
}
