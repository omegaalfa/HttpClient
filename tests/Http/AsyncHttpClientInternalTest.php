<?php

declare(strict_types=1);

namespace Tests\Omegaalfa\HttpClient\Http;

use Omegaalfa\HttpClient\Http\AsyncHttpClient;
use Omegaalfa\HttpClient\Http\Exceptions\ConnectionException;
use Omegaalfa\HttpClient\Http\Headers;
use Omegaalfa\HttpClient\Http\Response;
use Omegaalfa\HttpClient\Http\RequestOptions;
use Omegaalfa\HttpClient\Http\RetryJitter;
use Omegaalfa\HttpClient\Http\SseEvent;
use Omegaalfa\HttpClient\Http\Testing\MockTransport;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Omegaalfa\HttpClient\Support\TestValues;

use function Omegaalfa\HttpClient\Http\await;

final class AsyncHttpClientInternalTest extends TestCase
{
    public function testResolveUrlKeepsAbsoluteUrl(): void
    {
        $client = new AsyncHttpClient();

        $resolved = $this->invokePrivate($client, 'resolveUrl', 'https://api.example.com/users');
        self::assertSame('https://api.example.com/users', $resolved);
    }

    public function testResolveUrlFollowsRfc3986ForAbsolutePathReference(): void
    {
        $client = (new AsyncHttpClient())->withBaseUrl('https://api.example.com/v1');

        $resolved = $this->invokePrivate($client, 'resolveUrl', '/users');
        self::assertSame('https://api.example.com/users', $resolved);
    }

    public function testResolveUrlMergesRelativePathAndRemovesDotSegments(): void
    {
        $client = (new AsyncHttpClient())->withBaseUrl('http://a/b/c/d;p?q');

        self::assertSame(
            'http://a/b/c/g',
            $this->invokePrivate($client, 'resolveUrl', 'g')
        );
        self::assertSame(
            'http://a/b/g',
            $this->invokePrivate($client, 'resolveUrl', '../g')
        );
        self::assertSame(
            'http://a/b/c/d;p?y',
            $this->invokePrivate($client, 'resolveUrl', '?y')
        );
        self::assertSame(
            'http://a/b/c/d;p?q#s',
            $this->invokePrivate($client, 'resolveUrl', '#s')
        );
    }

    public function testResolveUrlPreservesTrailingBasePathSlash(): void
    {
        $client = (new AsyncHttpClient())->withBaseUrl('https://api.example.com/v1/');

        self::assertSame(
            'https://api.example.com/v1/users',
            $this->invokePrivate($client, 'resolveUrl', 'users')
        );
    }

    public function testResolveUrlSupportsNetworkPathReferences(): void
    {
        $client = (new AsyncHttpClient())->withBaseUrl('https://api.example.com/v1/resource');

        self::assertSame(
            'https://cdn.example.net/assets/app.js',
            $this->invokePrivate($client, 'resolveUrl', '//cdn.example.net/assets/./app.js')
        );
    }

    public function testResolveUrlCoversAuthorityAndDotSegmentVariants(): void
    {
        $client = (new AsyncHttpClient())->withBaseUrl('https://user:pass@api.example.com:8443');

        self::assertSame('https://cdn.example.com/a', $this->invokePrivate($client, 'resolveUrl', '//cdn.example.com/./a'));
        self::assertSame('https://user:pass@api.example.com:8443/x', $this->invokePrivate($client, 'resolveUrl', 'x'));

        $root = (new AsyncHttpClient())->withBaseUrl('https://api.example.com');
        self::assertSame('https://api.example.com/r', $this->invokePrivate($root, 'resolveUrl', 'r'));
        self::assertSame('https://api.example.com/', $this->invokePrivate($root, 'resolveUrl', './'));
        self::assertSame('https://api.example.com/a', $this->invokePrivate($root, 'resolveUrl', '../a'));
        self::assertSame('https://api.example.com/a', $this->invokePrivate($root, 'resolveUrl', '/x/../a'));
    }

    public function testResolveUrlRejectsMalformedOrInvalidBaseUris(): void
    {
        $client = (new AsyncHttpClient())->withBaseUrl('https://api.example.com/base');
        self::assertSame('http://[', $this->invokePrivate($client, 'resolveUrl', 'http://['));

        $invalidBase = (new AsyncHttpClient())->withBaseUrl('not-an-absolute-uri');
        $this->expectException(\InvalidArgumentException::class);
        $this->invokePrivate($invalidBase, 'resolveUrl', 'child');
    }

    public function testRetriesIdempotentRequestsOnServerErrors(): void
    {
        $transport = new MockTransport([
            new Response(500, new Headers(), 'boom'),
            new Response(200, new Headers(), 'ok'),
        ]);

        $client = (new AsyncHttpClient(transport: $transport))
            ->withRetries(2)
            ->withRetryDelay(1);

        $response = await($client->get('https://api.example.com/x'));

        self::assertSame(200, $response->status());
        self::assertSame('ok', $response->body());
        self::assertCount(2, $transport->requests());
        self::assertSame('GET', $transport->lastRequest()?->method);
    }

    public function testRetryAfterSecondsAreUsedFor503WhenEnabled(): void
    {
        $client = new AsyncHttpClient();
        $options = (new RequestOptions())
            ->withRespectRetryAfter()
            ->withMaxRetryAfterMs(5000);

        self::assertSame(
            2000,
            $this->invokePrivate(
                $client,
                'calculateRetryDelayMs',
                1,
                $options,
                503,
                new Headers(['Retry-After' => '2'])
            )
        );
    }

    public function testRetryAfterIsIgnoredByDefaultAndFor429(): void
    {
        $client = new AsyncHttpClient();
        $options = (new RequestOptions())->withRetryDelay(7);
        $headers = new Headers(['Retry-After' => '2']);

        self::assertSame(7, $this->invokePrivate($client, 'calculateRetryDelayMs', 1, $options, 503, $headers));
        self::assertSame(7, $this->invokePrivate($client, 'calculateRetryDelayMs', 1, $options->withRespectRetryAfter(), 429, $headers));
    }

    public function testRetryAfterLimitAndInvalidValuesFallBackToJitter(): void
    {
        $client = new AsyncHttpClient();
        $options = (new RequestOptions())
            ->withRespectRetryAfter()
            ->withMaxRetryAfterMs(5000)
            ->withRetryDelay(17)
            ->withRetryJitter(RetryJitter::None);

        self::assertSame(5000, $this->invokePrivate($client, 'calculateRetryDelayMs', 1, $options, 503, new Headers(['Retry-After' => '3600'])));
        self::assertSame(17, $this->invokePrivate($client, 'calculateRetryDelayMs', 1, $options, 503, new Headers(['Retry-After' => 'abc'])));
        self::assertSame(17, $this->invokePrivate($client, 'calculateRetryDelayMs', 1, $options, 503, new Headers(['Retry-After' => '-5'])));
    }

    public function testRetryAfterHttpDatesUseTheRemainingDelayOrZero(): void
    {
        $client = new AsyncHttpClient();
        $options = (new RequestOptions())->withRespectRetryAfter()->withMaxRetryAfterMs(5000);

        $future = gmdate('D, d M Y H:i:s \G\M\T', time() + 2);
        $futureDelay = $this->invokePrivate($client, 'calculateRetryDelayMs', 1, $options, 503, new Headers(['Retry-After' => $future]));
        self::assertGreaterThanOrEqual(1000, $futureDelay);
        self::assertLessThanOrEqual(2000, $futureDelay);

        $past = gmdate('D, d M Y H:i:s \G\M\T', time() - 2);
        self::assertSame(0, $this->invokePrivate($client, 'calculateRetryDelayMs', 1, $options, 503, new Headers(['Retry-After' => $past])));
    }

    public function test429IsNotRetriedBecauseItIsNotAnExistingRetryCondition(): void
    {
        $transport = new MockTransport([
            new Response(429, new Headers(['Retry-After' => '0']), 'busy'),
            new Response(200, new Headers(), 'ok'),
        ]);
        $client = (new AsyncHttpClient(transport: $transport))
            ->withRetries(1)
            ->withRespectRetryAfter();

        self::assertSame(429, await($client->get('https://api.example.com/x'))->status());
        self::assertCount(1, $transport->requests());
    }

    public function testRetryAfterDelayIsBoundByTheTotalDeadline(): void
    {
        $client = (new AsyncHttpClient(transport: new MockTransport([
            new Response(503, new Headers(['Retry-After' => '1']), 'busy'),
        ])))
            ->withRetries(1)
            ->withRespectRetryAfter()
            ->withTimeout(0.000001);

        $this->expectException(\Omegaalfa\HttpClient\Http\Exceptions\TimeoutException::class);
        await($client->get('https://api.example.com/x'));
    }

    public function testDoesNotRetryNonIdempotentRequests(): void
    {
        $transport = new MockTransport([
            new Response(500, new Headers(), 'boom'),
        ]);

        $client = (new AsyncHttpClient(transport: $transport))
            ->withRetries(2)
            ->withRetryDelay(1);

        $response = await($client->post('https://api.example.com/x', ['a' => 1]));

        self::assertSame(500, $response->status());
        self::assertCount(1, $transport->requests());
    }

    public function testRetriesConnectionErrorsForIdempotentRequests(): void
    {
        $transport = new MockTransport([
            new ConnectionException('boom'),
            new Response(200, new Headers(), 'ok'),
        ]);

        $client = (new AsyncHttpClient(transport: $transport))
            ->withRetries(2)
            ->withRetryDelay(1);

        $response = await($client->get('https://api.example.com/x'));

        self::assertSame(200, $response->status());
        self::assertCount(2, $transport->requests());
    }

    public function testRetriesStreamingAndExhaustsHttpFailures(): void
    {
        $streamTransport = new MockTransport([
            MockTransport::stream('temporary', 503),
            MockTransport::stream('ok', 200),
        ]);
        $streamClient = (new AsyncHttpClient(transport: $streamTransport))
            ->withRetries(1)
            ->withRetryDelay(1)
            ->withExponentialBackoff();

        self::assertSame('ok', await($streamClient->streamGet('https://api.example.com/x'))->consume());
        self::assertCount(2, $streamTransport->requests());

        $connectionTransport = new MockTransport([
            new ConnectionException('temporary'),
            MockTransport::stream('ok'),
        ]);
        $connectionClient = (new AsyncHttpClient(transport: $connectionTransport))->withRetries(1)->withRetryDelay(1);
        self::assertSame('ok', await($connectionClient->streamGet('https://api.example.com/x'))->consume());
        self::assertCount(2, $connectionTransport->requests());

        $expiredOptions = (new RequestOptions())->withTotalDeadlineNs(hrtime(true) - 1);
        $expired = new AsyncHttpClient(options: $expiredOptions, transport: new MockTransport());
        $this->expectException(\Omegaalfa\HttpClient\Http\Exceptions\TimeoutException::class);
        await($expired->get('https://api.example.com/x'));

    }

    public function testStreamingRetryPropagatesAnExhaustedConnectionFailure(): void
    {
        $transport = new MockTransport([
            new ConnectionException('first'),
            new ConnectionException('second'),
        ]);
        $client = (new AsyncHttpClient(transport: $transport))->withRetries(1)->withRetryDelay(1);

        $this->expectException(ConnectionException::class);
        await($client->streamGet('https://api.example.com/x'));
    }

    public function testRethrowsConnectionErrorWhenRetriesAreExhausted(): void
    {
        $transport = new MockTransport([
            new ConnectionException('boom'),
            new ConnectionException('boom'),
        ]);

        $client = (new AsyncHttpClient(transport: $transport))
            ->withRetries(1)
            ->withRetryDelay(1);

        $this->expectException(ConnectionException::class);

        try {
            await($client->get('https://api.example.com/x'));
        } finally {
            self::assertCount(2, $transport->requests());
        }
    }

    public function testWithMethodsKeepInjectedTransport(): void
    {
        $transport = new MockTransport([
            new Response(200, new Headers(), 'ok'),
        ]);

        $client = (new AsyncHttpClient(transport: $transport))
            ->withBaseUrl('https://api.example.com')
            ->withHeader('X-Test', '1');

        $response = await($client->get('/via-base'));

        self::assertSame('ok', $response->body());
        self::assertSame('https://api.example.com/via-base', $transport->lastRequest()?->url);
    }

    public function testDerivedClientGetsAnIndependentCookieJar(): void
    {
        $base = new AsyncHttpClient();
        $derived = $base->withHeader('X-Tenant', 'tenant-b');
        $optionsProperty = new \ReflectionProperty(AsyncHttpClient::class, 'options');
        $baseOptions = TestValues::requestOptions($optionsProperty->getValue($base));
        $derivedOptions = TestValues::requestOptions($optionsProperty->getValue($derived));

        self::assertNotSame($baseOptions->cookieJar, $derivedOptions->cookieJar);

        $baseOptions->cookieJar->set('session', 'tenant-a', 'api.example.com');
        self::assertSame('session=tenant-a', $baseOptions->cookieJar->headerFor('api.example.com'));
        self::assertNull($derivedOptions->cookieJar->headerFor('api.example.com'));
    }

    public function testPublicMethodAndOptionBuildersPreserveInjectedTransport(): void
    {
        $client = (new AsyncHttpClient(transport: new MockTransport([
            new Response(200, new Headers(), 'put'),
            new Response(200, new Headers(), 'patch'),
            new Response(200, new Headers(), 'delete'),
        ])))
            ->withHeaders(['X-Test' => 'yes'])
            ->withCookie('sid', '1', 'api.example.com')
            ->withCookies(['role' => 'reader'], 'api.example.com')
            ->withProxy('http://proxy.example')
            ->withUserAgent('test-agent')
            ->withJson()
            ->withCompression()
            ->withBearerToken('token')
            ->withBasicAuth('user', 'password')
            ->withRetries(2)
            ->withRetryDelay(1)
            ->withExponentialBackoff()
            ->withFollowRedirects(3)
            ->withAllowInsecureRedirects()
            ->withSensitiveHeaders(['X-Secret'])
            ->withVerifySSL(true)
            ->withKeepAlive()
            ->withTimeout(2.0)
            ->connectTimeout(1.0)
            ->readTimeout(1.0)
            ->writeTimeout(1.0)
            ->totalTimeout(2.0);

        self::assertSame('put', await($client->put('https://api.example.com/x', ['a' => 1]))->body());
        self::assertSame('patch', await($client->patch('https://api.example.com/x', ['a' => 1]))->body());
        self::assertSame('delete', await($client->delete('https://api.example.com/x'))->body());
    }

    public function testConcurrentFacadeMethodsResolveTasks(): void
    {
        $client = new AsyncHttpClient(transport: new MockTransport());
        $first = new \Omegaalfa\Loop\Task(static fn (): string => 'first');
        $second = new \Omegaalfa\Loop\Task(static fn (): string => 'second');

        self::assertSame(['a' => 'first'], await($client->concurrent(['a' => static fn (): string => 'first'])));
        self::assertSame(['first', 'second'], await($client->parallel([$first, $second])));
        self::assertSame('first', await($client->race([$first])));
        self::assertSame('first', await($client->awaitAny(['first' => $first, 'second' => $second]))['value']);
        self::assertSame('fulfilled', await($client->settled(['first' => $first]))['first']['state']);
    }

    public function testStreamingFacadeMethodsCreateTheRequestedTasks(): void
    {
        $responses = [];
        for ($i = 0; $i < 8; $i++) {
            $responses[] = MockTransport::stream('body-' . $i);
        }
        $transport = new MockTransport($responses);
        $client = new AsyncHttpClient(transport: $transport);

        self::assertSame('body-0', await($client->streamGet('https://api.example.com/x'))->consume());
        self::assertSame('body-1', await($client->streamPost('https://api.example.com/x', 'x'))->consume());
        self::assertSame('body-2', await($client->streamPut('https://api.example.com/x', 'x'))->consume());
        self::assertSame('body-3', await($client->streamPatch('https://api.example.com/x', 'x'))->consume());
        self::assertSame('body-4', await($client->streamDelete('https://api.example.com/x'))->consume());
        self::assertSame('body-5', await($client->streamRequest('OPTIONS', 'https://api.example.com/x'))->consume());

        $detector = static fn (SseEvent $event): bool => $event->data() === '[DONE]';
        $sseBodies = "data: hello\n\ndata: [DONE]\n\n";
        $sseTransport = new MockTransport([
            MockTransport::stream($sseBodies),
            MockTransport::stream($sseBodies),
        ]);
        $sseClient = new AsyncHttpClient(transport: $sseTransport);
        self::assertSame('hello', (await($sseClient->streamSseGet('https://api.example.com/events', completionDetector: $detector))->nextEvent())?->data());
        self::assertSame('hello', (await($sseClient->streamSsePost('https://api.example.com/events', 'x', completionDetector: $detector))->nextEvent())?->data());
    }

    private function invokePrivate(object $object, string $method, mixed ...$args): mixed
    {
        $reflection = new ReflectionClass($object);
        $private = $reflection->getMethod($method);

        return $private->invoke($object, ...$args);
    }
}
