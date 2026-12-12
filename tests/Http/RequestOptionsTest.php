<?php

declare(strict_types=1);

namespace Tests\Omegaalfa\HttpClient\Http;

use Omegaalfa\HttpClient\Http\RequestOptions;
use Omegaalfa\HttpClient\Http\RetryJitter;
use Omegaalfa\HttpClient\Http\Headers;
use Omegaalfa\HttpClient\Http\CookieJar;
use PHPUnit\Framework\TestCase;

final class RequestOptionsTest extends TestCase
{
    public function testDefaultValuesAndDependencies(): void
    {
        $options = new RequestOptions();

        self::assertNull($options->baseUrl);
        self::assertSame('Omegaalfa HttpClient/1.0', $options->userAgent);
        self::assertTrue($options->sendJson);
        self::assertSame(0, $options->retries);
        self::assertSame(100, $options->retryDelayMs);
        self::assertSame(RetryJitter::None, $options->retryJitter);
        self::assertFalse($options->respectRetryAfter);
        self::assertSame(60000, $options->maxRetryAfterMs);
        self::assertSame(3, $options->followRedirects);
        self::assertTrue($options->verifySsl);
        self::assertFalse($options->keepAlive);
        self::assertFalse($options->compression);
        self::assertSame(10.0, $options->connectTimeout);
        self::assertSame(30.0, $options->readTimeout);
        self::assertSame(30.0, $options->writeTimeout);
        self::assertSame(60.0, $options->totalTimeout);
        self::assertSame(64 * 1024 * 1024, $options->maxDecompressedBytes);
        self::assertInstanceOf(Headers::class, $options->headers);
        self::assertInstanceOf(CookieJar::class, $options->cookieJar);
    }

    public function testWithHeaderAndWithHeadersAreImmutable(): void
    {
        $base = new RequestOptions();
        $changed = $base->withHeader('X-One', '1')->withHeaders(['X-Two' => '2']);

        self::assertNull($base->headers->get('X-One'));
        self::assertNull($base->headers->get('X-Two'));
        self::assertSame('1', $changed->headers->get('X-One'));
        self::assertSame('2', $changed->headers->get('X-Two'));
    }

    public function testWithCompressionTogglesFlagImmutably(): void
    {
        $base = new RequestOptions();
        $enabled = $base->withCompression();
        $disabled = $enabled->withCompression(false);

        self::assertFalse($base->compression);
        self::assertTrue($enabled->compression);
        self::assertFalse($disabled->compression);
    }

    public function testWithBaseUrlPreservesTrailingSlashForUriResolution(): void
    {
        $base = new RequestOptions();
        $changed = $base->withBaseUrl('https://api.example.com/');

        self::assertNull($base->baseUrl);
        self::assertSame('https://api.example.com/', $changed->baseUrl);
    }

    public function testWithCookieAndWithCookiesCloneCookieJar(): void
    {
        $base = new RequestOptions();
        $changed = $base
            ->withCookie('session', 'abc', 'example.com')
            ->withCookies(['a' => '1', 'b' => '2'], 'example.com', '/');

        self::assertNull($base->cookieJar->headerFor('example.com', '/', false));
        self::assertSame('session=abc; a=1; b=2', $changed->cookieJar->headerFor('example.com', '/', false));
    }

    public function testAuthenticationAndUserAgentAndProxy(): void
    {
        $options = (new RequestOptions())
            ->withUserAgent('MyApp/2.0')
            ->withProxy('http://127.0.0.1:8080')
            ->withBearerToken('token-123')
            ->withBasicAuth('user', 'pass');

        self::assertSame('MyApp/2.0', $options->userAgent);
        self::assertSame('http://127.0.0.1:8080', $options->proxy);
        self::assertSame('token-123', $options->bearerToken);
        self::assertSame(['user', 'pass'], $options->basicAuth);
    }

    public function testWithJsonEnabledInjectsAcceptAndContentType(): void
    {
        $enabled = (new RequestOptions())->withJson(true);
        $disabled = (new RequestOptions())->withJson(false);

        self::assertTrue($enabled->sendJson);
        self::assertSame('application/json', $enabled->headers->get('Accept'));
        self::assertSame('application/json', $enabled->headers->get('Content-Type'));

        self::assertFalse($disabled->sendJson);
    }

    public function testNegativeRetryAndRedirectValuesAreClampedForBackwardCompatibility(): void
    {
        $options = (new RequestOptions())
            ->withRetries(-5)
            ->withRetryDelay(-10)
            ->withExponentialBackoff(true)
            ->withFollowRedirects(true);

        self::assertSame(0, $options->retries);
        self::assertSame(0, $options->retryDelayMs);
        self::assertTrue($options->exponentialBackoff);
        self::assertSame(3, $options->followRedirects);

        $noRedirect = $options->withFollowRedirects(false);
        self::assertSame(0, $noRedirect->followRedirects);

        $fixedRedirect = $options->withFollowRedirects(10);
        self::assertSame(10, $fixedRedirect->followRedirects);
    }

    public function testRetryAfterOptionsAreCopiedAndValidated(): void
    {
        $base = new RequestOptions();
        $changed = $base
            ->withRetryJitter(RetryJitter::Full)
            ->withRespectRetryAfter()
            ->withMaxRetryAfterMs(5000);

        self::assertSame(RetryJitter::None, $base->retryJitter);
        self::assertFalse($base->respectRetryAfter);
        self::assertSame(60000, $base->maxRetryAfterMs);
        self::assertSame(RetryJitter::Full, $changed->retryJitter);
        self::assertTrue($changed->respectRetryAfter);
        self::assertSame(5000, $changed->maxRetryAfterMs);

        $this->expectException(\InvalidArgumentException::class);
        $base->withMaxRetryAfterMs(-1);
    }

    public function testSslKeepAliveAndTimeouts(): void
    {
        $options = (new RequestOptions())
            ->withVerifySSL(false)
            ->withKeepAlive(true)
            ->withTimeout(77.0)
            ->withConnectTimeout(2.5)
            ->withReadTimeout(3.5)
            ->withWriteTimeout(4.5)
            ->withTotalTimeout(5.5);

        self::assertFalse($options->verifySsl);
        self::assertTrue($options->keepAlive);
        self::assertSame(77.0, $options->withTimeout(77.0)->totalTimeout);
        self::assertSame(2.5, $options->connectTimeout);
        self::assertSame(3.5, $options->readTimeout);
        self::assertSame(4.5, $options->writeTimeout);
        self::assertSame(5.5, $options->totalTimeout);
    }

    public function testTimeoutBuildersRejectZeroAndNonFiniteValues(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new RequestOptions())->withTotalTimeout(INF);
    }

    public function testTimeoutBuildersRejectZero(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new RequestOptions())->withConnectTimeout(0.0);
    }

    public function testRedirectSecurityOptionsAreImmutable(): void
    {
        $base = new RequestOptions();
        $changed = $base
            ->withAllowInsecureRedirects()
            ->withSensitiveHeaders(['X-Api-Key', 'X-Internal-Token']);

        self::assertFalse($base->allowInsecureRedirects);
        self::assertSame([], $base->sensitiveHeaders);
        self::assertTrue($changed->allowInsecureRedirects);
        self::assertSame(['x-api-key', 'x-internal-token'], $changed->sensitiveHeaders);
    }

    public function testDecompressedByteLimitIsImmutableAndValidated(): void
    {
        $base = new RequestOptions();
        $changed = $base->withMaxDecompressedBytes(1024);

        self::assertSame(64 * 1024 * 1024, $base->maxDecompressedBytes);
        self::assertSame(1024, $changed->maxDecompressedBytes);

        $this->expectException(\InvalidArgumentException::class);
        $base->withMaxDecompressedBytes(0);
    }

    public function testConstructorRejectsInvalidDecompressedByteLimit(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new RequestOptions(maxDecompressedBytes: 0);
    }

    public function testResponseByteLimitIsImmutableAndValidated(): void
    {
        $base = new RequestOptions();
        $changed = $base->withMaxResponseBytes(1024);

        self::assertSame(64 * 1024 * 1024, $base->maxResponseBytes);
        self::assertSame(1024, $changed->maxResponseBytes);

        $this->expectException(\InvalidArgumentException::class);
        $base->withMaxResponseBytes(0);
    }

    public function testConstructorRejectsInvalidResponseByteLimit(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new RequestOptions(maxResponseBytes: 0);
    }
}
