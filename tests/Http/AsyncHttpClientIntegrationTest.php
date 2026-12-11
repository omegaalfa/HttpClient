<?php

declare(strict_types=1);

namespace Tests\Omegaalfa\HttpClient\Http;

use Omegaalfa\HttpClient\Http\AsyncHttpClient;
use Omegaalfa\HttpClient\Http\Exceptions\ConnectionException;
use Omegaalfa\HttpClient\Http\Exceptions\TimeoutException;
use Omegaalfa\HttpClient\Http\MultipartBuilder;
use Omegaalfa\HttpClient\Http\SseEvent;
use PHPUnit\Framework\TestCase;
use Tests\Omegaalfa\HttpClient\Support\LocalHttpServer;
use Tests\Omegaalfa\HttpClient\Support\TestValues;

use function Omegaalfa\HttpClient\Http\await;

final class AsyncHttpClientIntegrationTest extends TestCase
{
    private static LocalHttpServer $server;

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 2);
        $router = $root . '/tests/Fixtures/router.php';

        self::$server = new LocalHttpServer();
        self::$server->start($router, $root);
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
    }

    public function testGetRequestAndQueryString(): void
    {
        $client = new AsyncHttpClient();
        $response = await($client->get(self::$server->baseUrl() . '/json', ['lang' => 'pt-BR']));
        $data = TestValues::jsonObject($response);

        self::assertSame(200, $response->status());
        self::assertTrue($data['ok']);
        self::assertSame('GET', $data['method']);
        self::assertSame('pt-BR', TestValues::arrayField($data, 'query')['lang'] ?? null);
    }

    public function testHeadRequestReturnsHeadersWithEmptyBody(): void
    {
        $client = new AsyncHttpClient();
        $response = await($client->head(self::$server->baseUrl() . '/json'));

        self::assertSame(200, $response->status());
        self::assertSame('', $response->body());
        self::assertStringContainsString('application/json', (string) $response->headers()->get('Content-Type'));
    }

    public function testNoContentResponseHasEmptyBody(): void
    {
        $client = new AsyncHttpClient();
        $response = await($client->get(self::$server->baseUrl() . '/no-content'));

        self::assertSame(204, $response->status());
        self::assertSame('', $response->body());
    }

    public function testGzipIsNegotiatedAndDecodedWhenEnabled(): void
    {
        $client = (new AsyncHttpClient())->withCompression();
        $response = await($client->get(self::$server->baseUrl() . '/gzip'));
        $data = TestValues::jsonObject($response);

        self::assertSame(200, $response->status());
        self::assertSame('gzip', $data['accept_encoding']);
        self::assertTrue($data['ok']);
    }

    public function testGzipResponseIsDecodedEvenWithoutNegotiation(): void
    {
        $client = new AsyncHttpClient();
        $response = await($client->get(self::$server->baseUrl() . '/gzip'));
        $data = TestValues::jsonObject($response);

        self::assertSame(200, $response->status());
        self::assertNull($data['accept_encoding']);
        self::assertTrue($data['ok']);
    }

    public function testStreamHeadRequestCompletesImmediately(): void
    {
        $client = new AsyncHttpClient();
        $stream = await($client->streamRequest('HEAD', self::$server->baseUrl() . '/json'));

        self::assertSame(200, $stream->status());
        self::assertNull($stream->readChunk());
        self::assertTrue($stream->isComplete());
    }

    public function testPostJsonBody(): void
    {
        $client = (new AsyncHttpClient())->withJson();

        $response = await($client->post(self::$server->baseUrl() . '/post', [
            'title' => 'integration',
            'userId' => 1,
        ]));

        $data = TestValues::jsonObject($response);

        self::assertSame(200, $response->status());
        self::assertSame('POST', $data['method']);
        self::assertStringContainsString('application/json', TestValues::stringField($data, 'content_type'));
        self::assertStringContainsString('"title":"integration"', TestValues::stringField($data, 'raw'));
    }

    public function testFollowRedirectsAndMarkRedirectedResponse(): void
    {
        $client = (new AsyncHttpClient())
            ->withFollowRedirects(3);

        $response = await($client->get(self::$server->baseUrl() . '/redirect'));
        $data = TestValues::jsonObject($response);

        self::assertSame(200, $response->status());
        self::assertTrue($response->redirected());
        self::assertTrue($data['ok']);
    }

    public function testSameOriginRedirectKeepsCredentials(): void
    {
        $client = (new AsyncHttpClient())
            ->withFollowRedirects(3)
            ->withBearerToken('secret-token')
            ->withHeader('Cookie', 'manual=1');

        $response = await($client->get(self::$server->baseUrl() . '/redirect-echo'));
        $data = TestValues::jsonObject($response);

        self::assertSame(200, $response->status());
        self::assertTrue($response->redirected());
        self::assertSame('Bearer secret-token', $data['authorization']);
        self::assertSame('manual=1', $data['cookie']);
    }

    public function testCrossHostRedirectStripsCredentials(): void
    {
        $client = (new AsyncHttpClient())
            ->withFollowRedirects(3)
            ->withBearerToken('secret-token')
            ->withHeader('Cookie', 'manual=1');

        // 127.0.0.1 -> 127.0.0.2: loopback local, mas origem diferente.
        $response = await($client->get(self::$server->baseUrl() . '/redirect-cross-host'));
        $data = TestValues::jsonObject($response);

        self::assertSame(200, $response->status());
        self::assertTrue($response->redirected());
        self::assertNull($data['authorization'] ?? null);
        self::assertNull($data['cookie'] ?? null);
    }

    public function testCookieJarStoresAndSendsCookiesAutomatically(): void
    {
        $client = new AsyncHttpClient();

        $setCookie = await($client->get(self::$server->baseUrl() . '/set-cookie'));
        self::assertSame(200, $setCookie->status());

        $checkCookie = await($client->get(self::$server->baseUrl() . '/check-cookie'));
        $data = TestValues::jsonObject($checkCookie);

        self::assertStringContainsString('session_id=abc123', TestValues::stringField($data, 'cookie'));
    }

    public function testInvalidUrlRaisesConnectionException(): void
    {
        $this->expectException(ConnectionException::class);

        $client = new AsyncHttpClient();
        await($client->get('http://')); // Invalid host, should trigger connection error path.
    }

    public function testConnectionRefusedIsReportedAsConnectionFailure(): void
    {
        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessageMatches('/^Connection failed:/');

        $client = (new AsyncHttpClient())
            ->connectTimeout(2.0)
            ->totalTimeout(3.0);

        // Porta 1 não tem listener: o connect assíncrono falha e precisa ser
        // reportado como falha de conexão (não como falha de escrita).
        await($client->get('http://127.0.0.1:1/refused'));
    }

    public function testProxyConnectionFailureDoesNotExposeProxyPassword(): void
    {
        $client = (new AsyncHttpClient())
            ->withProxy('http://proxy-user:proxy-secret@127.0.0.1:1')
            ->connectTimeout(0.2)
            ->totalTimeout(0.5);

        try {
            await($client->get('http://example.test/proxy-failure'));
            self::fail('The unavailable proxy should cause a connection failure');
        } catch (ConnectionException $exception) {
            self::assertStringNotContainsString('proxy-secret', $exception->getMessage());
            self::assertStringNotContainsString('proxy-user:', $exception->getMessage());
        }
    }

    public function testFollowRedirectsDisabledKeepsOriginalStatus(): void
    {
        $client = (new AsyncHttpClient())
            ->withFollowRedirects(false);

        $response = await($client->get(self::$server->baseUrl() . '/redirect'));

        self::assertSame(302, $response->status());
        self::assertFalse($response->redirected());
    }

    public function testReadTimeoutRaisesTimeoutException(): void
    {
        $this->expectException(TimeoutException::class);

        $client = (new AsyncHttpClient())
            ->readTimeout(0.05)
            ->totalTimeout(1.0);

        await($client->get(self::$server->baseUrl() . '/slow-read'));
    }

    public function testMultipartUploadSendsFieldsAndFile(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'httpclient-upload-');
        self::assertNotFalse($tmpFile);
        file_put_contents($tmpFile, 'multipart-demo-content');

        try {
            $multipart = MultipartBuilder::make()
                ->field('description', 'demo-file')
                ->file('document', $tmpFile, 'demo.txt', 'text/plain');

            $client = new AsyncHttpClient();
            $response = await($client->post(self::$server->baseUrl() . '/post', body: ['meta' => 'x'], multipart: $multipart));
            $data = TestValues::jsonObject($response);

            self::assertSame(200, $response->status());
            self::assertStringContainsString('multipart/form-data', TestValues::stringField($data, 'content_type'));
            $post = TestValues::arrayField($data, 'post');
            self::assertSame('demo-file', TestValues::stringField($post, 'description'));
            self::assertSame('x', TestValues::stringField($post, 'meta'));
            $document = TestValues::arrayField(TestValues::arrayField($data, 'files'), 'document');
            self::assertSame('demo.txt', TestValues::stringField($document, 'name'));
            self::assertSame('text/plain', TestValues::stringField($document, 'type'));
            self::assertSame('multipart-demo-content', TestValues::stringField($document, 'content'));
        } finally {
            if (is_file($tmpFile)) {
                unlink($tmpFile);
            }
        }
    }

    public function testRetriesAreAppliedForServerErrors(): void
    {
        $client = (new AsyncHttpClient())
            ->withRetries(2)
            ->withRetryDelay(10);

        await($client->get(self::$server->baseUrl() . '/retry-reset'));
        $response = await($client->get(self::$server->baseUrl() . '/retry-500'));
        $counter = await($client->get(self::$server->baseUrl() . '/retry-counter'));
        $counterData = TestValues::jsonObject($counter);

        self::assertSame(500, $response->status());
        self::assertSame(3, $counterData['count'], 'Expected 1 original attempt + 2 retries.');
    }

    public function testPostRetriesAreNotAppliedForNonIdempotentMethods(): void
    {
        $client = (new AsyncHttpClient())
            ->withRetries(2)
            ->withRetryDelay(10)
            ->withJson();

        await($client->get(self::$server->baseUrl() . '/retry-reset'));

        $response = await($client->post(self::$server->baseUrl() . '/retry-500', ['kind' => 'create']));
        $counter = await($client->get(self::$server->baseUrl() . '/retry-counter'));
        $counterData = TestValues::jsonObject($counter);

        self::assertSame(500, $response->status());
        self::assertSame(1, $counterData['count'], 'POST should not be retried by default.');
    }

    public function testHttpProxyOptionIsAppliedForHttpRequests(): void
    {
        $proxyAddress = str_replace('http://', '', self::$server->baseUrl());
        $client = (new AsyncHttpClient())
            ->withProxy($proxyAddress);

        $response = await($client->get(self::$server->baseUrl() . '/json', ['proxy' => 'on']));
        $data = TestValues::jsonObject($response);

        self::assertSame(200, $response->status());
        self::assertSame('on', TestValues::arrayField($data, 'query')['proxy'] ?? null);
    }

    public function testStreamRequestReadsIncrementalChunks(): void
    {
        $client = new AsyncHttpClient();
        $stream = await($client->streamGet(self::$server->baseUrl() . '/stream'));

        $start = microtime(true);
        $first = $stream->readChunk(5);
        $firstElapsed = microtime(true) - $start;
        $second = $stream->readChunk();

        self::assertSame(200, $stream->status());
        self::assertSame('hello', $first);
        self::assertLessThan(0.2, $firstElapsed, 'Expected the first chunk before the delayed write completed.');
        self::assertSame('-world', $second);
        self::assertNull($stream->readChunk());
        self::assertTrue($stream->isComplete());
    }

    public function testStreamRedirectConsumesFinalTargetAndMarksRedirected(): void
    {
        $client = (new AsyncHttpClient())
            ->withFollowRedirects(3);

        $stream = await($client->streamGet(self::$server->baseUrl() . '/stream-redirect'));
        $body = $stream->consume();

        self::assertSame(200, $stream->status());
        self::assertSame('hello-world', $body);
    }

    public function testStreamTotalTimeoutIsSharedAcrossHeaderAndBody(): void
    {
        $client = (new AsyncHttpClient())
            ->totalTimeout(0.2)
            ->readTimeout(1.0);

        $stream = await($client->streamGet(self::$server->baseUrl() . '/stream-total-timeout'));
        self::assertSame('A', $stream->readChunk(1));

        $this->expectException(TimeoutException::class);
        $this->expectExceptionMessage('Total request timeout exceeded');

        $stream->readChunk(1);
    }

    public function testSseStreamParsesEventsAndDoneMarker(): void
    {
        $client = new AsyncHttpClient();
        $stream = await($client->streamSseGet(
            self::$server->baseUrl() . '/stream-sse',
            requireDone: true,
            completionDetector: AsyncHttpClient::doneMarkerCompletionDetector()
        ));

        $first = $stream->nextEvent();
        $second = $stream->nextEvent();
        $done = $stream->nextEvent();

        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertNotNull($done);
        self::assertSame(['message' => 'one'], $first->json());
        self::assertSame(['message' => 'two'], $second->json());
        self::assertFalse($first->done());
        self::assertFalse($second->done());
        self::assertTrue($done->done());
        self::assertNull($stream->nextEvent());
    }

    public function testSsePostSupportsOptInDoneDetector(): void
    {
        $client = new AsyncHttpClient();
        $stream = await($client->streamSsePost(
            self::$server->baseUrl() . '/stream-sse',
            body: ['source' => 'post'],
            requireDone: true,
            completionDetector: AsyncHttpClient::doneMarkerCompletionDetector()
        ));

        $first = $stream->nextEvent();
        $second = $stream->nextEvent();
        $done = $stream->nextEvent();

        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertNotNull($done);
        self::assertSame(['message' => 'one'], $first->json());
        self::assertSame(['message' => 'two'], $second->json());
        self::assertTrue($done->done());
        self::assertNull($stream->nextEvent());
    }

    public function testSseStreamCanBeSafelyCancelledWithForeachAndFinally(): void
    {
        $client = new AsyncHttpClient();
        $stream = await($client->streamSsePost(
            self::$server->baseUrl() . '/stream-sse',
            body: ['source' => 'cancel']
        ));

        try {
            foreach ($stream as $event) {
                self::assertNotSame('', $event->data());
                break;
            }
        } finally {
            $stream->close();
        }

        self::assertNull($stream->nextEvent());
    }

    public function testSseStreamSupportsProviderSpecificCompletionDetector(): void
    {
        $client = new AsyncHttpClient();
        $stream = await($client->streamSseGet(
            self::$server->baseUrl() . '/stream-sse-json-done',
            requireDone: true,
            completionDetector: static function (SseEvent $event): bool {
                $payload = TestValues::sseJsonObject($event);
                return ($payload['done'] ?? false) === true;
            }
        ));

        $first = $stream->nextEvent();
        $done = $stream->nextEvent();

        self::assertNotNull($first);
        self::assertNotNull($done);
        self::assertSame(['message' => 'one'], $first->json());
        self::assertSame(['done' => true, 'provider' => 'custom'], $done->json());
        self::assertTrue($done->done());
        self::assertNull($stream->nextEvent());
    }

    public function testStreamReadFailureAfterFirstChunkIsNotRetried(): void
    {
        $client = (new AsyncHttpClient())
            ->withRetries(2)
            ->withRetryDelay(10);

        await($client->get(self::$server->baseUrl() . '/stream-mid-reset'));

        $stream = await($client->streamGet(self::$server->baseUrl() . '/stream-mid-fail'));
        self::assertSame('hello', $stream->readChunk(5));

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('Incomplete streamed response body');

        try {
            $stream->readChunk();
        } finally {
            $counter = await($client->get(self::$server->baseUrl() . '/stream-mid-counter'));
            self::assertSame(1, TestValues::jsonObject($counter)['count'], 'Streaming must not retry after bytes are delivered.');
        }
    }
}
