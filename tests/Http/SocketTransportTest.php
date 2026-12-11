<?php

declare(strict_types=1);

namespace Tests\Omegaalfa\HttpClient\Http;

use Omegaalfa\Loop\Loop;
use Omegaalfa\HttpClient\Http\Exceptions\ConnectionException;
use Omegaalfa\HttpClient\Http\CookieJar;
use Omegaalfa\HttpClient\Http\Headers;
use Omegaalfa\HttpClient\Http\Request;
use Omegaalfa\HttpClient\Http\RequestOptions;
use Omegaalfa\HttpClient\Http\SocketTransport;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class SocketTransportTest extends TestCase
{
    public function testIsRedirectRecognizesSupportedStatusCodes(): void
    {
        $transport = new SocketTransport(Loop::get());

        self::assertTrue($this->invokePrivate($transport, 'isRedirect', 301));
        self::assertTrue($this->invokePrivate($transport, 'isRedirect', 308));
        self::assertFalse($this->invokePrivate($transport, 'isRedirect', 200));
        self::assertFalse($this->invokePrivate($transport, 'isRedirect', 404));
    }

    public function testResolveRedirectUrlVariants(): void
    {
        $transport = new SocketTransport(Loop::get());

        $absolute = $this->invokePrivate($transport, 'resolveRedirectUrl', 'https://a.com/x', 'https://b.com/y');
        self::assertSame('https://b.com/y', $absolute);

        $rootRelative = $this->invokePrivate($transport, 'resolveRedirectUrl', 'https://a.com/base/path', '/new');
        self::assertSame('https://a.com/new', $rootRelative);

        $relative = $this->invokePrivate($transport, 'resolveRedirectUrl', 'https://a.com/base/path', 'next');
        self::assertSame('https://a.com/base/next', $relative);

        self::assertSame('https://a.com/base/path?page=2', $this->invokePrivate($transport, 'resolveRedirectUrl', 'https://a.com/base/path?old=1', '?page=2'));
        self::assertSame('https://a.com/base/next', $this->invokePrivate($transport, 'resolveRedirectUrl', 'https://a.com/base/', 'next'));
        self::assertSame('https://b.com/x', $this->invokePrivate($transport, 'resolveRedirectUrl', 'https://a.com/base', '//b.com/a/../x'));
    }

    public function testBuildRedirectedRequestStripsCredentialsOnCrossOrigin(): void
    {
        $transport = new SocketTransport(Loop::get());
        $options = (new RequestOptions())->withBearerToken('secret')->withBasicAuth('user', 'pass')->withSensitiveHeaders(['X-Api-Key']);
        $request = new Request('GET', 'https://a.example.com/x', new Headers([
            'Authorization' => 'Bearer manual',
            'Cookie' => 'sid=1',
            'X-Keep' => 'yes',
            'X-Api-Key' => 'secret-key',
        ]), null, [], [], null, $options);

        $redirected = $this->invokeRequest(
            $transport,
            'buildRedirectedRequest',
            $request,
            $options,
            'https://a.example.com/x',
            'https://b.example.com/y',
            302
        );

        self::assertNull($redirected->headers->get('Authorization'));
        self::assertNull($redirected->headers->get('Cookie'));
        self::assertSame('yes', $redirected->headers->get('X-Keep'));
        self::assertNull($redirected->headers->get('X-Api-Key'));
        self::assertNull($redirected->options?->bearerToken);
        self::assertNull($redirected->options?->basicAuth);
    }

    public function testBuildRedirectedRequestBlocksHttpsDowngradeByDefault(): void
    {
        $transport = new SocketTransport(Loop::get());
        $options = new RequestOptions();
        $request = new Request('GET', 'https://api.example.com/', new Headers(), null, [], [], null, $options);

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('Refusing HTTPS to HTTP redirect');
        $this->invokePrivate($transport, 'buildRedirectedRequest', $request, $options, 'https://api.example.com/', 'http://api.example.com/', 302);
    }

    public function testPoolKeySeparatesVerifiedAndUnverifiedTlsConnections(): void
    {
        $transport = new SocketTransport(Loop::get());
        $verified = $this->invokePrivate($transport, 'connectionPoolKey', 'https', 'api.example.com', 443, new RequestOptions());
        $unverified = $this->invokePrivate($transport, 'connectionPoolKey', 'https', 'api.example.com', 443, (new RequestOptions())->withVerifySSL(false));

        self::assertNotSame($verified, $unverified);
    }

    public function testBuildRedirectedRequestKeepsCredentialsOnSameOrigin(): void
    {
        $transport = new SocketTransport(Loop::get());
        $options = (new RequestOptions())->withBearerToken('secret');
        $request = new Request('GET', 'https://a.example.com/x', new Headers([
            'Authorization' => 'Bearer manual',
            'Cookie' => 'sid=1',
        ]), null, [], [], null, $options);

        $redirected = $this->invokeRequest(
            $transport,
            'buildRedirectedRequest',
            $request,
            $options,
            'https://a.example.com/x',
            'https://a.example.com/y',
            302
        );

        self::assertSame('Bearer manual', $redirected->headers->get('Authorization'));
        self::assertSame('sid=1', $redirected->headers->get('Cookie'));
        self::assertSame('secret', $redirected->options?->bearerToken);
    }

    public function testRedirectDoesNotReplayOriginalQueryAndKeepsHeadMethod(): void
    {
        $transport = new SocketTransport(Loop::get());
        $options = new RequestOptions();
        $head = new Request('HEAD', 'https://api.example.com/dir/file', new Headers(), null, ['token' => 'old'], [], null, $options);

        $redirected = $this->invokeRequest(
            $transport,
            'buildRedirectedRequest',
            $head,
            $options,
            'https://api.example.com/dir/file?token=old',
            'https://api.example.com/final?sig=new',
            302
        );

        self::assertSame('HEAD', $redirected->method);
        self::assertSame([], $redirected->query);
        self::assertSame('https://api.example.com/final?sig=new', $redirected->url);
    }

    public function testBuildRedirectedRequestStripsCredentialsWhenOnlyPortChanges(): void
    {
        $transport = new SocketTransport(Loop::get());
        $options = (new RequestOptions())->withBearerToken('secret');
        $request = new Request('GET', 'https://a.example.com:8443/x', new Headers([
            'Authorization' => 'Bearer manual',
        ]), null, [], [], null, $options);

        $redirected = $this->invokeRequest(
            $transport,
            'buildRedirectedRequest',
            $request,
            $options,
            'https://a.example.com:8443/x',
            'https://a.example.com:9443/y',
            302
        );

        self::assertNull($redirected->headers->get('Authorization'));
        self::assertNull($redirected->options?->bearerToken);
    }

    public function testExtractCookiesReadsSetCookieValues(): void
    {
        $headers = new Headers();
        $headers->add('Set-Cookie', [
            'a=1; Path=/',
            'b=2; HttpOnly',
            'invalid-cookie-line',
        ]);

        $cookies = (new CookieJar())->storeFromHeaders($headers, 'localhost');

        self::assertSame(['a' => '1', 'b' => '2'], $cookies);
    }

    public function testPrepareRequestAddsQueryHeadersAndJsonBody(): void
    {
        $options = (new RequestOptions())
            ->withUserAgent('TestAgent/1.0')
            ->withBearerToken('token')
            ->withCookie('sid', 'abc', 'api.example.com', '/')
            ->withKeepAlive(true);

        $request = new Request(
            'POST',
            'https://api.example.com/items',
            new Headers(),
            ['name' => 'book'],
            ['page' => 1],
            [],
            null,
            $options
        );

        $transport = new SocketTransport(Loop::get());
        $prepared = $this->invokePrepared($transport, $request, $options);

        self::assertSame('https://api.example.com/items?page=1', $prepared['url']);
        self::assertSame('POST', $prepared['method']);
        self::assertSame('api.example.com', $prepared['headers']->get('Host'));
        self::assertSame('keep-alive', $prepared['headers']->get('Connection'));
        self::assertSame('TestAgent/1.0', $prepared['headers']->get('User-Agent'));
        self::assertSame('Bearer token', $prepared['headers']->get('Authorization'));
        self::assertStringContainsString('sid=abc', (string) $prepared['headers']->get('Cookie'));
        self::assertSame('application/json', $prepared['headers']->get('Content-Type'));
        self::assertSame('application/json', $prepared['headers']->get('Accept'));
        self::assertSame('{"name":"book"}', $prepared['body']);
        self::assertSame((string) strlen('{"name":"book"}'), $prepared['headers']->get('Content-Length'));
    }

    public function testPrepareRequestPlacesQueryBeforeFragmentAndRejectsTransferEncoding(): void
    {
        $transport = new SocketTransport(Loop::get());
        $options = new RequestOptions();
        $request = new Request('GET', 'http://example.com/items#fragment', new Headers(), null, ['page' => 2], [], null, $options);
        $prepared = $this->invokePrepared($transport, $request, $options);

        self::assertSame('http://example.com/items?page=2', $prepared['url']);

        $this->expectException(ConnectionException::class);
        $this->invokePrepared(
            $transport,
            new Request('POST', 'http://example.com/items', new Headers(['Transfer-Encoding' => 'chunked']), 'x', [], [], null, $options),
            $options
        );
    }

    public function testPrepareRequestIncludesNonDefaultPortInHostHeader(): void
    {
        $options = new RequestOptions();
        $request = new Request('GET', 'http://example.com:8080/items', new Headers(), null, [], [], null, $options);

        $transport = new SocketTransport(Loop::get());
        $prepared = $this->invokePrepared($transport, $request, $options);

        self::assertSame('example.com:8080', $prepared['headers']->get('Host'));
    }

    public function testPrepareRequestOmitsDefaultPortInHostHeader(): void
    {
        $options = new RequestOptions();
        $request = new Request('GET', 'https://example.com:443/items', new Headers(), null, [], [], null, $options);

        $transport = new SocketTransport(Loop::get());
        $prepared = $this->invokePrepared($transport, $request, $options);

        self::assertSame('example.com', $prepared['headers']->get('Host'));
    }

    public function testPrepareRequestSupportsFormUrlEncodedArrayBody(): void
    {
        $options = new RequestOptions();
        $request = new Request(
            'POST',
            'http://example.com/token',
            new Headers(['Content-Type' => 'application/x-www-form-urlencoded']),
            ['grant_type' => 'client_credentials', 'scope' => 'read'],
            [],
            [],
            null,
            $options
        );

        $transport = new SocketTransport(Loop::get());
        $prepared = $this->invokePrepared($transport, $request, $options);

        self::assertSame('grant_type=client_credentials&scope=read', $prepared['body']);
    }

    public function testPrepareRequestRecognizesFormMediaTypeWithCharsetAndAddsEmptyBodyLength(): void
    {
        $options = new RequestOptions();
        $request = new Request(
            'POST',
            'http://example.com/token',
            new Headers(['Content-Type' => 'application/x-www-form-urlencoded; charset=UTF-8']),
            ['scope' => 'read write'],
            [],
            [],
            null,
            $options
        );
        $transport = new SocketTransport(Loop::get());
        $prepared = $this->invokePrepared($transport, $request, $options);

        self::assertSame('scope=read+write', $prepared['body']);
        self::assertSame('application/x-www-form-urlencoded; charset=UTF-8', $prepared['headers']->get('Content-Type'));
        self::assertNull($prepared['headers']->get('Accept'));

        $empty = new Request('POST', 'http://example.com/token', new Headers(), null, [], [], null, $options);
        $emptyPrepared = $this->invokePrepared($transport, $empty, $options);
        self::assertSame('0', $emptyPrepared['headers']->get('Content-Length'));
    }

    public function testReadResponseHeadRejectsHeadersOverConfiguredLimit(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        [$readSocket, $writeSocket] = $sockets;

        fwrite($writeSocket, "HTTP/1.1 200 OK\r\nX-Large: " . str_repeat('a', 65_540));
        $transport = new SocketTransport(Loop::get());

        try {
            $this->expectException(ConnectionException::class);
            $this->expectExceptionMessage('HTTP response headers exceed the configured size limit');
            $this->invokePrivate($transport, 'readResponseHead', $readSocket, new RequestOptions());
        } finally {
            fclose($readSocket);
            fclose($writeSocket);
        }
    }

    public function testPrepareRequestBuildsMultipartBodyFromFilesAndFields(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'httpclient-multipart-');
        self::assertNotFalse($tmpFile);
        file_put_contents($tmpFile, 'demo-file-content');

        try {
            $options = new RequestOptions();
            $request = new Request(
                'POST',
                'http://example.com/upload',
                new Headers(),
                ['meta' => ['id' => 10]],
                [],
                ['file1' => $tmpFile],
                null,
                $options
            );

            $transport = new SocketTransport(Loop::get());
            $prepared = $this->invokePrepared($transport, $request, $options);

            self::assertStringContainsString('multipart/form-data; boundary=', (string) $prepared['headers']->get('Content-Type'));
            self::assertIsResource($prepared['body']);
            rewind($prepared['body']);
            $body = stream_get_contents($prepared['body']);
            fclose($prepared['body']);
            self::assertIsString($body);

            self::assertStringContainsString('name="meta"', $body);
            self::assertStringContainsString('{"id":10}', $body);
            self::assertStringContainsString('name="file1"', $body);
            self::assertStringContainsString('demo-file-content', $body);
            self::assertSame((string) strlen($body), $prepared['headers']->get('Content-Length'));
        } finally {
            if (is_file($tmpFile)) {
                unlink($tmpFile);
            }
        }
    }

    public function testPrepareRequestSendsAcceptEncodingOnlyWhenCompressionEnabled(): void
    {
        $transport = new SocketTransport(Loop::get());

        $default = new RequestOptions();
        $prepared = $this->invokePrepared(
            $transport,
            new Request('GET', 'https://example.com/x', new Headers(), null, [], [], null, $default),
            $default
        );
        self::assertFalse($prepared['headers']->has('Accept-Encoding'));

        $compressed = (new RequestOptions())->withCompression();
        $prepared = $this->invokePrepared(
            $transport,
            new Request('GET', 'https://example.com/x', new Headers(), null, [], [], null, $compressed),
            $compressed
        );
        self::assertSame('gzip', $prepared['headers']->get('Accept-Encoding'));
    }

    public function testPrepareRequestRespectsUserAcceptEncoding(): void
    {
        $options = (new RequestOptions())->withCompression();
        $request = new Request('GET', 'https://example.com/x', new Headers([
            'Accept-Encoding' => 'identity',
        ]), null, [], [], null, $options);

        $transport = new SocketTransport(Loop::get());
        $prepared = $this->invokePrepared($transport, $request, $options);

        self::assertSame('identity', $prepared['headers']->get('Accept-Encoding'));
    }

    public function testBuildRequestPayloadFormatsStartLineHeadersAndBody(): void
    {
        $transport = new SocketTransport(Loop::get());
        $headers = new Headers([
            'Host' => 'example.com',
            'Content-Type' => 'application/json',
        ]);

        $payload = $this->invokeString(
            $transport,
            'buildRequestPayload',
            'POST',
            '/api/items?x=1',
            $headers,
            '{"a":1}'
        );

        self::assertStringStartsWith("POST /api/items?x=1 HTTP/1.1\r\n", $payload);
        self::assertStringContainsString("Host: example.com\r\n", $payload);
        self::assertStringContainsString("Content-Type: application/json\r\n", $payload);
        self::assertStringEndsWith("\r\n\r\n{\"a\":1}", $payload);
    }

    public function testPrepareRequestCoversBodyAndValidationContracts(): void
    {
        $transport = new SocketTransport(Loop::get());
        $options = (new RequestOptions())->withJson();

        $prepared = $this->invokePrepared(
            $transport,
            new Request('POST', 'http://example.com/x', new Headers(), 42),
            $options
        );
        self::assertSame('42', $prepared['body']);
        self::assertSame('application/json', $prepared['headers']->get('Content-Type'));

        $this->expectException(ConnectionException::class);
        $this->invokePrepared($transport, new Request('POST', 'not a URL', new Headers(), null), $options);
    }

    public function testProxyAndRequestLineValidationRejectUnsafeInputs(): void
    {
        $transport = new SocketTransport(Loop::get());
        self::assertSame(['host' => 'proxy.example', 'port' => 8080], $this->invokePrivate($transport, 'parseProxy', 'proxy.example'));
        self::assertSame('proxy-http://proxy.example:8080->http://api.example:80|plain', $this->invokePrivate($transport, 'connectionPoolKey', 'http', 'api.example', 80, (new RequestOptions())->withProxy('proxy.example')));

        $this->expectException(ConnectionException::class);
        $this->invokePrivate($transport, 'parseProxy', 'ftp://proxy.example');
    }

    public function testProxyCredentialsAreParsedAndEncodedForProxyAuthentication(): void
    {
        $transport = new SocketTransport(Loop::get());
        self::assertSame(
            ['host' => 'proxy.example', 'port' => 8080, 'user' => 'user', 'password' => 'p@ss'],
            $this->invokePrivate($transport, 'parseProxy', 'http://user:p%40ss@proxy.example')
        );
        self::assertSame(
            'Basic ' . base64_encode('user:p@ss'),
            $this->invokePrivate($transport, 'proxyAuthorization', 'http://user:p%40ss@proxy.example')
        );
    }

    public function testInvalidProxyErrorDoesNotExposeCredentials(): void
    {
        $transport = new SocketTransport(Loop::get());

        try {
            $this->invokePrivate($transport, 'parseProxy', 'http://user:secret@');
            self::fail('Invalid proxy URL should be rejected');
        } catch (ConnectionException $exception) {
            self::assertStringNotContainsString('secret', $exception->getMessage());
            self::assertSame('Invalid proxy URL: proxy', $exception->getMessage());
        }
    }

    public function testRequestLineValidationRejectsEmptyAndControlParts(): void
    {
        $transport = new SocketTransport(Loop::get());
        foreach ([['', true], ['', false]] as [$value, $method]) {
            try {
                $this->invokePrivate($transport, 'assertRequestLinePart', $value, $method);
                self::fail('Invalid request-line part was accepted');
            } catch (\InvalidArgumentException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }

        try {
            $this->invokePrivate($transport, 'assertRequestLinePart', 'GET\n', true);
            self::fail('Control bytes in method should be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('method', $exception->getMessage());
        }
        try {
            $this->invokePrivate($transport, 'assertRequestLinePart', '/a b', false);
            self::fail('Whitespace in target should be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('target', $exception->getMessage());
        }
    }

    public function testRedirectAndResponseHelperBranches(): void
    {
        $transport = new SocketTransport(Loop::get());
        self::assertFalse($this->invokePrivate($transport, 'sameOrigin', 'bad', 'https://a.example/'));
        self::assertFalse($this->invokePrivate($transport, 'responseExpectsBody', 'HEAD', 200));
        self::assertFalse($this->invokePrivate($transport, 'responseExpectsBody', 'GET', 204));
        self::assertTrue($this->invokePrivate($transport, 'responseExpectsBody', 'GET', 200));
        self::assertSame('/a/c', $this->invokePrivate($transport, 'removeDotSegments', '/a/./b/../c'));

        $options = new RequestOptions();
        $request = new Request('POST', 'http://a.example/form', new Headers(['X-Test' => '1']), 'payload', [], [], null, $options);
        $redirected = $this->invokePrivate($transport, 'buildRedirectedRequest', $request, $options, 'http://a.example/form', 'http://a.example/next', 302);
        self::assertInstanceOf(Request::class, $redirected);
        self::assertSame('GET', $redirected->method);
        self::assertNull($redirected->body);
    }

    public function testConnectionFailureAndSocketWaitContracts(): void
    {
        $transport = new SocketTransport(Loop::get());
        try {
            $this->invokePrivate($transport, 'openSocket', 'tcp', '127.0.0.1', 1, new RequestOptions(), 'test-key', hrtime(true) + 1_000_000_000);
            self::fail('Connection to an unused local port should fail');
        } catch (ConnectionException $exception) {
            self::assertNotSame('', $exception->getMessage());
        }
    }

    public function testPublicTransportsRejectInvalidUrlsAndMalformedResponses(): void
    {
        $transport = new SocketTransport(Loop::get());
        foreach ([false, true] as $stream) {
            try {
                if ($stream) {
                    $transport->sendStream(new Request('GET', 'not-a-url', new Headers()), new RequestOptions());
                } else {
                    $transport->send(new Request('GET', 'not-a-url', new Headers()), new RequestOptions());
                }
                self::fail('Invalid URL was accepted');
            } catch (ConnectionException $exception) {
                self::assertSame('Invalid request URL', $exception->getMessage());
            }
        }

        foreach ([
            "HTTP/1.1 200 OK\r\nBad Header\r\n\r\n",
            "HTTP/1.1 101 Switching Protocols\r\n\r\n",
        ] as $response) {
            $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            self::assertIsArray($sockets);
            fwrite($sockets[1], $response);
            fclose($sockets[1]);
            try {
                $this->invokePrivate($transport, 'readResponse', $sockets[0], new RequestOptions());
                self::fail('Unsupported response was accepted');
            } catch (ConnectionException $exception) {
                self::assertNotSame('', $exception->getMessage());
            } finally {
                fclose($sockets[0]);
            }
        }
    }

    public function testOpenSocketNormalizesAndReusesPooledStreams(): void
    {
        $pool = new \Omegaalfa\HttpClient\Http\ConnectionPool();
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($server);
        $name = stream_socket_get_name($server, false);
        self::assertIsString($name);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $client = stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $error, 1);
        self::assertIsResource($client);
        $peer = stream_socket_accept($server, 1);
        self::assertIsResource($peer);

        $transport = new SocketTransport(Loop::get(), $pool);
        $poolKey = 'http://127.0.0.1:' . $port . '|plain';
        $pool->release($client, true, $poolKey);
        $reused = $this->invokePrivate($transport, 'openSocket', 'http', '127.0.0.1', $port, new RequestOptions(), $poolKey, hrtime(true) + 1_000_000_000);
        self::assertIsResource($reused);
        fclose($reused);
        fclose($peer);
        fclose($server);
    }

    public function testResponseHeadRejectsMalformedHeadersUpgradeAndExcessiveInformationalResponses(): void
    {
        $transport = new SocketTransport(Loop::get());
        $responses = [
            "HTTP/1.1 200 OK\r\nBad Header\r\n\r\n",
            "HTTP/1.1 101 Switching Protocols\r\n\r\n",
            str_repeat("HTTP/1.1 103 Early Hints\r\n\r\n", 17),
            '',
        ];

        foreach ($responses as $response) {
            $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            self::assertIsArray($sockets);
            if ($response !== '') {
                fwrite($sockets[1], $response);
            } else {
                fclose($sockets[1]);
            }
            try {
                $this->invokePrivate($transport, 'readResponseHead', $sockets[0], (new RequestOptions())->withReadTimeout(0.05)->withTotalTimeout(1.0));
                self::fail('Malformed response head was accepted');
            } catch (ConnectionException|\Omegaalfa\HttpClient\Http\Exceptions\TimeoutException $exception) {
                self::assertNotSame('', $exception->getMessage());
            } finally {
                fclose($sockets[0]);
                if (is_resource($sockets[1])) {
                    fclose($sockets[1]);
                }
            }
        }
    }

    public function testProxyConnectRejectsMalformedAndFailedResponses(): void
    {
        $transport = new SocketTransport(Loop::get());
        foreach ([
            "NOT HTTP\r\n\r\n",
            "HTTP/1.1 407 Proxy Authentication Required\r\n\r\n",
            '',
        ] as $response) {
            $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            self::assertIsArray($sockets);
            if ($response !== '') {
                fwrite($sockets[1], $response);
            } else {
                fclose($sockets[1]);
            }
            try {
                $this->invokePrivate($transport, 'establishConnectTunnel', $sockets[0], 'target.example', 443, new RequestOptions(), hrtime(true) + 1_000_000_000);
                self::fail('Invalid CONNECT response was accepted');
            } catch (ConnectionException $exception) {
                self::assertNotSame('', $exception->getMessage());
            } finally {
                fclose($sockets[0]);
                if (is_resource($sockets[1])) {
                    fclose($sockets[1]);
                }
            }
        }
    }

    public function testProtocolParsersRejectMalformedStatusAndFraming(): void
    {
        $transport = new SocketTransport(Loop::get());
        foreach (['bad', 'HTTP/1.1 600 Nope'] as $status) {
            try {
                $this->invokePrivate($transport, 'parseStatus', $status);
                self::fail('Malformed status was accepted');
            } catch (ConnectionException $exception) {
                self::assertSame('Invalid HTTP response status line', $exception->getMessage());
            }
        }

        $invalidHeaders = [
            new Headers(['Content-Length' => '']),
            new Headers(['Content-Length' => '12x']),
            new Headers(['Content-Length' => str_repeat('9', 100)]),
            new Headers(['Content-Length' => ['1', '2']]),
            new Headers(['Transfer-Encoding' => 'gzip']),
            new Headers(['Transfer-Encoding' => 'chunked, gzip']),
            new Headers(['Transfer-Encoding' => '']),
        ];
        foreach ($invalidHeaders as $headers) {
            try {
                $this->invokePrivate($transport, 'parseResponseFraming', $headers);
                self::fail('Invalid framing was accepted');
            } catch (ConnectionException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testRedirectResolutionHandlesQueriesFragmentsAndInvalidReferences(): void
    {
        $transport = new SocketTransport(Loop::get());
        self::assertSame('https://a.example/%', $this->invokePrivate($transport, 'resolveRedirectUrl', 'https://a.example/base', '%'));
        self::assertSame('http://', $this->invokePrivate($transport, 'resolveRedirectUrl', 'https://a.example/base', 'http://'));
        self::assertSame('http://[', $this->invokePrivate($transport, 'resolveRedirectUrl', 'https://a.example/base', 'http://['));
        self::assertSame('relative', $this->invokePrivate($transport, 'resolveRedirectUrl', 'not-a-url', 'relative'));
        self::assertSame('https://a.example/base?new=1#fragment', $this->invokePrivate($transport, 'resolveRedirectUrl', 'https://a.example/base?old=1', '?new=1#fragment'));
        self::assertSame('https://a.example/base?old=1#fragment', $this->invokePrivate($transport, 'resolveRedirectUrl', 'https://a.example/base?old=1', '#fragment'));
        self::assertSame('https://b.example:8443/new', $this->invokePrivate($transport, 'resolveRedirectUrl', 'https://a.example/base', '//b.example:8443/new'));
        self::assertSame('https://a.example/next?new=1', $this->invokePrivate($transport, 'resolveRedirectUrl', 'https://a.example/base?old=1', 'next?new=1'));
        self::assertSame('https://b.example/new#fragment', $this->invokePrivate($transport, 'resolveRedirectUrl', 'https://a.example/base', '//b.example/new#fragment'));
        self::assertSame('https://b.example:8443/new?x=1', $this->invokePrivate($transport, 'resolveRedirectUrl', 'https://a.example/base', '//b.example:8443/new?x=1'));
        self::assertSame('/', $this->invokePrivate($transport, 'removeDotSegments', '/'));
        self::assertSame('/', $this->invokePrivate($transport, 'removeDotSegments', '/..'));
    }

    public function testMaterializedGzipFailuresPreserveConnectionErrors(): void
    {
        $transport = new SocketTransport(Loop::get());
        $options = new RequestOptions();
        foreach (['abc', gzencode('valid') . 'tail', substr((string) gzencode('valid'), 0, -1)] as $body) {
            try {
                $this->invokePrivate($transport, 'decodeContentBody', $body, new Headers(['Content-Encoding' => 'gzip']), $options);
                self::fail('Invalid gzip was accepted');
            } catch (ConnectionException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testPayloadAndProxyContractsRejectInvalidInputs(): void
    {
        $transport = new SocketTransport(Loop::get());
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        try {
            try {
                $this->invokePrivate($transport, 'writePayload', $sockets[0], ['invalid'], new RequestOptions());
                self::fail('Invalid payload was accepted');
            } catch (ConnectionException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        } finally {
            fclose($sockets[0]);
            fclose($sockets[1]);
        }

        try {
            $this->invokePrivate($transport, 'parseProxy', 'http://');
            self::fail('Invalid proxy URL was accepted');
        } catch (ConnectionException $exception) {
            self::assertNotSame('', $exception->getMessage());
        }
    }

    public function testMaterializedResponseHonorsReadTimeoutAfterHeaders(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        fwrite($sockets[1], "HTTP/1.1 200 OK\r\nContent-Length: 4\r\n\r\nno");

        try {
            $this->invokePrivate(
                new SocketTransport(Loop::get()),
                'readResponse',
                $sockets[0],
                (new RequestOptions())->withReadTimeout(0.001)->withTotalTimeout(1.0)
            );
            self::fail('Incomplete response did not time out');
        } catch (\Omegaalfa\HttpClient\Http\Exceptions\TimeoutException $exception) {
            self::assertSame('Read timed out', $exception->getMessage());
        } finally {
            fclose($sockets[0]);
            fclose($sockets[1]);
        }
    }

    public function testResponseBodyRejectsBytesBeyondContentLength(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        fwrite($sockets[1], "HTTP/1.1 200 OK\r\nContent-Length: 1\r\n\r\nxx");
        fclose($sockets[1]);

        try {
            $this->invokePrivate(new SocketTransport(Loop::get()), 'readResponse', $sockets[0], new RequestOptions());
            self::fail('Excess response body was accepted');
        } catch (ConnectionException $exception) {
            self::assertSame('Response body exceeds Content-Length', $exception->getMessage());
        } finally {
            fclose($sockets[0]);
        }
    }

    public function testResponseHeadHonorsImmediateReadDeadline(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        try {
            $this->invokePrivate(new SocketTransport(Loop::get()), 'readResponseHead', $sockets[0], (new RequestOptions())->withReadTimeout(0.000000001));
            self::fail('Silent response did not time out');
        } catch (\Omegaalfa\HttpClient\Http\Exceptions\TimeoutException $exception) {
            self::assertSame('Read timed out', $exception->getMessage());
        } finally {
            fclose($sockets[0]);
            fclose($sockets[1]);
        }
    }

    public function testResponseHeadRejectsHeaderLineAndByteLimits(): void
    {
        foreach ([
            "HTTP/1.1 200 OK\r\n" . str_repeat("X: y\r\n", 101) . "\r\n",
            "HTTP/1.1 200 OK\r\nX: " . str_repeat('x', 65_540) . "\r\n\r\n",
        ] as $response) {
            $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            self::assertNotFalse($sockets);
            fwrite($sockets[1], $response);
            fclose($sockets[1]);
            try {
                $this->invokePrivate(new SocketTransport(Loop::get()), 'readResponseHead', $sockets[0], new RequestOptions());
                self::fail('Oversized response headers were accepted');
            } catch (ConnectionException $exception) {
                self::assertNotSame('', $exception->getMessage());
            } finally {
                fclose($sockets[0]);
            }
        }
    }

    public function testStreamRequestBodyIsWrittenAndClosed(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        [$readSocket, $writeSocket] = $sockets;
        $body = fopen('php://temp', 'r+');
        self::assertIsResource($body);
        fwrite($body, 'stream-body');

        $transport = new SocketTransport(Loop::get());
        $this->invokePrivate($transport, 'writeRequest', $writeSocket, 'POST', '/', new Headers(['Content-Length' => '11']), $body, new RequestOptions());
        self::assertFalse(is_resource($body));
        stream_set_blocking($readSocket, true);
        self::assertStringContainsString('stream-body', (string) fread($readSocket, 4096));

        fclose($readSocket);
        fclose($writeSocket);
    }

    public function testReadResponseParsesContentLengthResponse(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);

        [$readSocket, $writeSocket] = $sockets;

        fwrite($writeSocket, "HTTP/1.1 200 OK\r\nContent-Length: 5\r\nX-Test: ok\r\n\r\nhello");
        fclose($writeSocket);

        $transport = new SocketTransport(Loop::get());
        $options = (new RequestOptions())
            ->withReadTimeout(1.0)
            ->withTotalTimeout(1.0);

        [$status, $headers, $body] = $this->invokeResponse($transport, 'readResponse', $readSocket, $options);

        fclose($readSocket);

        self::assertSame(200, $status);
        self::assertSame('ok', $headers->get('X-Test'));
        self::assertSame('hello', $body);
    }

    public function testReadResponseSkipsInformationalResponseBeforeFinalResponse(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        [$readSocket, $writeSocket] = $sockets;
        fwrite($writeSocket, "HTTP/1.1 100 Continue\r\n\r\nHTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok");
        fclose($writeSocket);

        $transport = new SocketTransport(Loop::get());
        [$status, , $body] = $this->invokeResponse($transport, 'readResponse', $readSocket, (new RequestOptions())->withReadTimeout(1.0)->withTotalTimeout(1.0));
        fclose($readSocket);

        self::assertSame(200, $status);
        self::assertSame('ok', $body);
    }

    public function testReadResponseRejectsAmbiguousContentLengthAndTransferEncoding(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        [$readSocket, $writeSocket] = $sockets;
        fwrite($writeSocket, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nTransfer-Encoding: chunked\r\n\r\n0\r\n\r\n");
        fclose($writeSocket);

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('Ambiguous response framing');
        try {
            $this->invokePrivate(new SocketTransport(Loop::get()), 'readResponse', $readSocket, new RequestOptions());
        } finally {
            fclose($readSocket);
        }
    }

    public function testReadResponseAcceptsIdenticalRepeatedContentLength(): void
    {
        $headers = new Headers();
        $headers->add('Content-Length', '2');
        $headers->add('Content-Length', '2');

        self::assertSame([2, false], $this->invokePrivate(new SocketTransport(Loop::get()), 'parseResponseFraming', $headers));
    }

    public function testReadResponseParsesChunkedResponse(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);

        [$readSocket, $writeSocket] = $sockets;

        fwrite(
            $writeSocket,
            "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n4\r\nWiki\r\n5\r\npedia\r\n0\r\n\r\n"
        );
        fclose($writeSocket);

        $transport = new SocketTransport(Loop::get());
        $options = (new RequestOptions())
            ->withReadTimeout(1.0)
            ->withTotalTimeout(1.0);

        [$status, $headers, $body] = $this->invokeResponse($transport, 'readResponse', $readSocket, $options);

        fclose($readSocket);

        self::assertSame(200, $status);
        self::assertStringContainsString('chunked', strtolower((string) $headers->get('Transfer-Encoding')));
        self::assertSame('Wikipedia', $body);
    }

    public function testReadResponseParsesChunkedResponseWithExtensionsAndTrailers(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);

        [$readSocket, $writeSocket] = $sockets;

        fwrite(
            $writeSocket,
            "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n4;ext=1\r\nWiki\r\n5\r\npedia\r\n0\r\nX-Trailer: v\r\n\r\n"
        );
        fclose($writeSocket);

        $transport = new SocketTransport(Loop::get());
        $options = (new RequestOptions())
            ->withReadTimeout(1.0)
            ->withTotalTimeout(1.0);

        [$status, $headers, $body] = $this->invokeResponse($transport, 'readResponse', $readSocket, $options);

        fclose($readSocket);

        self::assertSame(200, $status);
        self::assertSame('Wikipedia', $body);
    }

    public function testReadResponseParsesFragmentedLargeBody(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);

        [$readSocket, $writeSocket] = $sockets;
        stream_set_chunk_size($readSocket, 1024);

        $expected = str_repeat('payload-', 12_800);
        $response = "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($expected) . "\r\nX-Large: yes\r\n\r\n" . $expected;
        self::assertSame(strlen($response), fwrite($writeSocket, $response));
        fclose($writeSocket);

        $transport = new SocketTransport(Loop::get());
        $options = (new RequestOptions())
            ->withReadTimeout(1.0)
            ->withTotalTimeout(2.0);

        [$status, $headers, $body] = $this->invokeResponse($transport, 'readResponse', $readSocket, $options);
        fclose($readSocket);

        self::assertSame(200, $status);
        self::assertSame('yes', $headers->get('X-Large'));
        self::assertSame($expected, $body);
    }

    public function testReadResponseRejectsIncompleteContentLengthBody(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);

        [$readSocket, $writeSocket] = $sockets;
        fwrite($writeSocket, "HTTP/1.1 200 OK\r\nContent-Length: 10\r\n\r\nshort");
        fclose($writeSocket);

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('Incomplete HTTP response body');

        $transport = new SocketTransport(Loop::get());
        $options = (new RequestOptions())
            ->withReadTimeout(1.0)
            ->withTotalTimeout(1.0);

        try {
            $this->invokePrivate($transport, 'readResponse', $readSocket, $options);
        } finally {
            fclose($readSocket);
        }
    }

    public function testReadResponseReturnsEmptyBodyForHeadWithContentLength(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);

        [$readSocket, $writeSocket] = $sockets;

        // HEAD: headers advertise a body length that never arrives. The peer
        // keeps the connection open, so only an immediate no-body return works.
        fwrite($writeSocket, "HTTP/1.1 200 OK\r\nContent-Length: 1234\r\nX-Test: ok\r\n\r\n");

        $transport = new SocketTransport(Loop::get());
        $options = (new RequestOptions())
            ->withReadTimeout(0.2)
            ->withTotalTimeout(1.0);

        [$status, $headers, $body] = $this->invokeResponse($transport, 'readResponse', $readSocket, $options, null, 'HEAD');

        fclose($writeSocket);
        fclose($readSocket);

        self::assertSame(200, $status);
        self::assertSame('ok', $headers->get('X-Test'));
        self::assertSame('', $body);
    }

    public function testReadResponseReturnsEmptyBodyForNoContentStatus(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);

        [$readSocket, $writeSocket] = $sockets;

        fwrite($writeSocket, "HTTP/1.1 204 No Content\r\nX-Test: ok\r\n\r\n");

        $transport = new SocketTransport(Loop::get());
        $options = (new RequestOptions())
            ->withReadTimeout(0.2)
            ->withTotalTimeout(1.0);

        [$status, $headers, $body] = $this->invokeResponse($transport, 'readResponse', $readSocket, $options);

        fclose($writeSocket);
        fclose($readSocket);

        self::assertSame(204, $status);
        self::assertSame('ok', $headers->get('X-Test'));
        self::assertSame('', $body);
    }

    public function testReadResponseIgnoresFramingHeadersOnNotModified(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);

        [$readSocket, $writeSocket] = $sockets;

        // 304 may carry Content-Length/Transfer-Encoding describing the GET entity.
        fwrite($writeSocket, "HTTP/1.1 304 Not Modified\r\nContent-Length: 1234\r\nTransfer-Encoding: chunked\r\n\r\n");

        $transport = new SocketTransport(Loop::get());
        $options = (new RequestOptions())
            ->withReadTimeout(0.2)
            ->withTotalTimeout(1.0);

        [$status, $headers, $body] = $this->invokeResponse($transport, 'readResponse', $readSocket, $options);

        fclose($writeSocket);
        fclose($readSocket);

        self::assertSame(304, $status);
        self::assertSame('', $body);
    }

    public function testReadResponseHeadReturnsEmptyBodyBufferForHead(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);

        [$readSocket, $writeSocket] = $sockets;

        fwrite($writeSocket, "HTTP/1.1 200 OK\r\nContent-Length: 1234\r\nX-Test: ok\r\n\r\n");

        $transport = new SocketTransport(Loop::get());
        $options = (new RequestOptions())
            ->withReadTimeout(0.2)
            ->withTotalTimeout(1.0);

        [$status, $headers, $bodyBuffer, $contentLength, $chunked] = $this->invokeArray(
            $transport,
            'readResponseHead',
            $readSocket,
            $options,
            null,
            'HEAD'
        );

        fclose($writeSocket);
        fclose($readSocket);

        self::assertSame(200, $status);
        self::assertSame('', $bodyBuffer);
        self::assertSame(0, $contentLength);
        self::assertFalse($chunked);
    }

    public function testReadResponseDecodesGzipBody(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);

        [$readSocket, $writeSocket] = $sockets;

        $payload = gzencode('{"ok":true}');
        self::assertIsString($payload);
        fwrite($writeSocket, 'HTTP/1.1 200 OK' . "\r\nContent-Encoding: gzip\r\nContent-Length: " . strlen($payload) . "\r\n\r\n" . $payload);
        fclose($writeSocket);

        $transport = new SocketTransport(Loop::get());
        $options = (new RequestOptions())
            ->withReadTimeout(1.0)
            ->withTotalTimeout(1.0);

        [$status, $headers, $body] = $this->invokeResponse($transport, 'readResponse', $readSocket, $options);

        fclose($readSocket);

        self::assertSame(200, $status);
        self::assertSame('{"ok":true}', $body);
    }

    public function testReadResponseRejectsUnknownContentEncoding(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);

        [$readSocket, $writeSocket] = $sockets;

        fwrite($writeSocket, "HTTP/1.1 200 OK\r\nContent-Encoding: br\r\nContent-Length: 3\r\n\r\nabc");
        fclose($writeSocket);

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('Unsupported Content-Encoding: br');

        $transport = new SocketTransport(Loop::get());
        $options = (new RequestOptions())
            ->withReadTimeout(1.0)
            ->withTotalTimeout(1.0);

        try {
            $this->invokePrivate($transport, 'readResponse', $readSocket, $options);
        } finally {
            fclose($readSocket);
        }
    }

    public function testReadResponseRejectsGzipTrailingMembers(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        [$readSocket, $writeSocket] = $sockets;

        $payload = gzencode('first') . gzencode('second');
        fwrite($writeSocket, "HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: " . strlen($payload) . "\r\n\r\n" . $payload);
        fclose($writeSocket);

        $this->expectExceptionMessage('Gzip response contains trailing data');
        $transport = new SocketTransport(Loop::get());
        try {
            $this->invokePrivate($transport, 'readResponse', $readSocket, new RequestOptions());
        } finally {
            fclose($readSocket);
        }
    }

    public function testReadResponseEnforcesGzipDecompressedByteLimit(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        [$readSocket, $writeSocket] = $sockets;

        $payload = gzencode(str_repeat('x', 32));
        self::assertIsString($payload);
        fwrite($writeSocket, "HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: " . strlen($payload) . "\r\n\r\n" . $payload);
        fclose($writeSocket);

        $this->expectExceptionMessage('Decompressed response body exceeds configured limit');
        $transport = new SocketTransport(Loop::get());
        try {
            $this->invokePrivate(
                $transport,
                'readResponse',
                $readSocket,
                (new RequestOptions())->withMaxDecompressedBytes(16)
            );
        } finally {
            fclose($readSocket);
        }
    }

    private function invokePrivate(object $object, string $method, mixed ...$args): mixed
    {
        $reflection = new ReflectionClass($object);
        $private = $reflection->getMethod($method);

        return $private->invoke($object, ...$args);
    }

    private function invokeRequest(object $object, string $method, mixed ...$args): Request
    {
        $value = $this->invokePrivate($object, $method, ...$args);
        if (!$value instanceof Request) {
            throw new \LogicException('Expected reflected Request result');
        }
        return $value;
    }

    /** @return array{url: string, method: string, headers: Headers, body: string|resource} */
    private function invokePrepared(SocketTransport $transport, Request $request, RequestOptions $options): array
    {
        $value = $this->invokePrivate($transport, 'prepareRequest', $request, $options);
        if (!is_array($value)
            || !isset($value['url'], $value['method'], $value['headers'], $value['body'])
            || !is_string($value['url'])
            || !is_string($value['method'])
            || !$value['headers'] instanceof Headers
            || (!is_string($value['body']) && !is_resource($value['body']))) {
            throw new \LogicException('Expected reflected prepared request result');
        }
        return $value;
    }

    /** @return array{int, Headers, string} */
    private function invokeResponse(object $object, string $method, mixed ...$args): array
    {
        $value = $this->invokePrivate($object, $method, ...$args);
        if (!is_array($value) || count($value) !== 3 || !is_int($value[0]) || !$value[1] instanceof Headers || !is_string($value[2])) {
            throw new \LogicException('Expected reflected response tuple');
        }
        return [$value[0], $value[1], $value[2]];
    }

    private function invokeString(object $object, string $method, mixed ...$args): string
    {
        $value = $this->invokePrivate($object, $method, ...$args);
        if (!is_string($value)) {
            throw new \LogicException('Expected reflected string result');
        }
        return $value;
    }

    /** @return array<array-key, mixed> */
    private function invokeArray(object $object, string $method, mixed ...$args): array
    {
        $value = $this->invokePrivate($object, $method, ...$args);
        if (!is_array($value)) {
            throw new \LogicException('Expected reflected array result');
        }
        return $value;
    }
}
