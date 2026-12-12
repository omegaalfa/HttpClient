<?php

declare(strict_types=1);

namespace Tests\Omegaalfa\HttpClient\Http\Exceptions;

use Omegaalfa\HttpClient\Http\Exceptions\HttpException;
use Omegaalfa\HttpClient\Http\Headers;
use Omegaalfa\HttpClient\Http\Request;
use Omegaalfa\HttpClient\Http\RequestOptions;
use Omegaalfa\HttpClient\Http\Response;
use PHPUnit\Framework\TestCase;

final class HttpExceptionTest extends TestCase
{
    public function testRequestAndResponseAccessors(): void
    {
        $request = new Request('GET', 'https://example.com', new Headers());
        $response = new Response(500, new Headers(), 'error');

        $exception = new HttpException('boom', $request, $response, 123);

        self::assertSame('boom', $exception->getMessage());
        self::assertSame(123, $exception->getCode());
        self::assertSame($request, $exception->request());
        self::assertSame($response, $exception->response());
    }

    public function testSafeContextRedactsSensitiveRequestHeadersAndOmitsSecrets(): void
    {
        $request = new Request(
            'POST',
            'https://user:pass@example.com/path?token=abc#frag',
            new Headers([
                'Authorization' => 'Bearer TOKEN-XYZ',
                'Cookie' => 'sid=SECRET',
                'X-Internal-Secret' => 'INTERNAL-SECRET',
                'X-Request-Id' => 'request-123',
            ]),
            options: new RequestOptions(sensitiveHeaders: ['X-Internal-Secret'])
        );

        $context = (new HttpException('boom', $request))->safeContext();

        self::assertSame('POST', $context['method']);
        self::assertSame('https://example.com/path', $context['url']);
        self::assertSame('[redacted]', $context['request_headers']['Authorization']);
        self::assertSame('[redacted]', $context['request_headers']['Cookie']);
        self::assertSame('[redacted]', $context['request_headers']['X-Internal-Secret']);
        self::assertSame('request-123', $context['request_headers']['X-Request-Id']);
        self::assertStringNotContainsString('TOKEN-XYZ', serialize($context));
        self::assertStringNotContainsString('SECRET', serialize($context));
        self::assertStringNotContainsString('INTERNAL-SECRET', serialize($context));
        self::assertStringNotContainsString('token=abc', serialize($context));
        self::assertStringNotContainsString('user:pass', serialize($context));
        self::assertStringNotContainsString('TOKEN-XYZ', (string) json_encode($context));
        self::assertStringNotContainsString('SECRET', (string) json_encode($context));
        self::assertStringNotContainsString('INTERNAL-SECRET', (string) json_encode($context));
    }

    public function testSafeContextRedactsResponseCookiesAndOmitsTheResponseBody(): void
    {
        $response = new Response(
            500,
            new Headers([
                'Set-Cookie' => 'sid=SECRET',
                'Content-Type' => 'text/plain',
            ]),
            'PRIVATE RESPONSE BODY'
        );

        $context = (new HttpException('boom', response: $response))->safeContext();

        self::assertSame(500, $context['status']);
        self::assertSame('[redacted]', $context['response_headers']['Set-Cookie']);
        self::assertSame('text/plain', $context['response_headers']['Content-Type']);
        self::assertSame(strlen('PRIVATE RESPONSE BODY'), $context['body_bytes']);
        self::assertStringNotContainsString('SECRET', serialize($context));
        self::assertStringNotContainsString('PRIVATE RESPONSE BODY', serialize($context));
        self::assertStringNotContainsString('SECRET', (string) json_encode($context));
    }

    public function testSafeContextWorksWithoutRequestOrResponse(): void
    {
        $context = (new HttpException('transport failure'))->safeContext();

        self::assertNull($context['method']);
        self::assertNull($context['url']);
        self::assertNull($context['status']);
        self::assertSame([], $context['request_headers']);
        self::assertSame([], $context['response_headers']);
        self::assertNull($context['body_bytes']);
    }
}
